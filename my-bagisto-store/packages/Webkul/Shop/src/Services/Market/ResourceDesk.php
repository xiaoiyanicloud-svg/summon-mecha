<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class ResourceDesk
{
    private static function context(AdminAccess $actor, Request $request, string $action): object
    {
        $code = (string) $request->headers->get('X-Admin-Market');
        Guard::check($actor->allows($actor->installation->region, $code, 'resource.read')
            && $actor->allows($actor->installation->region, $code, 'resource.'.$action)
            && hash_equals($actor->fingerprint(), (string) $request->headers->get('X-Admin-Scope')));
        Guard::check($actor->resourceAccess($code, $action), 503, 'FEATURE_DISABLED');
        $market = PartnerRules::market($actor->installation, $code);
        $request->attributes->set('pc.market', $market);
        $request->attributes->set('pc.locale', app()->getLocale());

        return $market;
    }

    public static function read(AdminAccess $actor, Request $request): array
    {
        return DB::transaction(static function () use ($actor, $request) {
            $market = self::context($actor, $request, 'read');
            $q = $request->query->all();
            $filter = $q['q'] ?? null;
            $limit = $q['limit'] ?? '20';
            Guard::check(! array_diff(array_keys($q), ['q', 'limit', 'sort', 'cursor'])
                && is_string($limit) && preg_match('/^(?:[1-9]|[1-3]\d|4[0-8])$/D', $limit)
                && ($q['sort'] ?? 'oldest') === 'oldest' && is_string($q['cursor'] ?? '')
                && ($filter === null || Shape::uuid($filter)), 400, 'INVALID_REQUEST');
            $cursor = new PcCursor($request, $actor->fingerprint().'|'.$market->code, 'resource.v1', $actor->installation->region);
            $last = $cursor->read($q['cursor'] ?? null);
            Guard::check($last !== null, 409, 'CURSOR_STALE');
            $query = DB::table('market_supply_sources')->where('market_id', $market->id)->where('id', '>', $last);
            if ($filter !== null) {
                $query->where('ref', $filter);
            }
            $rows = $query->orderBy('id')->limit((int) $limit + 1)->sharedLock()->get();
            $page = $rows->take((int) $limit);
            $items = [];
            foreach ($page as $source) {
                $line = StockSource::policy($market, $source) + ['sku_ref' => $source->sku_ref, 'sku' => $source->sku_code,
                    'stock_kind' => $source->source_kind, 'source_code' => $source->source_code, 'source_status' => $source->status,
                    'review_count' => self::reservations($market, $source)];
                if ($actor->installation->calendars($market->code)) {
                    $line['members'] = MarketCalendar::linked($market, $source);
                }
                if ($actor->allows($actor->installation->region, $market->code, 'offer.read')) {
                    try {
                        $link = DB::table('local_catalog_links')->where('id', $source->link_id)->sharedLock()->first();
                        $cap = DB::table('partner_capabilities')->where(['market_id' => $market->id,
                            'id' => $source->capability_id])->sharedLock()->first();
                        Guard::check($link && $cap, 409, 'SOURCE_INELIGIBLE');
                        $product = MarketProduct::load($market, $link->public_ref);
                        $facts = SupplySource::verify($actor->installation, $market, $product, $source, $cap, $cap->flow);
                        $line['stock'] = StockSource::inspect($market, $product, $facts, 1, $actor);
                    } catch (Guard $error) {
                        $line['blocked'] = $error->reason;
                    }
                }
                $items[] = $line;
            }

            return ['items' => $items, 'server_time' => PartnerRules::iso(PartnerRules::now()),
                'next_cursor' => count($rows) > (int) $limit ? $cursor->issue($page->last()->id) : null];
        }, 3);
    }

    private static function reservations(object $market, object $source): ?int
    {
        // 历史场景没有市场归属列。仅单一国内市场按关联商品保守通知，国际不根据商品猜测预约归属。
        $id = DB::table('local_catalog_links')->where(['id' => $source->link_id, 'local_kind' => 'product'])
            ->sharedLock()->value('local_id');
        if ($market->runtime_region !== 'CN' || ! $id || ! StockSource::singleChannel($id, $market)) {
            return null;
        }
        $query = DB::table('scene_resources as r')->join('scene_reservations as b', 'b.resource_id', '=', 'r.id')
            ->where('r.product_id', $id)->whereNull('b.returned_at')
            ->where(fn ($q) => $q->where('b.state', 'confirmed')->orWhere(fn ($held) => $held->where('b.state', 'held')
                ->where('b.hold_expires_at', '>', PartnerRules::now())));

        $count = $query->count();
        if ($count > 0 && DB::table('business_markets')->where('id', '<>', $market->id)->exists()) {
            return null;
        }

        return $count;
    }

    public static function pause(AdminAccess $actor, Request $request, string $ref, array $input): array
    {
        $market = self::context($actor, $request, 'pause');
        $input += ['until' => null];
        Shape::fields($input, ['reason', 'version', 'until']);
        PartnerRules::label($input['reason']);
        Shape::valid(Shape::uuid($ref) && is_int($input['version']) && $input['version'] >= 0);
        $end = $input['until'] === null ? null : PartnerRules::date($input['until']);
        $intent = [$ref, $input['version'], $input['reason'], $end];

        return RegionalCommand::once($request, [$actor->installation->region, $market->code, $actor->subject],
            'resource.pause', $intent, static function () use ($market, $ref, $input, $end, $actor, $request) {
                $scope = ['market_id' => $market->id, 'ref' => $ref];
                $source = DB::table('market_supply_sources')->where($scope)->first();
                $member = null;
                if (! $source && $actor->installation->calendars($market->code)) {
                    $member = DB::table('market_resource_links')->where($scope)->lockForUpdate()->first();
                    Guard::check($member && $member->ref === $ref, 404, 'NOT_FOUND');
                    $source = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'id' => $member->source_id])
                        ->sharedLock()->first();
                }
                Guard::check($source && ($member || $source->ref === $ref), 404, 'NOT_FOUND');
                if ($member) {
                    $key = MarketCalendar::key($source, $member);
                    $identity = ['market_id' => $market->id, 'sku_kind' => $key->sku_kind, 'sku_id' => $key->sku_id];
                    $anchor = DB::table('scene_resources')->where('id', $member->resource_id)->sharedLock()->first(['id']);
                } else {
                    // 同一 SKU 的别名先锁同一条源行，依次追加暂停版本。绝不改动实物、合同及原预约。
                    $identity = ['market_id' => $market->id, 'sku_kind' => $source->sku_kind, 'sku_id' => $source->sku_id];
                    $anchor = DB::table('market_supply_sources')->where($identity)->orderBy('id')->lockForUpdate()->first(['id']);
                    $source = DB::table('market_supply_sources')->where($scope + $identity)->sharedLock()->first();
                }
                Guard::check($anchor && $source, 409, 'VERSION_CONFLICT');
                $old = StockSource::policy($market, $member ? $key : $source);
                Guard::check($input['version'] === $old['version'], 409, 'VERSION_CONFLICT');
                Guard::check(! $old['paused'], 409, 'STATE_CONFLICT');
                $now = PartnerRules::now();
                Shape::valid($end === null || $end > $now);
                $count = $member ? MarketCalendar::reviewCount($member->resource_id) : self::reservations($market, $source);
                $version = $old['version'] + 1;
                $event = (string) Str::uuid();
                DB::table('market_resource_pauses')->insert($identity + ['ref' => $event, 'source_id' => $source->id,
                    'version' => $version, 'reason' => $input['reason'], 'until_at' => $end,
                    'paused_by' => $actor->adminId, 'review_count' => $count, 'created_at' => $now, 'updated_at' => $now]);
                AdminAudit::append($actor->subject, $market->code, 'resource.pause', $member ? 'calendar' : 'stock', $ref, 'success',
                    'pause', $request->attributes->get('pc.request_id'), ['version' => $version], $event);

                return ['ref' => $ref, 'version' => $version, 'status' => 'paused',
                    'review_count' => $count, 'until' => PartnerRules::iso($end)];
            });
    }
}
