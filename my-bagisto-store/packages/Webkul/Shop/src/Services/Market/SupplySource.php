<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class SupplySource
{
    public static function submit(AdminInstallation $local, object $market, array $product, array $input, int $author): array
    {
        Shape::fields($input, ['product_ref', 'capability_ref', 'sku_ref', 'sku_code', 'source_ref', 'stock_kind',
            'source_code', 'seller_ref', 'evidence_ref', 'valid_until']);
        foreach (['capability_ref', 'sku_ref', 'source_ref', 'seller_ref', 'evidence_ref'] as $key) {
            Shape::valid(Shape::uuid($input[$key]));
        }
        Shape::valid(in_array($input['stock_kind'], ['merchant', 'warehouse', 'service'], true)
            && is_string($input['source_code']) && preg_match('/^[A-Za-z0-9_.-]{1,96}$/D', $input['source_code'])
            && is_string($input['sku_code']) && mb_strlen($input['sku_code']) <= 191);
        $expiry = PartnerRules::date($input['valid_until']);
        Shape::valid($expiry > PartnerRules::now());
        $cap = self::capability($market, $input['capability_ref'], $product);
        $partner = self::partner($local, $market, $cap);
        Guard::check($partner->legal_ref === $input['seller_ref'], 409, 'SOURCE_INELIGIBLE');
        $area = DB::table('service_areas')->where(['id' => $cap->area_id, 'market_id' => $market->id])->sharedLock()->first();
        Guard::check($area !== null, 409, 'AREA_INACTIVE');
        PartnerCoverage::confirm($market, $partner, $cap, ['area_ref' => $area->ref, 'mode' => $cap->mode,
            'scope_key' => $product['model'], 'flow' => $cap->flow, 'units' => 1]);
        $values = self::resolve($market, $product, $cap, $partner, $input['stock_kind'], $input['sku_code'], $input['source_code']);
        $bound = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'sku_ref' => $input['sku_ref']])
            ->lockForUpdate()->get(['sku_kind', 'sku_id', 'seller_key', 'link_id']);
        Guard::check($bound->every(static fn ($item) => $item->sku_kind === $values['sku_kind']
            && $item->sku_id === $values['sku_id'] && $item->seller_key === $values['seller_key']
            && $item->link_id === $product['link']->id), 409, 'SOURCE_INELIGIBLE');
        Guard::check(! DB::table('market_supply_sources')->where('ref', $input['source_ref'])
            ->orWhere('evidence_ref', $input['evidence_ref'])->lockForUpdate()->first(), 409, 'EVIDENCE_USED');
        DB::table('market_supply_sources')->insert($values + ['ref' => $input['source_ref'], 'market_id' => $market->id,
            'link_id' => $product['link']->id, 'capability_id' => $cap->id, 'sku_ref' => $input['sku_ref'],
            'evidence_ref' => $input['evidence_ref'], 'checked_by' => $author, 'status' => 'approved',
            'valid_until' => $expiry, 'created_at' => PartnerRules::now()]);

        return ['ref' => $input['source_ref'], 'sku_ref' => $input['sku_ref'], 'status' => 'approved'];
    }

    private static function capability(object $market, string $ref, array $product): object
    {
        $cap = DB::table('partner_capabilities')->where(['market_id' => $market->id, 'ref' => $ref])->sharedLock()->first();
        Guard::check($cap && $cap->ref === $ref && $cap->scope_key === $product['model'], 409, 'CAPABILITY_INACTIVE');

        return $cap;
    }

    private static function partner(AdminInstallation|RegionRuntime $local, object $market, object $cap): object
    {
        $column = $local->region === 'CN' ? 'merchant_shop_id' : 'id';
        $partner = DB::table(PartnerRules::table($local))->where(['market_id' => $market->id, $column => $cap->partner_id])
            ->sharedLock()->first();
        Guard::check($partner && $partner->status === 'approved', 409, 'PARTNER_INACTIVE');

        return $partner;
    }

    /** 只解析一个明确的本地卖方、SKU 和仓源。商家汇总字段与实物仓库存量不能互补。 */
    private static function resolve(object $market, array $product, object $cap, object $partner, string $kind, string $sku, string $source): array
    {
        $productId = $product['link']->local_id;
        $row = ['source_kind' => $kind, 'source_code' => $source, 'seller_key' => $partner->legal_ref, 'sku_code' => $sku];
        $service = in_array($cap->flow, ['skills', 'develop', 'support'], true);
        Guard::check(($kind === 'service') === $service, 409, 'SOURCE_INELIGIBLE');
        if ($kind === 'merchant') {
            Guard::check($market->runtime_region === 'CN' && $partner->merchant_shop_id !== null, 409, 'SOURCE_INELIGIBLE');
            $shop = DB::table('merchant_shops')->where('id', $partner->merchant_shop_id)->sharedLock()->first();
            Guard::check($shop && $shop->status === 'active', 409, 'SHOP_INELIGIBLE');
            $owner = ['shop_id' => $shop->id, 'seller_id' => $shop->seller_id];
            $ext = DB::table('merchant_product_exts')->where($owner + ['product_id' => $productId])->sharedLock()->first();
            $item = DB::table('merchant_product_skus')->where($owner + ['product_id' => $productId, 'sku_code' => $sku])
                ->sharedLock()->first();
            $warehouse = DB::table('merchant_warehouses')->where($owner + ['code' => $source])->sharedLock()->first();
            Guard::check($ext && $ext->review_status === 'approved' && $ext->shelf_status === 'on_shelf'
                && in_array($ext->fulfillment_type, $cap->flow === 'rent' ? ['rent', 'rental', 'both'] : ['sale', 'both'], true)
                && ($cap->flow === 'parts') === ($ext->product_type === 'accessory')
                && $item && $item->status === 'active' && $item->sku_code === $sku
                && $warehouse && $warehouse->status === 'active' && $warehouse->code === $source, 409, 'SOURCE_INELIGIBLE');

            return $row + ['sku_kind' => 'merchant_sku', 'sku_id' => $item->id, 'source_key' => (string) $warehouse->id];
        }
        Guard::check($product['product']->sku === $sku && $product['product']->type === 'simple', 409, 'SOURCE_INELIGIBLE');
        if ($kind === 'service') {
            Guard::check($source === $cap->ref, 409, 'SOURCE_INELIGIBLE');

            return $row + ['sku_kind' => 'service', 'sku_id' => $productId, 'source_key' => $cap->ref];
        }
        Guard::check($kind === 'warehouse'
            && ! DB::table('merchant_product_exts')->where('product_id', $productId)->sharedLock()->first(),
            409, 'SOURCE_INELIGIBLE');
        $warehouse = DB::table('inventory_sources as w')->join('channel_inventory_sources as c', 'c.inventory_source_id', '=', 'w.id')
            ->join('product_inventories as i', 'i.inventory_source_id', '=', 'w.id')
            ->where(['w.code' => $source, 'w.status' => 1, 'c.channel_id' => $market->channel_id,
                'i.product_id' => $productId, 'i.vendor_id' => 0])->sharedLock()->first(['w.id', 'w.code']);
        Guard::check($warehouse && $warehouse->code === $source, 409, 'SOURCE_INELIGIBLE');

        return $row + ['sku_kind' => 'product', 'sku_id' => $productId, 'source_key' => (string) $warehouse->id];
    }

    public static function verify(AdminInstallation|RegionRuntime $local, object $market, array $product, object $source,
        object $cap, string $flow, ?object $offer = null, int $units = 1): array
    {
        Guard::check($source->market_id === $market->id && $source->link_id === $product['link']->id
            && $source->status === 'approved' && $source->valid_until > PartnerRules::now()
            && $source->capability_id === $cap->id && $cap->market_id === $market->id
            && $cap->scope_key === $product['model'] && $cap->flow === $flow, 409, 'SOURCE_INELIGIBLE');
        $partner = self::partner($local, $market, $cap);
        $area = DB::table('service_areas')->where(['id' => $cap->area_id, 'market_id' => $market->id])->sharedLock()->first();
        Guard::check($area !== null, 409, 'AREA_INACTIVE');
        $plan = ['area_ref' => $area->ref, 'mode' => $cap->mode, 'flow' => $flow, 'scope_key' => $product['model'], 'units' => $units];
        if ($local instanceof AdminInstallation) {
            Guard::check($local->partnerPermission($market->code, 'read'), 503, 'FEATURE_DISABLED');
            $authority = PartnerCoverage::confirm($market, $partner, $cap, $plan);
        } else {
            $authority = PartnerCoverage::requireFor($market->code, $partner->ref, $cap->ref, $plan);
        }
        $effective = self::resolve($market, $product, $cap, $partner, $source->source_kind, $source->sku_code, $source->source_code);
        foreach ($effective as $key => $value) {
            Guard::check($source->{$key} === $value, 409, 'SOURCE_INELIGIBLE');
        }
        if ($offer) {
            Guard::check($offer->market_id === $market->id && $offer->capability_id === $cap->id
                && $offer->source_id === $source->id && $offer->service_mode === $cap->mode, 409, 'SOURCE_INELIGIBLE');
            foreach (['sku_kind', 'sku_id', 'seller_key', 'source_kind', 'source_key'] as $key) {
                Guard::check($offer->{$key} === $effective[$key], 409, 'SOURCE_INELIGIBLE');
            }
        }
        $ceiling = MarketCeiling::read($market, $area, $flow, $local instanceof AdminInstallation ? $local : null);
        Guard::check($ceiling['ceiling'] !== null, 409, 'MARKET_INACTIVE');

        return compact('authority', 'area', 'partner', 'cap', 'source') + $ceiling;
    }

    public static function offer(AdminInstallation|RegionRuntime $local, object $market, object $listing, array $product,
        object $offer, int $units = 1): array
    {
        Guard::check($offer->listing_id === $listing->id && $offer->market_id === $market->id, 404, 'NOT_FOUND');
        $source = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'id' => $offer->source_id])->sharedLock()->first();
        $cap = DB::table('partner_capabilities')->where(['market_id' => $market->id, 'id' => $offer->capability_id])->sharedLock()->first();
        Guard::check($source && $cap, 409, 'SOURCE_INELIGIBLE');

        return self::verify($local, $market, $product, $source, $cap, $listing->flow, $offer, $units);
    }
}
