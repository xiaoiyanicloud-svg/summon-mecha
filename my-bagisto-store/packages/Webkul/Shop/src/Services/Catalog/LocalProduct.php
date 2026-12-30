<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** 只读本区现有商品事实。任何未核实的跨区编号都不能当本区商品、价格或上架凭据。 */
final class LocalProduct
{
    public static function validate(array $item): void
    {
        MasterPayload::fields($item, ['origin', 'local_id', 'sku', 'brand_id', 'category_id', 'source_sku_id',
            'master_uuid', 'release_version', 'digest', 'version']);
        MasterPayload::valid(in_array($item['origin'], ['linked', 'local_only'], true)
            && is_int($item['version']) && $item['version'] >= 0
            && is_string($item['sku']) && preg_match('/^[^\p{C}]{1,191}$/uD', $item['sku'])
            && ($item['source_sku_id'] === null || (is_string($item['source_sku_id'])
                && preg_match('/^[^\p{C}]{1,128}$/uD', $item['source_sku_id']))));
        foreach (['local_id', 'brand_id', 'category_id'] as $key) {
            MasterPayload::valid(is_int($item[$key]) && $item[$key] > 0);
        }
        if ($item['origin'] === 'linked') {
            MasterPayload::valid(MasterPayload::uuid($item['master_uuid']) && is_int($item['release_version'])
                && $item['release_version'] > 0 && is_string($item['digest']) && preg_match('/^[a-f0-9]{64}$/D', $item['digest']));
        } else {
            MasterPayload::valid($item['master_uuid'] === null && $item['release_version'] === null && $item['digest'] === null);
        }
    }

    public static function verify(array $item, string $market, string $region): array
    {
        self::validate($item);
        $id = $item['local_id'];
        $channel = DB::table('business_markets as m')->join('channels as c', 'c.id', '=', 'm.channel_id')
            ->where('m.code', $market)->first(['c.id', 'c.code']);
        Guard::check($channel !== null, 403, 'MARKET_DENIED');
        $product = DB::table('products')->where('id', $id)->first(['id', 'sku']);
        Guard::check($product && $product->sku === $item['sku']
            && DB::table('product_channels')->where(['product_id' => $id, 'channel_id' => $channel->id])->exists()
            && DB::table('product_categories as pc')->join('categories as c', 'c.id', '=', 'pc.category_id')
                ->where('pc.product_id', $id)->where('c.id', $item['category_id'])->exists(), 404, 'NOT_VISIBLE');
        $flat = DB::table('product_flat')->where(['product_id' => $id, 'channel' => $channel->code])
            ->orderBy('locale')->get(['sku', 'name', 'locale']);
        Guard::check($flat->isNotEmpty() && $flat->every(static fn ($row) => $row->sku === $product->sku
            && trim((string) $row->name) !== '' && trim((string) $row->locale) !== ''), 409, 'STATE_CONFLICT');
        $brands = DB::table('product_attribute_values as pav')->join('attributes as a', 'a.id', '=', 'pav.attribute_id')
            ->leftJoin('attribute_options as o', static fn ($on) => $on->on('o.attribute_id', '=', 'a.id')
                ->on('o.id', '=', 'pav.integer_value'))
            ->leftJoin('catalog_brands as b', 'b.attribute_option_id', '=', 'o.id')
            ->where('a.code', 'brand')->where('pav.product_id', $id)
            ->where(static fn ($q) => $q->whereNull('pav.channel')->orWhere('pav.channel', $channel->code))
            ->pluck('b.id');
        Guard::check($brands->isNotEmpty() && $brands->every(static fn ($id) => $id === $item['brand_id']),
            409, 'STATE_CONFLICT');
        $titles = [];
        foreach ($flat as $row) {
            $lang = $row->locale === 'zh_CN' ? 'zh' : $row->locale;
            if (in_array($lang, MasterPayload::LOCALES, true)) {
                Guard::check(! isset($titles[$lang]), 409, 'STATE_CONFLICT');
                $titles[$lang] = $row->name;
            }
        }
        if ($item['origin'] === 'local_only') {
            Guard::check(! array_diff(MasterPayload::LOCALES, array_keys($titles)), 422, 'VALIDATION_FAILED');

            return ['titles' => $titles, 'channel' => $channel->code];
        }

        $latest = DB::table('master_releases')->where('master_uuid', $item['master_uuid'])
            ->orderByDesc('version')->sharedLock()->first();
        Guard::check($latest && $latest->master_uuid === $item['master_uuid'] && $latest->action === 'publish'
            && $latest->schema_version === 1 && $latest->version === $item['release_version']
            && hash_equals($latest->digest, $item['digest']), 409, 'VERSION_CONFLICT');
        $body = MasterPayload::normalize(json_decode($latest->payload, true, 12, JSON_THROW_ON_ERROR));
        Guard::check($body['master_uuid'] === $latest->master_uuid && $body['kind'] === 'model'
            && $body['version'] === $latest->version && hash_equals(MasterPayload::digest($body), $latest->digest),
            409, 'VERSION_CONFLICT');
        if (RegionalModules::installed('catalog.consumer')) {
            CatalogAuthority::authorize($item['master_uuid'], $item['release_version'], $item['digest'], 'display');
        }
        Guard::check(! MasterPayload::missing($body), 422, 'VALIDATION_FAILED');
        Guard::check(MasterPayload::permits($body, $region, 'display', now('UTC')->format('Y-m-d\TH:i:s\Z')));

        return ['titles' => $body['titles'], 'channel' => $channel->code];
    }
}
