<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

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
}
