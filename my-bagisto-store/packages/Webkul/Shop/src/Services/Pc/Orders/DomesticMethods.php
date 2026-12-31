<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;

final class DomesticMethods
{
    public static function active(object $market, array $methods): array
    {
        $rules = json_decode((string) getenv('PC_PAYMENT_POLICY', true), true, 12)[$market->code] ?? [];
        if ($market->runtime_region !== 'CN' || $market->currency !== 'CNY' || ($rules['region'] ?? null) !== 'CN'
            || ! Shape::uuid($rules['approval_ref'] ?? null)) {
            return [];
        }
        $available = [];
        $corporate = config('payment_gateways.corporate');
        $target = [$corporate['account_name'] ?? '', $corporate['bank_name'] ?? '', $corporate['account_no'] ?? ''];
        if (isset($methods['corporate']) && ($corporate['enabled'] ?? false) === true
            && ! in_array('', array_map('trim', $target), true)
            && ($rules['corporate']['enabled'] ?? false) === true
            && $methods['corporate']['approval_ref'] === ($rules['corporate']['approval_ref'] ?? null)
            && Shape::digest($target) === ($rules['corporate']['account_digest'] ?? null)) {
            $available['corporate'] = $methods['corporate'] + ['account_digest' => Shape::digest($target)];
        }

        return $available;
    }

    public static function frozen(object $market, object $context): array
    {
        $available = null;
        foreach (DB::table('pc_order_line_snapshots')->where('context_id', $context->id)->orderBy('id')->get() as $line) {
            $terms = json_decode($line->terms, true, 12, JSON_THROW_ON_ERROR);
            $methods = $terms['methods'] ?? [];
            if ($available !== null && Shape::digest($available) !== Shape::digest($methods)) {
                return [];
            }
            $available = $methods;
        }
        if (! $available) {
            return [];
        }
        $policy = \Webkul\Shop\Services\Market\PublicSupply::policy($market, $context->flow);
        $current = self::active($market, $policy['methods'] ?? []);

        return array_filter($current, static fn ($v, $k) => isset($available[$k])
            && Shape::digest($available[$k]) === Shape::digest($v), ARRAY_FILTER_USE_BOTH);
    }
}
