<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Reporting;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\BusinessScope;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class Headquarters
{
    private static function options(AdminAccess $a, array $policy): array
    {
        $choices = [];
        foreach ($policy['sources'] as $region => $definition) {
            foreach ($definition['markets'] as $market => $spec) {
                if ($a->allows($region, $market, 'hq.summary')) {
                    $choices[] = ['region' => $region, 'market' => $market, 'currency' => $spec['currency'],
                        'metrics' => $spec['metrics'], 'definition_version' => $definition['definition_version']];
                }
            }
        }
        return $choices;
    }

    /** 关闭时不读取业务表。缺少新上下文时不得影响原仪表盘。 */
    public static function panel(Request $request, ?string $market): ?array
    {
        if (getenv('PC_HQ_SUMMARY', true) !== 'true') {
            return null;
        }
        try {
            $a = $request->attributes->get(AdminAccess::class) ?? AdminAccess::current($request);
            if (! $a) {
                return null;
            }
            $region = $a->installation->region;
            $policy = MetricSubscription::policy($region);
            $options = self::options($a, $policy);
            foreach ($a->scopes[$region] ?? [] as $code => $grant) {
                if ($options && (! $market || $code === $market)
                    && BusinessScope::visible($a, $code, 'hq.summary', 'PC_HQ_MARKETS') && RegionalModules::installed('hq.summary')) {
                    return ['scope' => $a->fingerprint(), 'market' => $code, 'options' => $options,
                        'endpoint' => route('admin.regional.hq.summary')];
                }
            }
        } catch (Throwable) {
            return null;
        }
        return null;
    }

    private static function source(array $policy, array $days, string $here, array $selected): array
    {
        $region = $policy['region'];
        $rows = $unavailable = [];
        if ($region === $here) {
            $small = $policy;
            $small['markets'] = array_intersect_key($policy['markets'], array_flip($selected));
            $rows = MetricSubscription::normalize($small, $days, MetricSnapshots::project($small, $days));
        } else {
            $receipts = DB::table('hq_metric_receipts')->where(['region' => $region, 'definition_version' => $policy['definition_version']])
                ->whereIn('market', $selected)->whereIn('day', $days)->get();
            foreach ($receipts as $receipt) {
                $payload = json_decode($receipt->payload, true, 10, JSON_THROW_ON_ERROR);
                Guard::check(Shape::digest($payload) === $receipt->digest, 409, 'PROJECTION_INVALID');
                $small = $policy;
                $small['markets'] = [$receipt->market => $policy['markets'][$receipt->market]];
                $checked = MetricSubscription::normalize($small, [$receipt->day], array_values($payload));
                $rows[$receipt->market][$receipt->day] = $checked[$receipt->market][$receipt->day];
                $unavailable[$receipt->market][$receipt->day] = $receipt->offline_at !== null;
            }
        }
        return [$rows, $unavailable];
    }

    public static function read(Request $request, AdminAccess $actor): array
    {
        Guard::check(getenv('PC_HQ_SUMMARY', true) === 'true' && RegionalModules::installed('hq.summary'), 404, 'NOT_FOUND');
        $anchor = BusinessScope::market($actor, $request, 'hq.summary', 'PC_HQ_MARKETS');
        $here = $actor->installation->region;
        $p = MetricSubscription::policy($here);
        $i = $request->query->all();
        Shape::valid(! array_diff(array_keys($i), ['from', 'to', 'region', 'market', 'metric', 'currency', 'definition_version']));
        foreach ($i as $value) {
            Shape::valid(is_string($value) && $value !== '' && strlen($value) <= 48);
        }
        $days = MetricPolicy::days($i['from'] ?? null, $i['to'] ?? null);
        $selected = [];
        foreach (self::options($actor, $p) as $choice) {
            foreach (['region', 'market', 'definition_version'] as $field) {
                if (isset($i[$field]) && $i[$field] !== (string) $choice[$field]) {
                    continue 2;
                }
            }
            $selected[$choice['region']][] = $choice['market'];
        }
        Guard::check($selected !== [], 403, 'ACTION_DENIED');
        $items = [];
        $missing = $stale = 0;
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - $p['max_age_seconds']);
        foreach ($selected as $region => $codes) {
            $policy = $p['sources'][$region];
            try {
                [$rows, $offline] = self::source($policy, $days, $here, $codes);
            } catch (Throwable) {
                $rows = $offline = [];
            }
            foreach ($codes as $code) {
                foreach ($days as $day) {
                    foreach ($policy['markets'][$code]['metrics'] as $metric) {
                        $dim = MetricPolicy::dimensions($policy, $code, $day, $metric);
                        if ((isset($i['metric']) && $i['metric'] !== $metric)
                            || (isset($i['currency']) && $i['currency'] !== $dim['currency_key'])) {
                            continue;
                        }
                        $row = $rows[$code][$day][$metric] ?? null;
                        $absent = ! $row || $row['coverage'] !== 'complete';
                        $disconnected = $offline[$code][$day] ?? false;
                        $old = $disconnected || ($row && $row['as_of'] && $row['as_of'] < $cutoff);
                        $missing += (int) $absent;
                        $stale += (int) $old;
                        $items[] = $dim + ['as_of' => $row['as_of'] ?? null, 'revision' => $row['revision'] ?? null,
                            'value' => $absent ? null : $row['value'], 'missing' => $absent, 'stale' => $old, 'offline' => $disconnected];
                    }
                }
            }
        }
        Shape::valid(count($items) > 0 && count($items) <= 2400);
        AdminAudit::append($actor->subject, $anchor->code, 'hq.summary', 'metric_snapshot', null,
            'allowed', null, $request->attributes->get('pc.request_id'), ['region' => $here]);
        return ['items' => $items, 'missing' => $missing, 'stale' => $stale, 'complete' => ! $missing && ! $stale];
    }
}
