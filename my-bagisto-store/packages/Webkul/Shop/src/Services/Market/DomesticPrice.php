<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Product\Repositories\ProductRepository;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Merchant\MerchantLineTerms;

final class DomesticPrice
{
    /** 只读原标准价格。议价是客户私有授权，只能在登录后的原订单计算中核实。 */
    public static function read(object $market, object $listing, object $offer, array $policy,
        int $quantity, int $days, ?int $plan): array
    {
        $flow = $listing->flow;
        $rent = $flow === 'rent';
        $fallback = PricingTerms::inquiry($flow);
        if ($market->runtime_region !== 'CN' || $market->currency !== 'CNY' || $market->exponent !== 2
            || $quantity < 1 || $days < 1 || (! $rent && ($days !== 1 || $plan !== null))
            || ! in_array($flow, ['rent', 'buy', 'parts', 'skills'], true)) {
            return $fallback;
        }
        if ($offer->sku_kind === 'merchant_sku' && $offer->source_kind === 'merchant') {
            $ext = DB::table('merchant_product_exts')->where('product_id', $listing->product_id)->sharedLock()->first();
            if (! $ext || $ext->review_status !== 'approved' || $ext->shelf_status !== 'on_shelf') {
                return $fallback;
            }
            if ($rent) {
                $plans = DB::table('merchant_rental_plans')->where(['product_id' => $listing->product_id, 'enabled' => 1])
                    ->sharedLock()->get(['min_days', 'max_days']);
                $min = max(1, $ext->min_rent_days, (int) $plans->min('min_days'));
                $max = (int) $plans->max('max_days');
                if ($days < $min || ($max > 0 && $days > max($min, $max))) {
                    return $fallback;
                }
            }
            try {
                $origin = MerchantLineTerms::resolve($ext, $rent, $days, $quantity,
                    ['sku_id' => $offer->sku_id, 'rental_plan_id' => $plan]);
            } catch (ValidationException) {
                return $fallback;
            }
            $sku = $origin['sku'];
            if (! $sku || $sku->id !== $offer->sku_id || ($rent && ! $plan && ! $sku->daily_rent_cents)) {
                return $fallback;
            }
            $amount = $origin['unit'];
            $deposit = $origin['deposit'];
            $revision = [$sku->version, $ext->version, $plan, $days];
        } elseif ((($offer->sku_kind === 'product' && $offer->source_kind === 'warehouse' && ! $rent)
            || ($flow === 'skills' && $offer->sku_kind === 'service' && $offer->source_kind === 'service'))
            && $listing->product_id === $offer->sku_id && core()->getCurrentChannel()?->id === $market->channel_id) {
            $product = app(ProductRepository::class)->find($listing->product_id);
            if (! $product || $product->type !== 'simple') {
                return $fallback;
            }
            $base = (string) ($product->getTypeInstance()->getMinimalPrice() ?: $product->price);
            if (! preg_match('/^([0-9]{1,14})(?:\.([0-9]{1,2})0*)?$/D', $base, $parts)) {
                return $fallback;
            }
            $amount = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
            $deposit = 0;
            $revision = [$product->id, $market->channel_id];
        } else {
            return $fallback;
        }
        if ($amount <= 0 || $deposit < 0) {
            return $fallback;
        }
        // 旧引擎没有独立运装行和额外税行。只有核准原价已覆盖费用时可按原金额成交。
        $verified = ($policy['all_inclusive'] ?? false) === true;
        $zero = PricingTerms::money($market, 0);
        $fee = $verified ? $zero : null;

        return ['kind' => $verified ? 'transaction' : 'reference', 'unit' => PricingTerms::unit($flow),
            'money' => PricingTerms::money($market, $amount), 'deposit' => PricingTerms::money($market, $deposit),
            'tax_mode' => $verified ? 'included' : 'unknown',
            'price_version' => Shape::digest([$market->code, $offer->ref, $flow, $amount, $deposit, $revision, $policy['terms_ref'], $verified]),
            'valid_until' => null, 'scope' => ['tax_bps' => null, 'rounding' => null, 'freight' => $fee, 'installation' => $fee]];
    }
}
