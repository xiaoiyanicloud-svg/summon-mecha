<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Webkul\Shop\Services\Catalog\MasterPayload as Shape;

final class CheckoutPolicy
{
    public static function read(object $market, string $flow, bool $new = false): ?array
    {
        if (app(\Webkul\Shop\Services\Region\RegionRuntime::class)->region === 'INTL') {
            return \Webkul\Shop\Services\Pc\International\MarketContract::policy($market, $flow, $new);
        }
        $settings = json_decode((string) getenv('PC_CHECKOUT_POLICY', true), true, 12);
        $p = $settings[$market->code][$flow] ?? null;
        if (! is_array($p) || ($p['region'] ?? '') !== 'CN' || app(\Webkul\Shop\Services\Region\RegionRuntime::class)->region !== 'CN'
            || $market->currency !== 'CNY' || $market->exponent !== 2 || ! in_array($flow, ['rent', 'buy', 'parts', 'skills'], true)
            || ($p['preview'] ?? false) !== true || ($new && ($p['create'] ?? false) !== true)
            || ! Shape::uuid($p['approval_ref'] ?? null) || ! is_int($p['revision'] ?? null) || $p['revision'] < 1) {
            return null;
        }

        return $p;
    }

    public static function flows(object $market): array
    {
        return array_values(array_filter(['buy', 'rent', 'parts', 'skills'], static fn ($f) => self::read($market, $f) !== null));
    }

    public static function options(object $market, string $flow, string $variant): array
    {
        $p = self::read($market, $flow);
        $plans = [];
        foreach (($flow === 'rent' ? ($p['plans'][$variant] ?? []) : []) as $ref => $plan) {
            if (Shape::uuid($ref) && is_int($plan['id'] ?? null) && $plan['id'] > 0
                && is_string($plan['label'] ?? null) && mb_strlen($plan['label']) <= 90 && trim($plan['label']) !== '') {
                $plans[] = ['ref' => $ref, 'label' => $plan['label']];
            }
        }
        $fit = $flow === 'parts' ? ($p['fits'][$variant] ?? null) : null;
        if (! is_array($fit) || ! Shape::uuid($fit['model_ref'] ?? null)
            || ! self::label($fit['model'] ?? null) || ! self::label($fit['hardware'] ?? null)
            || ! self::label($fit['interfaces'] ?? null)) {
            $fit = null;
        }

        return ['plans' => $plans, 'fit' => $fit ? array_intersect_key($fit,
            array_flip(['model_ref', 'model', 'hardware', 'interfaces'])) : null];
    }

    private static function label(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= 120;
    }
}
