<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Reporting;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class MetricSnapshots
{
    public static function refresh(): array
    {
        Guard::check(app(RegionRuntime::class)->role === 'worker' && RegionalModules::installed('region.metrics'), 503, 'FEATURE_DISABLED');
        $policy = MetricPolicy::local();
        $job = json_decode((string) getenv('PC_METRIC_WINDOW', true), true, 4);
        Shape::fields($job, ['market', 'from', 'to', 'definition_version']);
        $code = $job['market'];
        $v = $policy['definition_version'];
        Guard::check(is_string($code) && isset($policy['markets'][$code]) && $v === $job['definition_version'], 403, 'NOT_APPROVED');
        $written = $missing = 0;
        foreach (MetricPolicy::days($job['from'], $job['to']) as $day) {
            [$count, $gaps] = DB::transaction(static function () use ($policy, $code, $day, $v) {
                $m = PartnerRules::market(app(RegionRuntime::class), $code);
                $spec = $policy['markets'][$code];
                Guard::check($m->currency === $spec['currency'] && $m->exponent === $spec['exponent'], 409, 'DEFINITION_CONFLICT');
                $key = ['market_id' => $m->id, 'definition_version' => $v];
                $hash = MetricPolicy::digest($policy, $code);
                $defs = DB::table('regional_metric_definitions');
                $defs->insertOrIgnore($key + ['digest' => $hash, 'created_at' => PartnerRules::now()]);
                $def = $defs->where($key)->lockForUpdate()->sole();
                Guard::check($def->digest === $hash, 409, 'DEFINITION_CONFLICT');
                $time = PartnerRules::now();
                $facts = (new MetricFacts($m, $spec, $day, $time))->collect();
                $count = $gaps = 0;
                foreach ($facts as $metric => $value) {
                    $dimension = MetricPolicy::dimensions($policy, $code, $day, $metric);
                    $index = $key + array_diff_key($dimension, ['market' => true, 'exponent' => true]);
                    $coverage = $value === null ? 'incomplete' : 'complete';
                    $gaps += (int) ($value === null);
                    $digest = Shape::digest([$dimension, $hash, $coverage, $value === null ? null : (string) $value]);
                    $previous = DB::table('regional_metric_snapshots')->where($index)->orderByDesc('revision')->lockForUpdate()->first();
                    if ($previous?->digest === $digest) {
                        continue;
                    }
                    DB::table('regional_metric_snapshots')->insert($index + ['revision' => ($previous?->revision ?? 0) + 1,
                        'value' => $value, 'as_of' => $time, 'coverage' => $coverage, 'digest' => $digest]);
                    $count++;
                }
                DB::table('regional_metric_refreshes')->updateOrInsert($key + ['day' => $day],
                    ['definition_digest' => $hash, 'refreshed_at' => $time]);
                return [$count, $gaps];
            }, 3);
            $written += $count;
            $missing += $gaps;
        }
        return ['revisions' => $written, 'incomplete' => $missing, 'definition_version' => $v];
    }

    /** 不输出来源主键、凭证、主体或自定义字段。空缺显式返回 null。 */
    public static function project(array $policy, array $days, ?string $filter = null): array
    {
        Guard::check(RegionalModules::installed('region.metrics'), 503, 'FEATURE_DISABLED');
        $version = $policy['definition_version'];
        $results = [];
        $markets = $policy['markets'];
        ksort($markets);
        foreach ($markets as $code => $spec) {
            $id = DB::table('business_markets')->where('code', $code)->value('id');
            Guard::check($id !== null, 409, 'DEFINITION_CONFLICT');
            $scope = ['market_id' => $id, 'definition_version' => $version];
            $hash = MetricPolicy::digest($policy, $code);
            $times = DB::table('regional_metric_refreshes')->where($scope)->whereIn('day', $days)
                ->where('definition_digest', $hash)->pluck('refreshed_at', 'day');
            $q = DB::table('regional_metric_snapshots')->where($scope + ['region' => $policy['region'], 'timezone' => $spec['timezone']])
                ->whereIn('day', $days)->whereIn('metric', $spec['metrics']);
            $latest = (clone $q)->selectRaw('MAX(id)')->groupBy('day', 'metric');
            $rows = $q->whereIn('id', $latest)->get()->keyBy(fn ($r) => $r->day.'.'.$r->metric);
            foreach ($days as $day) {
                foreach ($spec['metrics'] as $metric) {
                    if ($filter !== null && $metric !== $filter) {
                        continue;
                    }
                    $dim = MetricPolicy::dimensions($policy, $code, $day, $metric);
                    $row = $rows->get($day.'.'.$metric);
                    $at = $times->get($day);
                    $ok = $at && $row && $row->as_of <= $at && $row->currency_key === $dim['currency_key']
                        && $row->digest === Shape::digest([$dim, $hash, $row->coverage, $row->value === null ? null : (string) $row->value]);
                    $results[] = $dim + ['coverage' => $ok ? $row->coverage : 'missing', 'as_of' => $ok ? PartnerRules::iso($at) : null,
                        'revision' => $ok ? $row->revision : null, 'definition_digest' => $hash,
                        'value' => $ok && $row->coverage === 'complete' && $row->value !== null ? (string) $row->value : null];
                }
            }
        }
        return $results;
    }

    public static function serve(MetricChannel $service, array $input): array
    {
        $policy = MetricPolicy::local();
        Shape::valid(! array_diff(array_keys($input), ['consumer', 'from', 'to', 'definition_version', 'cursor', 'metric']));
        Guard::check($policy['region'] === $service->publisher && ($policy['audience'] ?? '') === $service->consumer
            && ($input['definition_version'] ?? null) === (string) $policy['definition_version'], 403, 'NOT_APPROVED');
        $days = MetricPolicy::days($input['from'] ?? null, $input['to'] ?? null);
        $metric = $input['metric'] ?? null;
        Shape::valid($metric === null || in_array($metric, [...MetricPolicy::COUNT, ...MetricPolicy::MONEY], true));
        $all = DB::transaction(static fn () => self::project($policy, $days, $metric));
        $digest = Shape::digest([$service->consumer, $policy['region'], $days, $metric, $all]);
        $offset = 0;
        if (isset($input['cursor'])) {
            Guard::check(is_string($input['cursor']) && preg_match('/^([1-9][0-9]{0,4})[.]([a-f0-9]{64})$/D', $input['cursor'], $match)
                && hash_equals($digest, $match[2]) && (int) $match[1] < count($all) && (int) $match[1] % 240 === 0, 409, 'CURSOR_STALE');
            $offset = (int) $match[1];
        }
        $asOf = array_values(array_filter(array_column($all, 'as_of')));
        return ['items' => array_slice($all, $offset, 240), 'as_of' => $asOf ? min($asOf) : null,
            'coverage' => $all && ! array_diff(array_column($all, 'coverage'), ['complete']) ? 'complete' : 'incomplete',
            'next_cursor' => count($all) > $offset + 240 ? ($offset + 240).'.'.$digest : null];
    }
}
