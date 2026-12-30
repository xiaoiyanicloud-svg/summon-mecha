<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\CatalogFields;
use Webkul\Shop\Services\Catalog\LocalProduct;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class MarketProduct
{
    public static function load(object $market, string $ref, bool $exclusive = false): array
    {
        $table = DB::table('local_catalog_links')->where(['public_ref' => $ref, 'local_kind' => 'product']);
        $link = ($exclusive ? $table->lockForUpdate() : $table->sharedLock())->first();
        Guard::check($link && $link->public_ref === $ref, 404, 'NOT_FOUND');
        $review = DB::table('local_catalog_reviews')->where(['market_key' => $market->code, 'link_id' => $link->id,
            'state' => 'approved'])->orderByDesc('id')->sharedLock()->first();
        Guard::check($review && $review->market_key === $market->code && $review->reviewer_ref, 404, 'NOT_FOUND');
        Guard::check($link->state === 'unlisted' && $market->status === 'published', 409, 'NOT_VISIBLE');
        $data = json_decode($review->proposal, true, 8, JSON_THROW_ON_ERROR);
        $item = $data['item'];
        Guard::check($data['market'] === $market->code && hash_equals(Shape::digest($data), $review->digest)
            && $item['local_id'] === $link->local_id && $item['origin'] === $link->origin
            && $item['master_uuid'] === $link->master_uuid && $item['source_sku_id'] === $link->source_sku_id
            && $item['digest'] === $link->digest && $item['release_version'] === $link->accepted_version
            && (! $link->master_uuid || $link->accepted_version > $link->withdrawn_version), 409, 'VERSION_CONFLICT');
        if ($link->origin === 'linked' && $market->runtime_region === 'INTL') {
            Guard::check(RegionalModules::installed('catalog.consumer'), 409, 'CATALOG_UNAVAILABLE');
        }
        $product = DB::table('products')->where('id', $link->local_id)->sharedLock()->first();
        Guard::check($product && $product->sku === $item['sku'], 409, 'NOT_VISIBLE');
        $valid = LocalProduct::verify($item, $market->code, $market->runtime_region);
        $flat = DB::table('product_flat')->where(['product_id' => $link->local_id, 'channel' => $valid['channel']])
            ->sharedLock()->get(['channel', 'locale', 'name', 'status', 'sku']);
        Guard::check($flat->isNotEmpty() && $flat->every(fn ($row) => $row->channel === $valid['channel']
            && $row->status === 1 && $row->sku === $item['sku']), 409, 'NOT_VISIBLE');
        Guard::check(DB::table('categories')->where('id', $item['category_id'])->sharedLock()->value('status') === 1
            && DB::table('catalog_brands')->where('id', $item['brand_id'])->sharedLock()->value('status') === 1, 409, 'NOT_VISIBLE');

        return $valid + compact('link', 'review', 'item', 'product') + ['model' => $link->master_uuid ?? $link->public_ref];
    }

    public static function submit(object $market, array $product, array $input, int $author): array
    {
        Shape::fields($input, ['product_ref', 'translations']);
        $link = $product['link'];
        $entries = $input['translations'];
        Shape::fields($entries, Shape::LOCALES);
        $base = DB::table('catalog_localizations')->where('link_id', $link->id);
        $revision = (int) (clone $base)->max('content_rev') + 1;
        $refs = [];
        foreach (Shape::LOCALES as $language) {
            $line = $entries[$language];
            Shape::fields($line, array_merge(['ref', 'title', 'description', 'seo_title'], isset($line['technical']) ? ['technical'] : []));
            $extra = CatalogFields::disclosure($line);
            $media = $extra['media'] ?? [];
            unset($extra['media']);
            PartnerRules::label($line['title']);
            PartnerRules::label($line['seo_title']);
            $ref = $line['ref'];
            Shape::valid(Shape::uuid($ref) && ! in_array($ref, $refs, true) && is_string($line['description'])
                && $line['description'] === trim($line['description']) && $line['description'] !== ''
                && mb_strlen($line['description']) <= 2400 && ! preg_match('/[\p{C}<>]/u', $line['description']));
            Guard::check($line['title'] === $product['titles'][$language], 409, 'TRANSLATION_STALE');
            $refs[] = $ref;
            $record = ['ref' => $ref, 'market_id' => $market->id, 'link_id' => $link->id, 'content_rev' => $revision,
                'locale' => $language, 'title' => $line['title'], 'body' => ['text' => $line['description']] + $extra,
                'seo' => ['title' => $line['seo_title']], 'media' => $media, 'reviewer_id' => $author,
                'review_ref' => $product['review']->ref];
            $digest = Shape::digest($record);
            foreach (['body', 'seo', 'media'] as $key) {
                $record[$key] = Shape::encode($record[$key]);
            }
            $base->insert($record + ['status' => 'approved', 'digest' => $digest, 'created_at' => PartnerRules::now()]);
        }
        $base->where('market_id', $market->id)->where('content_rev', '<', $revision)
            ->where('status', 'approved')->update(['status' => 'replaced']);

        return ['translation_refs' => $refs, 'content_rev' => $revision];
    }

    public static function translations(object $market, array $product, array $refs): array
    {
        Shape::valid(array_is_list($refs) && count($refs) === 3 && count(array_filter($refs, [Shape::class, 'uuid'])) === 3
            && count(array_unique($refs)) === 3);
        $rows = DB::table('catalog_localizations')->where(['market_id' => $market->id,
            'link_id' => $product['link']->id, 'review_ref' => $product['review']->ref, 'status' => 'approved'])
            ->whereIn('ref', $refs)->sharedLock()->get();
        Guard::check(count($rows) === 3 && $rows->pluck('content_rev')->unique()->count() === 1, 409, 'TRANSLATION_STALE');
        $translations = [];
        foreach ($rows as $row) {
            $data = (array) $row;
            unset($data['id'], $data['created_at'], $data['digest'], $data['status']);
            foreach (['body', 'seo', 'media'] as $key) {
                $data[$key] = json_decode($data[$key], true, 6, JSON_THROW_ON_ERROR);
            }
            Guard::check(in_array($row->locale, Shape::LOCALES, true) && $row->title === $product['titles'][$row->locale]
                && hash_equals($row->digest, Shape::digest($data)), 409, 'TRANSLATION_STALE');
            $translations[$row->locale] = $data;
        }
        Guard::check(count($translations) === 3, 409, 'TRANSLATION_STALE');

        return $translations;
    }

    public static function verify(object $market, object $listing): array
    {
        $ref = DB::table('local_catalog_links')->where('id', $listing->link_id)->value('public_ref');
        Guard::check($ref && $market->id === $listing->market_id && $market->channel_id === $listing->channel_id, 409, 'NOT_VISIBLE');
        $product = self::load($market, $ref);
        Guard::check($product['review']->ref === $listing->review_ref && $product['link']->local_id === $listing->product_id,
            409, 'VERSION_CONFLICT');
        $refs = json_decode($listing->translation_refs, true, 4, JSON_THROW_ON_ERROR);

        return $product + ['translations' => self::translations($market, $product, $refs)];
    }
}
