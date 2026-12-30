<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class MetricPolicy
{
    public const COUNT = ['inquiries', 'orders', 'delivered', 'projects'];
    public const MONEY = ['receipts', 'refunds', 'deposits', 'deposit_returns', 'net_goods', 'project_receipts', 'project_refunds'];

    public static function local(): array
    {
        $p = json_decode((string) getenv('PC_METRIC_POLICY', true), true, 10);
        $local = app(RegionRuntime::class);
        Guard::check(is_array($p) && ($p['region'] ?? '') === $local->region && self::valid($p), 503, 'FEATURE_DISABLED');
        return $p;
    }

    public static function valid(array $p): bool
    {
        if (! in_array($p['region'] ?? null, ['CN', 'INTL'], true) || ! Shape::uuid($p['approval_ref'] ?? null)
            || ($p['basis'] ?? '') !== 'pc_direct_v1' || ! is_int($p['definition_version'] ?? null)
            || $p['definition_version'] < 1 || $p['definition_version'] > 2147483647
            || ! is_array($p['markets'] ?? null) || ! $p['markets'] || count($p['markets']) > 32
            || PartnerRules::date($p['valid_until'] ?? null) <= PartnerRules::now()) {
            return false;
        }
        foreach ($p['markets'] as $code => $row) {
            $metrics = $row['metrics'] ?? null;
            if (! preg_match('/^[a-z][a-z0-9-]{1,31}$/D', (string) $code) || ! is_array($metrics)
                || ! array_is_list($metrics) || ! $metrics || array_diff($metrics, [...self::COUNT, ...self::MONEY])
                || count($metrics) !== count(array_unique($metrics))
                || ! in_array($row['timezone'] ?? null, DateTimeZone::listIdentifiers(), true)
                || ! in_array($row['legacy_timezone'] ?? null, DateTimeZone::listIdentifiers(), true)
                || ! preg_match('/^[A-Z]{3}$/D', $row['currency'] ?? '') || ! is_int($row['exponent'] ?? null)
                || $row['exponent'] < 0 || $row['exponent'] > 4) {
                return false;
            }
        }
        return true;
    }

    public static function days(mixed $from, mixed $to): array
    {
        foreach ([$from, $to] as $day) {
            $d = is_string($day) && strlen($day) === 10
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC')) : false;
            Shape::valid($d && $d->format('Y-m-d') === $day && $day >= '1970-01-01' && $day < '9999-12-31');
        }
        Shape::valid($from <= $to);
        $days = [];
        for ($d = new DateTimeImmutable($from, new DateTimeZone('UTC')); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            Shape::valid(count($days) < 31);
            $days[] = $d->format('Y-m-d');
        }
        return $days;
    }

    public static function dimensions(array $p, string $code, string $day, string $metric): array
    {
        $spec = $p['markets'][$code];
        $unitless = in_array($metric, self::COUNT, true);
        return ['region' => $p['region'], 'market' => $code, 'day' => $day, 'timezone' => $spec['timezone'],
            'currency_key' => $unitless ? 'NONE' : $spec['currency'], 'exponent' => $unitless ? 0 : $spec['exponent'],
            'metric' => $metric, 'definition_version' => $p['definition_version']];
    }

    public static function digest(array $p, string $code): string
    {
        return Shape::digest([$p['region'], $p['basis'], $p['definition_version'], $code, $p['markets'][$code]]);
    }
}
