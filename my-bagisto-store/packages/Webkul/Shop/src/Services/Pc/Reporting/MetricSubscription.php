<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Reporting;

use Illuminate\Support\Facades\DB;
use Throwable;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class MetricSubscription
{
    public static function policy(string $region): array
    {
        $p = json_decode((string) getenv('PC_HQ_POLICY', true), true, 12);
        Guard::check(is_array($p) && ($p['region'] ?? '') === $region && Shape::uuid($p['approval_ref'] ?? null)
            && is_int($p['max_age_seconds'] ?? null) && $p['max_age_seconds'] >= 60 && $p['max_age_seconds'] <= 604800
            && PartnerRules::date($p['valid_until'] ?? null) > PartnerRules::now()
            && is_array($p['sources'] ?? null) && $p['sources'] && ! array_diff(array_keys($p['sources']), ['CN', 'INTL']),
            503, 'FEATURE_DISABLED');
        foreach ($p['sources'] as $source => $definition) {
            Guard::check(is_array($definition) && ($definition['region'] ?? null) === $source
                && ($source === $region || ($definition['audience'] ?? null) === $region)
                && MetricPolicy::valid($definition), 503, 'DEFINITION_CONFLICT');
        }
        return $p;
    }

    public static function normalize(array $p, array $days, array $rows): array
    {
        $map = [];
        foreach ($p['markets'] as $code => $spec) {
            foreach ($days as $day) {
                foreach ($spec['metrics'] as $metric) {
                    $map[$code][$day][$metric] = null;
                }
            }
        }
        foreach ($rows as $row) {
            Shape::valid(is_array($row));
            $market = $row['market'] ?? '';
            $day = $row['day'] ?? '';
            $key = $row['metric'] ?? '';
            Guard::check(is_string($market) && is_string($day) && is_string($key)
                && array_key_exists($key, $map[$market][$day] ?? []) && $map[$market][$day][$key] === null, 409, 'PROJECTION_INVALID');
            $identity = MetricPolicy::dimensions($p, $market, $day, $key);
            Shape::fields($row, [...array_keys($identity), 'revision', 'value', 'as_of', 'coverage', 'definition_digest']);
            foreach ($identity as $k => $expected) {
                Guard::check($row[$k] === $expected, 409, 'PROJECTION_INVALID');
            }
            $empty = $row['coverage'] === 'missing';
            Guard::check($row['definition_digest'] === MetricPolicy::digest($p, $market)
                && in_array($row['coverage'], ['complete', 'missing', 'incomplete'], true)
                && ($empty ? $row['as_of'] === null && $row['revision'] === null : is_int($row['revision']) && $row['revision'] > 0
                    && PartnerRules::date($row['as_of']) <= gmdate('Y-m-d H:i:s', time() + 30))
                && ($row['coverage'] === 'complete'
                    ? is_string($row['value']) && (string) ((int) $row['value']) === $row['value']
                        && ($key === 'net_goods' || (int) $row['value'] >= 0)
                    : $row['value'] === null), 409, 'PROJECTION_INVALID');
            $map[$market][$day][$key] = $row;
        }
        foreach ($map as $group) {
            foreach ($group as $values) {
                Guard::check(! in_array(null, $values, true), 409, 'PROJECTION_INCOMPLETE');
            }
        }
        return $map;
    }

    public static function pull(): array
    {
        $local = app(RegionRuntime::class);
        Guard::check($local->role === 'worker' && RegionalModules::installed('hq.summary'), 503, 'FEATURE_DISABLED');
        $manifest = self::policy($local->region);
        $job = json_decode((string) getenv('PC_HQ_WINDOW', true), true, 4);
        Shape::fields($job, ['source', 'from', 'to']);
        $source = $job['source'];
        $days = MetricPolicy::days($job['from'], $job['to']);
        Guard::check(is_string($source) && $source !== $local->region && isset($manifest['sources'][$source]), 403, 'NOT_APPROVED');
        $p = $manifest['sources'][$source];
        $v = $p['definition_version'];
        $began = PartnerRules::now();
        try {
            $channel = MetricChannel::load(app(Deployment::class), $local->region);
            Guard::check($channel->publisher === $source);
            $input = ['from' => $job['from'], 'to' => $job['to'], 'definition_version' => (string) $v];
            $rows = [];
            $pages = 0;
            do {
                $packet = $channel->call(MetricChannel::FEED, $input);
                Shape::fields($packet, ['items', 'as_of', 'coverage', 'next_cursor']);
                Guard::check(++$pages <= 48 && is_array($packet['items']) && array_is_list($packet['items'])
                    && count($packet['items']) <= 240 && ($packet['next_cursor'] === null || (is_string($packet['next_cursor'])
                        && preg_match('/^[0-9]{1,5}[.][0-9a-f]{64}$/D', $packet['next_cursor']))), 409, 'PROJECTION_INVALID');
                array_push($rows, ...$packet['items']);
                $input['cursor'] = $packet['next_cursor'];
            } while ($input['cursor'] !== null);
            $group = self::normalize($p, $days, $rows);
            DB::transaction(static function () use ($source, $v, $group, $began) {
                foreach ($group as $market => $dates) {
                    foreach ($dates as $day => $fresh) {
                        $key = ['region' => $source, 'market' => $market, 'day' => $day, 'definition_version' => $v];
                        $old = DB::table('hq_metric_receipts')->where($key)->lockForUpdate()->first();
                        if ($old && $old->checked_at > $began) {
                            continue;
                        }
                        $previous = $old ? json_decode($old->payload, true, 8, JSON_THROW_ON_ERROR) : [];
                        foreach ($fresh as $metric => $row) {
                            $prior = $previous[$metric] ?? null;
                            if (! $prior || $prior['coverage'] === 'missing') {
                                continue;
                            }
                            Guard::check($prior['definition_digest'] === $row['definition_digest']
                                && $row['revision'] >= $prior['revision'] && $row['as_of'] >= $prior['as_of']
                                && ($row['revision'] > $prior['revision'] || ($row['value'] === $prior['value']
                                    && $row['coverage'] === $prior['coverage'])), 409, 'SNAPSHOT_REGRESSION');
                        }
                        DB::table('hq_metric_receipts')->updateOrInsert($key, ['payload' => Shape::encode($fresh),
                            'digest' => Shape::digest($fresh), 'checked_at' => $began, 'offline_at' => null]);
                    }
                }
            }, 3);
            return ['source' => $source, 'count' => count($rows), 'definition_version' => $v];
        } catch (Throwable $failure) {
            DB::table('hq_metric_receipts')->where(['region' => $source, 'definition_version' => $v])
                ->whereIn('day', $days)->where('checked_at', '<=', $began)->update(['offline_at' => PartnerRules::now()]);
            throw $failure;
        }
    }
}
