<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 只读实物观察。必须在本区事务内、紧接 SupplySource::verify/offer 使用，不代表已确认档期。 */
final class StockSource
{
    public static function inspect(object $market, array $product, array $facts, int $units = 1, ?AdminAccess $actor = null): array
    {
        Guard::check(DB::transactionLevel() > 0 && $units > 0, 409, 'STATE_CONFLICT');
        if ($actor) {
            Guard::check($actor->installation->region === $market->runtime_region && $actor->resourceAccess($market->code, 'read'));
        } else {
            Guard::check(app()->bound(RegionRuntime::class) && app(RegionRuntime::class)->region === $market->runtime_region
                && in_array($market->code, explode(',', (string) getenv('PC_STOCK_MARKETS', true)), true)
                && RegionalModules::installed('market.resources'), 503, 'FEATURE_DISABLED');
        }

        $source = $facts['source'];
        $id = $product['link']->local_id;
        Guard::check($source->market_id === $market->id && $source->link_id === $product['link']->id
            && $source->capability_id === $facts['cap']->id && $facts['cap']->market_id === $market->id
            && $units <= $facts['authority']['max_units'], 409, 'SOURCE_INELIGIBLE');
        $policy = self::policy($market, $source);
        if ($policy['paused']) {
            return self::result($policy, 'paused', 'paused');
        }
        if ($source->source_kind === 'service') {
            // 人员、许可和场地是服务约束，不虚构数量。
            return self::result($policy, 'service', 'schedule');
        }
        if ($product['product']->type !== 'simple' || $product['product']->parent_id !== null) {
            return self::result($policy, 'unverified', 'complex');
        }
        if (! self::singleChannel($id, $market)) {
            return self::result($policy, 'unverified', 'shared');
        }
        $managed = DB::table('product_attribute_values as v')->join('attributes as a', 'v.attribute_id', '=', 'a.id')
            ->where(['v.product_id' => $id, 'a.code' => 'manage_stock'])->limit(2)->sharedLock()
            ->get(['v.channel', 'v.locale', 'v.boolean_value']);
        $setting = $managed->first();
        if (count($managed) !== 1 || $setting->channel !== null || $setting->locale !== null
            || ! in_array($setting->boolean_value, [0, 1], true)) {
            return self::result($policy, 'unverified', 'tracking');
        }
        $mirror = null;
        if ($setting->boolean_value === 1) {
            $mirror = self::balance($id, $market, $source);
            if ($mirror === null) {
                return self::result($policy, 'unverified', 'allocation');
            }
        }
        if ($source->source_kind === 'merchant') {
            $balance = self::merchant($id, $source, $facts, $mirror);
        } else {
            $balance = $source->source_kind === 'warehouse' ? $mirror : null;
        }
        if ($balance === null) {
            return self::result($policy, 'unverified', 'reconcile');
        }
        $available = $balance['available'] >= $units;

        return self::result($policy, $available ? 'available' : 'insufficient', $available ? 'verified' : 'short') + $balance;
    }

    private static function result(array $policy, string $status, string $reason): array
    {
        return $policy + ['status' => $status, 'reason' => $reason];
    }

    public static function singleChannel(int $product, object $market): bool
    {
        // 只判断分配是否唯一，不取出或披露其他市场的库存和商业资料。
        $one = DB::table('product_channels')->where('product_id', $product)->limit(2)->sharedLock()->get(['channel_id']);

        return count($one) === 1 && $one[0]->channel_id === $market->channel_id
            && ! DB::table('business_markets')->where('channel_id', $market->channel_id)
                ->where('id', '<>', $market->id)->sharedLock()->first(['id']);
    }

    private static function balance(int $id, object $market, object $source): ?array
    {
        $stock = DB::table('product_inventories')->where('product_id', $id)->orderBy('id')
            ->limit(2)->sharedLock()->get();
        $warehouse = $stock->first();
        if (count($stock) !== 1 || $warehouse->vendor_id !== 0 || $warehouse->qty < 0
            || ($source->source_kind === 'warehouse' && (string) $warehouse->inventory_source_id !== $source->source_key)
            || ! DB::table('channel_inventory_sources as c')->join('inventory_sources as w', 'w.id', '=', 'c.inventory_source_id')
                ->where(['c.channel_id' => $market->channel_id, 'w.id' => $warehouse->inventory_source_id, 'w.status' => 1])
                ->sharedLock()->first(['w.id'])) {
            return null;
        }
        $lines = DB::table('product_ordered_inventories')->where('product_id', $id)->where('qty', '<>', 0)
            ->orderBy('channel_id')->limit(2)->sharedLock()->get(['qty', 'channel_id']);
        if (count($lines) > 1 || ($lines->isNotEmpty() && ($lines[0]->channel_id !== $market->channel_id || $lines[0]->qty < 0))) {
            return null;
        }
        $ordered = $lines->first()->qty ?? 0;

        return $ordered <= $warehouse->qty ? ['available' => $warehouse->qty - $ordered, 'reserved' => $ordered,
            'path' => 'product_ordered_inventories'] : null;
    }

    private static function merchant(int $id, object $source, array $facts, ?array $mirror): ?array
    {
        $owner = ['product_id' => $id, 'shop_id' => $facts['partner']->merchant_shop_id];
        $ext = DB::table('merchant_product_exts')->where($owner)->sharedLock()->first();
        if (! $ext) {
            return null;
        }
        $warehouses = DB::table('merchant_warehouses')->where(['shop_id' => $ext->shop_id,
            'seller_id' => $ext->seller_id, 'status' => 'active'])->limit(2)->sharedLock()->get(['id']);
        if (count($warehouses) !== 1 || (string) $warehouses[0]->id !== $source->source_key) {
            return null;
        }
        $rows = DB::table('merchant_product_skus')->where($owner + ['seller_id' => $ext->seller_id])
            ->orderBy('id')->sharedLock()->get();
        $active = $rows->whereStrict('status', 'active');
        $sku = $active->firstWhere('id', $source->sku_id);
        if (! $sku || $sku->sku_code !== $source->sku_code) {
            return null;
        }
        foreach (['sellable_stock', 'rentable_stock'] as $field) {
            if ($active->sum($field) !== $ext->{$field}) {
                return null;
            }
        }
        foreach (['locked_stock', 'maintenance_stock'] as $field) {
            if ($rows->sum($field) !== $ext->{$field}) {
                return null;
            }
        }
        $field = $facts['cap']->flow === 'rent' ? 'rentable_stock' : 'sellable_stock';
        // 可用 SKU 已扣锁定和在修数。受管商品的仓储账只用于校验，不能把两份余额相加或再次扣减。
        if ($mirror !== null && $mirror['available'] < $ext->{$field}) {
            return null;
        }

        return ['available' => $sku->{$field}, 'reserved' => $sku->locked_stock, 'path' => 'merchant_product_skus',
            'sku_revision' => $sku->version, 'product_revision' => $ext->version];
    }

    public static function policy(object $market, object $source): array
    {
        Guard::check(DB::transactionLevel() > 0 && $market->id === $source->market_id, 404, 'NOT_FOUND');
        $pause = DB::table('market_resource_pauses')->where(['market_id' => $market->id,
            'sku_kind' => $source->sku_kind, 'sku_id' => $source->sku_id])->orderByDesc('version')->sharedLock()->first();
        $paused = $pause && ($pause->until_at === null || $pause->until_at > PartnerRules::now());

        return ['ref' => $source->ref, 'version' => $pause->version ?? 0, 'paused' => $paused,
            'until' => $paused ? PartnerRules::iso($pause->until_at) : null];
    }
}
