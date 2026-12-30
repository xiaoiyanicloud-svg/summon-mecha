<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class ListingActions
{
    public static function apply(AdminAccess $actor, object $market, string $op, array $input, ?string $ref, string $requestId): array
    {
        $stamp = PartnerRules::now();
        $effective = $stamp;
        $reason = $op;
        $result = [];
        $action = $op === 'attach' ? 'offer.create' : 'listing.'.$op;
        if ($op === 'create') {
            [$row, $version] = self::draft($actor, $market, $input, $stamp);
            $values = ['status' => 'draft', 'release_rev' => $row->release_rev];
        } else {
            $target = $op === 'attach' ? ($input['listing_ref'] ?? null) : $ref;
            Shape::valid(Shape::uuid($target));
            $row = DB::table('site_listings')->where(['market_id' => $market->id, 'ref' => $target])->lockForUpdate()->first();
            Guard::check($row && $row->ref === $target, 404, 'NOT_FOUND');
            $version = $row->row_version + 1;
            if ($op === 'attach') {
                Guard::check($row->status === 'draft', 409, 'STATE_CONFLICT');
                $result = self::attach($actor, $market, $row, $input, $stamp);
                $values = ['status' => 'draft', 'release_rev' => $row->release_rev];
            } else {
                $scheduled = array_key_exists('effective_at', $input);
                Shape::fields($input, $scheduled ? ['version', 'reason', 'effective_at'] : ['version', 'reason']);
                PartnerRules::label($input['reason']);
                $reason = $input['reason'];
                Shape::valid(is_int($input['version']) && $input['version'] > 0);
                Guard::check($input['version'] === $row->row_version, 409, 'VERSION_CONFLICT');
                $requested = $scheduled ? PartnerRules::date($input['effective_at']) : $stamp;
                $offers = DB::table('market_offers')->where(['market_id' => $market->id, 'listing_id' => $row->id]);
                if ($op === 'publish') {
                    Guard::check($row->status === 'draft', 409, 'STATE_CONFLICT');
                    Guard::check($actor->subject !== $row->created_by);
                    $product = MarketProduct::verify($market, $row);
                    $ready = (clone $offers)->where('state', 'ready')->orderBy('id')->lockForUpdate()->get();
                    Guard::check($ready->isNotEmpty(), 409, 'NO_SUPPLY');
                    $effective = max($stamp, $requested);
                    foreach ($ready as $offer) {
                        Guard::check($actor->subject !== $offer->created_by);
                        $source = SupplySource::offer($actor->installation, $market, $row, $product, $offer);
                        Guard::check($effective < $source['source']->valid_until
                            && $effective < PartnerRules::date($source['authority']['valid_to']), 409, 'SOURCE_INELIGIBLE');
                    }
                    $offers->where('state', 'ready')->update(['state' => 'active', 'updated_at' => $stamp]);
                    $values = ['status' => 'published', 'live_from' => $effective, 'live_to' => null,
                        'release_rev' => $row->release_rev + 1, 'reviewed_by' => $actor->adminId];
                } else {
                    // 下架不依赖仍然有效的商品、伙伴、译文或仓源。无延迟撤销窗口。
                    Guard::check(in_array($row->status, ['draft', 'published'], true), 409, 'STATE_CONFLICT');
                    Shape::valid($requested <= $stamp);
                    $offers->whereIn('state', ['ready', 'active'])->update(['state' => 'withdrawn', 'updated_at' => $stamp]);
                    $values = ['status' => 'withdrawn', 'live_to' => $stamp, 'release_rev' => $row->release_rev + 1];
                }
            }
        }
        DB::table('site_listings')->where('id', $row->id)->update($values + ['row_version' => $version, 'updated_at' => $stamp]);
        $event = (string) Str::uuid();
        DB::table('listing_decisions')->insert(['ref' => $event, 'market_id' => $market->id, 'listing_id' => $row->id,
            'action' => $op, 'actor_ref' => $actor->subject, 'version' => $version, 'release_rev' => $values['release_rev'],
            'reason' => $reason, 'effective_at' => $effective, 'created_at' => $stamp]);
        AdminAudit::append($actor->subject, $market->code, $action, $op === 'attach' ? 'offer' : 'listing',
            $result['ref'] ?? $row->ref, 'success', $op, $requestId, ['version' => $version], $event);

        return $result + ['ref' => $row->ref, 'version' => $version, 'status' => $values['status'], 'release_rev' => $values['release_rev']];
    }

    private static function draft(AdminAccess $actor, object $market, array $input, string $stamp): array
    {
        $keys = ['product_ref', 'source', 'flow', 'channel', 'translation_refs'];
        Shape::fields($input, array_key_exists('link_ref', $input) ? [...$keys, 'link_ref'] : $keys);
        Shape::valid(Shape::uuid($input['product_ref']) && is_array($input['translation_refs'])
            && in_array($input['flow'], MarketDirectory::FLOWS, true) && in_array($input['source'], ['local_only', 'linked'], true));
        $product = MarketProduct::load($market, $input['product_ref'], true);
        $link = $product['link'];
        Guard::check($input['source'] === $link->origin && ($input['link_ref'] ?? null) === $link->master_uuid
            && $input['channel'] === $product['channel'], 409, 'SOURCE_INELIGIBLE');
        MarketProduct::translations($market, $product, $input['translation_refs']);
        $key = ['market_id' => $market->id, 'channel_id' => $market->channel_id, 'product_id' => $link->local_id, 'flow' => $input['flow']];
        $table = DB::table('site_listings')->where($key);
        $old = (clone $table)->lockForUpdate()->first();
        Guard::check(! $old || $old->status === 'withdrawn', 409, 'STATE_CONFLICT');
        $data = ['link_id' => $link->id, 'review_ref' => $product['review']->ref, 'created_by' => $actor->subject,
            'translation_refs' => Shape::encode($input['translation_refs']), 'reviewed_by' => null, 'live_from' => null, 'live_to' => null];
        if ($old) {
            $table->update($data);
        } else {
            $table->insert($data + $key + ['ref' => (string) Str::uuid(), 'created_at' => $stamp, 'updated_at' => $stamp]);
        }

        return [$table->sole(), ($old?->row_version ?? 0) + 1];
    }

    private static function attach(AdminAccess $actor, object $market, object $row, array $input, string $stamp): array
    {
        Shape::fields($input, ['listing_ref', 'sku_ref', 'capability_ref', 'source_ref', 'stock_kind', 'mode']);
        Shape::valid(Shape::uuid($input['source_ref']) && Shape::uuid($input['sku_ref']) && Shape::uuid($input['capability_ref']));
        $product = MarketProduct::verify($market, $row);
        $source = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'ref' => $input['source_ref']])
            ->sharedLock()->first();
        Guard::check($source && $source->sku_ref === $input['sku_ref'] && $source->source_kind === $input['stock_kind'],
            409, 'SOURCE_INELIGIBLE');
        $cap = DB::table('partner_capabilities')->where(['market_id' => $market->id, 'id' => $source->capability_id])
            ->sharedLock()->first();
        Guard::check($cap && $cap->ref === $input['capability_ref'] && $cap->mode === $input['mode'], 409, 'CAPABILITY_INACTIVE');
        SupplySource::verify($actor->installation, $market, $product, $source, $cap, $row->flow);
        $key = ['listing_id' => $row->id, 'capability_id' => $cap->id, 'sku_kind' => $source->sku_kind, 'sku_id' => $source->sku_id,
            'source_kind' => $source->source_kind, 'source_key' => $source->source_key];
        $table = DB::table('market_offers')->where($key);
        $prior = (clone $table)->lockForUpdate()->first();
        Guard::check(! $prior || ($prior->state === 'withdrawn' && $prior->seller_key === $source->seller_key
            && $prior->market_id === $market->id), 409, 'STATE_CONFLICT');
        $ref = $prior?->ref ?? (string) Str::uuid();
        $data = ['source_id' => $source->id, 'seller_key' => $source->seller_key, 'service_mode' => $cap->mode,
            'price_source' => $market->runtime_region === 'CN' ? 'domestic' : 'regional',
            'created_by' => $actor->subject, 'state' => 'ready', 'updated_at' => $stamp];
        if ($prior) {
            $table->update($data);
        } else {
            $table->insert($data + $key + ['ref' => $ref, 'market_id' => $market->id, 'created_at' => $stamp]);
        }

        return ['ref' => $ref, 'status' => 'ready', 'listing_ref' => $row->ref];
    }
}
