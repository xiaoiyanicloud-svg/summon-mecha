<?php

namespace Webkul\Shop\Services\Merchant;

use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Webkul\Shop\Models\MerchantOrder;
use Webkul\Shop\Models\MerchantProductSku;
use Webkul\Shop\Models\MerchantRentalPlan;

/** 调用方先在事务中锁定商品总库存，再按规格及当前有效日租方案计价。 */
final class MerchantLineTerms
{
    public static function resolve(object $ext, bool $rental, int $days, int $qty, array $input): array
    {
        $invalid = fn (string $reason) => throw ValidationException::withMessages(['items' => $reason]);
        if (! in_array($ext->fulfillment_type, $rental ? ['rental', 'rent', 'both'] : ['sale', 'both'], true)) {
            $invalid('该商品不支持所选履约方式。');
        }
        $scope = ['product_id' => $ext->product_id, 'seller_id' => $ext->seller_id, 'shop_id' => $ext->shop_id];
        $sku = null;
        if (Schema::hasTable('merchant_product_skus')) {
            $query = MerchantProductSku::where($scope);
            $sku = $query->when(! empty($input['sku_id']), fn ($q) => $q->whereKey($input['sku_id']))
                ->orderBy('id')->lockForUpdate()->first();
        }
        if ((! $sku && ! empty($input['sku_id'])) || ($sku && $sku->status !== 'active')) {
            $invalid('规格已失效或不属于该商品。');
        }
        $field = $rental ? 'rentable_stock' : 'sellable_stock';
        if ($sku && $sku->$field < $qty) {
            $invalid('该规格可用库存不足。');
        }
        $source = $sku ?: $ext;
        $cents = $rental ? ($source->daily_rent_cents ?: $source->price_cents) : $source->price_cents;
        $deposit = $rental ? $source->deposit_cents : 0;
        $plan = null;
        if (! empty($input['rental_plan_id'])) {
            $plan = MerchantRentalPlan::where($scope)->whereKey($input['rental_plan_id'])
                ->where('enabled', 1)->lockForUpdate()->first();
            if (! $rental || ! $plan || $plan->period_unit !== 'day' || $days < $plan->min_days
                || ($plan->max_days && $days > $plan->max_days)) {
                $invalid('租赁方案无效或租期不在可选范围。');
            }
            $tier = collect($plan->price_tiers)->where('min_days', '<=', $days)->sortByDesc('min_days')->first();
            $cents = $tier['daily_cents'] ?? $plan->base_price_cents;
            $deposit = $plan->deposit_rule['deposit_cents'] ?? $deposit;
        }
        if ($cents <= 0 || $deposit < 0 || ($rental && $days < $ext->min_rent_days)) {
            $invalid('请核对该规格价格、押金和起租天数。');
        }

        return ['sku' => $sku, 'plan' => $plan, 'plan_id' => $plan?->id, 'unit' => (int) $cents, 'deposit' => (int) $deposit];
    }

    public static function reserve(?MerchantProductSku $sku, bool $rental, int $qty): void
    {
        if (! $sku) {
            return;
        }
        $field = $rental ? 'rentable_stock' : 'sellable_stock';
        if ($sku->$field < $qty) {
            throw new \RuntimeException('INVALID_STATE:规格库存不足。', 409);
        }
        $sku->$field -= $qty;
        $sku->locked_stock += $qty;
        $sku->version++;
        $sku->save();
    }

    public static function release(MerchantOrder $line, int $qty, string $action): void
    {
        if (! $line->sku_id) {
            return;
        }
        $sku = MerchantProductSku::whereKey($line->sku_id)->where('product_id', $line->product_id)
            ->where('shop_id', $line->shop_id)->lockForUpdate()->first();
        $from = $action === 'repair' ? 'maintenance_stock' : 'locked_stock';
        if (! $sku || $sku->$from < $qty) {
            throw new \RuntimeException('INVALID_STATE:规格占用不一致，请核对。', 409);
        }
        $sku->$from -= $qty;
        if ($action === 'damage') {
            $sku->maintenance_stock += $qty;
        } elseif ($action !== 'sold') {
            $field = $line->fulfillment_type === 'rental' ? 'rentable_stock' : 'sellable_stock';
            $sku->$field += $qty;
        }
        $sku->version++;
        $sku->save();
    }
}
