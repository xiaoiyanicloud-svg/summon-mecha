<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Market\MarketProduct;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** 审核后的技术资料交给独立发布岗。这里只产出公开候选，不写官网或跨区文件。 */
final class CatalogPublication
{
    public static function apply(AdminAccess $actor, object $market, array $data, bool $revoke, string $approval): array
    {
        Guard::check(RegionalModules::installed('catalog.aliases'), 503, 'FEATURE_DISABLED');
        MasterPayload::fields($data, $revoke ? ['ref', 'revision'] : ['ref', 'revision', 'listing_ref', 'previous', 'expires']);
        $ref = $data['ref'];
        MasterPayload::valid(MasterPayload::uuid($ref) && is_int($data['revision']) && $data['revision'] > 0);
        $link = DB::table('local_catalog_links')->where(['public_ref' => $ref, 'local_kind' => 'product'])->lockForUpdate()->first();
        Guard::check($link && $link->public_ref === $ref, 404, 'NOT_FOUND');
        $old = DB::table('catalog_url_aliases')->where('link_id', $link->id)->lockForUpdate()->get();
        Guard::check(! $old->contains(fn ($row) => $row->market_id !== $market->id || $row->revision >= $data['revision']),
            409, 'VERSION_CONFLICT');
        $result = ['ref' => $ref, 'revision' => $data['revision'], 'approval_ref' => $approval];
        if ($revoke) {
            Guard::check($old->isNotEmpty(), 404, 'NOT_FOUND');
            DB::table('catalog_url_aliases')->where('link_id', $link->id)->update(['status' => 'withdrawn',
                'revision' => $data['revision'], 'approval_ref' => $approval, 'updated_at' => PartnerRules::now()]);

            return $result + ['status' => 'withdrawn'];
        }
        MasterPayload::valid(MasterPayload::uuid($data['listing_ref']) && is_array($data['previous'])
            && array_is_list($data['previous']) && count($data['previous']) <= 16 && is_string($data['expires']));
        $expires = PartnerRules::date($data['expires']);
        Guard::check($expires > PartnerRules::now() && $link->origin === 'linked' && $link->master_uuid, 409, 'NOT_VISIBLE');
        $listing = DB::table('site_listings')->where(['ref' => $data['listing_ref'], 'market_id' => $market->id,
            'link_id' => $link->id, 'status' => 'published'])->lockForUpdate()->first();
        Guard::check($listing && $listing->live_from <= PartnerRules::now() && (! $listing->live_to || $listing->live_to >= $expires)
            && $listing->created_by !== $actor->subject && $actor->installation->listings($market->code, 'write'));
        $product = MarketProduct::verify($market, $listing);
        $master = CatalogAssets::publicRelease($link->master_uuid, $market->runtime_region, $data['expires']);
        Guard::check($master['kind'] === 'model' && $master['version'] === $link->accepted_version);
        $result += ['model' => $link->master_uuid, 'status' => 'public', 'expires' => $data['expires'],
            'version' => $master['version'], 'previous' => $data['previous'], 'translations' => [], 'assets' => []];
        foreach ($product['translations'] as $lang => $line) {
            Guard::check($line['reviewer_id'] !== $actor->adminId);
            $result['translations'][$lang] = ['title' => $line['title'], 'description' => $line['body']['text'],
                'specs' => $line['body']['specs'] ?? [], 'compatibility' => $line['body']['compatibility'] ?? [],
                'media' => $line['media']];
            foreach ($line['media'] as $image) {
                Guard::check(RegionalModules::installed('catalog.assets'), 409, 'ASSET_UNAVAILABLE');
                $receipt = DB::table('catalog_asset_receipts')->where(['market_key' => $market->code, 'state' => 'accepted',
                    'content_sha256' => $image['sha256'], 'purpose' => 'display'])->orderByDesc('id')->sharedLock()->first();
                Guard::check($receipt !== null, 409, 'ASSET_UNAVAILABLE');
                $asset = CatalogAssets::publicRelease($receipt->master_uuid, $market->runtime_region, $data['expires']);
                $tech = $asset['technical'];
                Guard::check($asset['kind'] === 'media' && $asset['version'] === $receipt->version
                    && hash_equals($receipt->release_digest, MasterPayload::digest($asset))
                    && $tech['license_ref'] === $receipt->license_ref && $tech['asset_ref'] === $receipt->asset_ref
                    && $tech['content_sha256'] === $image['sha256'] && str_starts_with($tech['mime'], $image['type'].'/'));
                $result['assets'][$image['sha256']] = $tech['mime'];
            }
        }
        foreach ($data['previous'] as $id) {
            MasterPayload::valid(MasterPayload::uuid($id) && $id !== $ref);
            $prior = DB::table('local_catalog_links')->where(['public_ref' => $id, 'local_kind' => 'product'])->lockForUpdate()->first();
            Guard::check($prior && $prior->master_uuid === $link->master_uuid
                && ! DB::table('site_listings')->where(['link_id' => $prior->id, 'status' => 'published'])->exists(), 409, 'ALIAS_CONFLICT');
        }
        $digest = MasterPayload::digest($result);
        DB::table('catalog_url_aliases')->where('link_id', $link->id)->update(['status' => 'withdrawn']);
        foreach (MasterPayload::LOCALES as $lang) {
            $prefix = ($lang === 'zh' ? '' : '/'.$lang).'/products/';
            foreach (array_unique([$ref, ...$data['previous']]) as $id) {
                $key = ['locale' => $lang, 'path' => $prefix.$id.'/'];
                $slot = DB::table('catalog_url_aliases')->where($key)->lockForUpdate()->first();
                Guard::check(! $slot || ($slot->market_id === $market->id && ($slot->link_id === $link->id
                    || ($slot->status === 'withdrawn' && $slot->revision < $data['revision']))), 409, 'ALIAS_CONFLICT');
                DB::table('catalog_url_aliases')->updateOrInsert($key, ['market_id' => $market->id,
                    'link_id' => $link->id, 'kind' => $id === $ref ? 'canonical' : 'alias',
                    'canonical_path' => $id === $ref ? null : $prefix.$ref.'/', 'status' => 'published',
                    'approval_ref' => $approval, 'digest' => $digest, 'revision' => $data['revision'],
                    'valid_until' => $expires, 'updated_at' => PartnerRules::now()]);
            }
        }

        return $result;
    }
}
