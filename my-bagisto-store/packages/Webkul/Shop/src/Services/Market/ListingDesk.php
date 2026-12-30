<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class ListingDesk
{
    private static function context(AdminAccess $actor, Request $request, string $step): array
    {
        $code = (string) $request->headers->get('X-Admin-Market');
        Guard::check($actor->allows($actor->installation->region, $code, 'listing.read')
            && hash_equals($actor->fingerprint(), (string) $request->headers->get('X-Admin-Scope')));
        $desk = $actor->listingDesk($code)[0] ?? null;
        Guard::check($desk !== null, 503, 'FEATURE_DISABLED');
        if ($step !== 'index') {
            Guard::check($actor->allows($actor->installation->region, $code, match ($step) {
                'offers' => 'offer.read', 'attach' => 'offer.create', 'price' => 'pricing.write',
                default => 'listing.'.$step,
            }));
            Guard::check($desk[$step], 503, 'FEATURE_DISABLED');
        }
        $market = PartnerRules::market($actor->installation, $code);
        $request->attributes->set('pc.market', $market);
        $request->attributes->set('pc.locale', app()->getLocale());

        return [$market, $desk];
    }

    public static function write(AdminAccess $actor, Request $request, string $step, array $data, ?string $ref = null): array
    {
        [$market] = self::context($actor, $request, $step);

        return RegionalCommand::once($request, [$actor->installation->region, $market->code, $actor->subject],
            $step === 'price' ? 'pricing.write' : 'listing.'.$step, [$ref, $data], static fn () => $step === 'price'
                ? PriceBook::publish($actor, $market, $ref, $data, $request->attributes->get('pc.request_id'))
                : ListingActions::apply($actor, $market, $step, $data, $ref, $request->attributes->get('pc.request_id')));
    }

    public static function read(AdminAccess $actor, Request $request, string $step): array
    {
        return DB::transaction(static function () use ($actor, $request, $step) {
            [$market, $desk] = self::context($actor, $request, $step);
            $q = $request->query->all();
            $limit = $q['limit'] ?? '24';
            $offers = $step === 'offers';
            $candidates = ($q['candidates'] ?? '') === '1';
            $filter = $q['q'] ?? null;
            $listing = $q['listing_ref'] ?? null;
            Guard::check(! array_diff(array_keys($q), ['limit', 'q', 'cursor', 'sort', 'candidates', 'listing_ref'])
                && in_array($q['candidates'] ?? null, [null, '1'], true)
                && is_string($limit) && preg_match('/^(?:[1-9]|[1-3][0-9]|4[0-8])$/D', $limit)
                && is_string($q['cursor'] ?? '') && ($q['sort'] ?? 'oldest') === 'oldest'
                && ($filter === null || Shape::uuid($filter))
                && ($listing === null || ($offers && Shape::uuid($listing))), 400, 'INVALID_REQUEST');
            Guard::check(! $candidates || $desk[$offers ? 'attach' : 'create']);
            $cursor = new PcCursor($request, $actor->fingerprint().'|'.$market->code, 'supply.v1', $actor->installation->region);
            $last = $cursor->read($q['cursor'] ?? null);
            Guard::check($last !== null, 409, 'CURSOR_STALE');
            $table = $offers ? ($candidates ? 'market_supply_sources' : 'market_offers')
                : ($candidates ? 'catalog_localizations' : 'site_listings');
            $rows = DB::table($table)->where('market_id', $market->id)->where('id', '>', $last);
            $selected = null;
            if ($filter) {
                $rows->where('ref', $filter);
            }
            if ($listing) {
                $selected = DB::table('site_listings')->where(['market_id' => $market->id, 'ref' => $listing])->sharedLock()->first();
                Guard::check($selected !== null, 404, 'NOT_FOUND');
                $candidates ? $rows->where('link_id', $selected->link_id) : $rows->where('listing_id', $selected->id);
            }
            if ($candidates) {
                $rows->where('status', 'approved');
                if (! $offers) {
                    $rows->where('locale', 'zh');
                } else {
                    Guard::check($selected && $selected->status === 'draft', 409, 'STATE_CONFLICT');
                    $rows->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('market_offers')
                        ->where('listing_id', $selected->id)->where('market_id', $market->id)
                        ->whereIn('state', ['ready', 'active'])->whereColumn('source_id', 'market_supply_sources.id'));
                }
            }
            $results = $rows->orderBy('id')->limit((int) $limit + 1)->sharedLock()->get();
            $page = $results->take((int) $limit);
            $items = [];
            foreach ($page as $row) {
                $items[] = $offers ? self::offer($actor, $market, $row, $selected, $candidates, $desk)
                    : self::listing($actor, $market, $row, $candidates);
            }

            return ['items' => $items, 'server_time' => PartnerRules::iso(PartnerRules::now()),
                'next_cursor' => count($results) > (int) $limit ? $cursor->issue($page->last()->id) : null];
        }, 3);
    }

    private static function listing(AdminAccess $actor, object $market, object $row, bool $pending): array
    {
        $result = ['ref' => $row->ref, 'status' => $row->status];
        if (! $pending) {
            $result += ['flow' => $row->flow, 'version' => $row->row_version, 'release_rev' => $row->release_rev,
                'live_from' => PartnerRules::iso($row->live_from), 'live_to' => PartnerRules::iso($row->live_to)];
        }
        if (! $pending && $row->status === 'draft') {
            $authors = DB::table('market_offers')->where(['market_id' => $market->id, 'listing_id' => $row->id,
                'state' => 'ready'])->pluck('created_by');
            $result['can_review'] = $row->created_by !== $actor->subject && $authors->isNotEmpty()
                && ! $authors->containsStrict($actor->subject);
        }
        try {
            if ($pending) {
                $ref = DB::table('local_catalog_links')->where('id', $row->link_id)->value('public_ref');
                Guard::check(is_string($ref), 404, 'NOT_FOUND');
                $product = MarketProduct::load($market, $ref);
                $refs = DB::table('catalog_localizations')->where(['market_id' => $market->id, 'link_id' => $row->link_id,
                    'content_rev' => $row->content_rev, 'status' => 'approved'])->orderBy('id')->pluck('ref')->all();
                $product['translations'] = MarketProduct::translations($market, $product, $refs);
            } else {
                $product = MarketProduct::verify($market, $row);
            }
            $link = $product['link'];
            $result += ['product_ref' => $link->public_ref, 'source' => $link->origin, 'link_ref' => $link->master_uuid,
                'channel' => $product['channel'], 'sku' => $product['item']['sku'], 'translations' => []];
            foreach ($product['translations'] as $lang => $text) {
                $result['translations'][$lang] = ['ref' => $text['ref'], 'title' => $text['title'],
                    'description' => $text['body']['text'], 'seo_title' => $text['seo']['title']];
            }
        } catch (Guard $failure) {
            $result['blocked'] = $failure->reason;
        }

        return $result;
    }

    private static function offer(AdminAccess $actor, object $market, object $row, ?object $listing, bool $candidate, array $desk): array
    {
        $summary = ['ref' => $row->ref, 'status' => $candidate ? $row->status : $row->state];
        try {
            $listing ??= DB::table('site_listings')->where(['id' => $row->listing_id, 'market_id' => $market->id])
                ->sharedLock()->first();
            Guard::check($listing !== null, 404, 'NOT_FOUND');
            $product = MarketProduct::verify($market, $listing);
            $cap = DB::table('partner_capabilities')->where(['market_id' => $market->id, 'id' => $row->capability_id])->sharedLock()->first();
            $source = $candidate ? $row : DB::table('market_supply_sources')->where(['market_id' => $market->id, 'id' => $row->source_id])
                ->sharedLock()->first();
            Guard::check($cap && $source, 409, 'SOURCE_INELIGIBLE');
            $facts = SupplySource::verify($actor->installation, $market, $product, $source, $cap, $listing->flow, $candidate ? null : $row);
            $summary += ['listing_ref' => $listing->ref, 'sku_ref' => $source->sku_ref, 'sku' => $source->sku_code,
                'source_ref' => $source->ref, 'stock_kind' => $source->source_kind, 'source_code' => $source->source_code,
                'capability_ref' => $cap->ref, 'mode' => $cap->mode, 'city' => $facts['area']->city_code,
                'partner' => $facts['partner']->display_name, 'ceiling' => $facts['ceiling'], 'blocked_at' => $facts['blocked_at'],
                'valid_to' => min($facts['authority']['valid_to'], PartnerRules::iso($source->valid_until))];
            if (! $candidate && $desk['resources']) {
                $summary['stock'] = StockSource::inspect($market, $product, $facts, 1, $actor);
                if ($actor->installation->calendars($market->code)) {
                    $summary['members'] = MarketCalendar::linked($market, $source);
                }
            }
            if (! $candidate && $desk['prices'] && in_array($row->state, ['active', 'ready'], true)) {
                $summary['price'] = PriceBook::current($market, $listing, $row, 'standard', $actor);
                if ($desk['price']) {
                    $summary['pending_price'] = PriceBook::pending($market, $row, $actor);
                }
            }
        } catch (Guard $failure) {
            $summary['blocked'] = $failure->reason;
        }

        return $summary;
    }
}
