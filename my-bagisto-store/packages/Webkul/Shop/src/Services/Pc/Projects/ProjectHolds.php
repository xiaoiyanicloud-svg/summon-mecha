<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\MarketCalendar;
use Webkul\Shop\Services\Market\MarketProduct;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Market\StockSource;
use Webkul\Shop\Services\Market\SupplySource;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneReservationService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

final class ProjectHolds
{
    public static function required(object $quote): bool
    {
        foreach (DB::table('scene_quote_items')->where('quote_id', $quote->id)->get() as $line) {
            $item = SceneWorkflow::unpack($line->snapshot);
            if ($item['charge_type'] !== 'deposit' && in_array($item['kind'], ['robot', 'operator', 'accessory'], true)) {
                return true;
            }
        }

        return false;
    }

    public static function current(object $link): ?array
    {
        $group = DB::table('pc_reservation_scopes')->where('quote_scope_id', $link->id)->orderByDesc('id')->first();
        if (! $group) {
            return null;
        }
        $rows = DB::table('scene_reservations')->where(['quote_id' => $link->quote_id, 'hold_group' => $group->hold_group])->get();
        $expires = $rows->min('hold_expires_at');
        $status = $rows->pluck('state')->unique()->count() === 1 ? $rows->first()->state : 'incomplete';
        if ($status === 'held' && $expires <= PartnerRules::now()) {
            $status = 'expired';
        }

        return ['status' => $status, 'hold_group' => $group->hold_group, 'expires_at' => PartnerRules::iso($expires)];
    }

    /** 复用本区同一仓源、能力、市场日历和暂停记录。实际资源父锁和含缓冲的完整 BOM 由原场景服务处理。 */
    private static function resolve(object $market, array $data, array $refs, ?AdminAccess $actor): array
    {
        [$scope, , $quote] = $data;
        Shape::valid(array_is_list($refs) && count($refs) > 0 && count($refs) <= 100);
        foreach ($refs as $ref) {
            Shape::valid(Shape::uuid($ref));
        }
        $links = DB::table('market_resource_links')->where('market_id', $market->id)->whereIn('ref', $refs)
            ->orderBy('resource_id')->sharedLock()->get();
        Guard::check(count($links) === count($refs), 409, 'RESOURCE_UNASSIGNED');
        $schedule = SceneWorkflow::unpack($quote->schedule);
        $local = $actor?->installation ?? app(RegionRuntime::class);
        Guard::check($actor ? $local->calendars($market->code) :
            in_array($market->code, explode(',', (string) getenv('PC_CALENDAR_MARKETS', true)), true));
        $pins = [];
        foreach ($links->groupBy('source_id')->sortKeys() as $id => $batch) {
            $source = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'id' => $id])->sharedLock()->first();
            Guard::check($source !== null, 409, 'SOURCE_INELIGIBLE');
            $cap = DB::table('partner_capabilities')->where(['id' => $source->capability_id, 'market_id' => $market->id,
                'area_id' => $scope->area_id, 'flow' => $scope->flow])->sharedLock()->first();
            $ref = DB::table('local_catalog_links')->where('id', $source->link_id)->value('public_ref');
            Guard::check($cap && $ref, 409, 'SOURCE_INELIGIBLE');
            $product = MarketProduct::load($market, $ref);
            $units = max(1, $batch->where('kind', 'robot')->count());
            $facts = SupplySource::verify($local, $market, $product, $source, $cap, $scope->flow, null, $units);
            $stock = StockSource::inspect($market, $product, $facts, $units, $actor);
            Guard::check(in_array($stock['status'], ['service', 'available'], true), 409, 'SOURCE_INELIGIBLE');
            [$manifest, , $members] = MarketCalendar::members($market, $source);
            $until = min($manifest['valid_until'], $source->valid_until, PartnerRules::date($facts['authority']['valid_to']));
            Guard::check($manifest['area_ref'] === $facts['area']->ref && $manifest['capability_ref'] === $cap->ref
                && $facts['area']->timezone === $schedule['timezone'] && $until >= $schedule['occupies_until']
                && ($schedule['buffer_before_minutes'] ?? 0) >= $manifest['before']
                && ($schedule['buffer_after_minutes'] ?? 0) >= $manifest['after'], 409, 'SCHEDULE_OUTSIDE');
            foreach ($batch as $link) {
                Guard::check(isset($members[$link->ref]) && ! StockSource::policy($market, MarketCalendar::key($source, $link))['paused'],
                    409, 'RESOURCE_PAUSED');
                $pins[$link->resource_id] = [$link->identity_hash, $members[$link->ref]['revision'], $until,
                    Shape::digest($manifest), $facts['area']->city_code];
            }
        }
        ksort($pins, SORT_NUMERIC);

        return $pins;
    }

    private static function verifyRows(object $quote, string $group, array $pins): void
    {
        $rows = DB::table('scene_reservations')->where(['quote_id' => $quote->id, 'hold_group' => $group])
            ->orderBy('resource_id')->lockForUpdate()->get();
        Guard::check($rows->pluck('resource_id')->all() === array_keys($pins), 409, 'SLOT_TAKEN');
        foreach ($rows as $row) {
            [$identity, $version, $until, , $city] = $pins[$row->resource_id];
            $r = DB::table('scene_resources')->where('id', $row->resource_id)->lockForUpdate()->sole();
            Guard::check($r->identity_hash === $identity && $r->city === $city && $r->row_version === $version
                && $r->verification_expires_at >= $row->occupies_until && $row->occupies_until <= $until
                && $row->state === 'held' && $row->hold_expires_at > PartnerRules::now(), 409, 'SLOT_TAKEN');
        }
    }

    public static function change(AdminAccess $actor, object $market, string $ref, array $input, bool $release, string $key): array
    {
        Shape::fields($input, ['version', $release ? 'hold_group' : 'resource_refs']);
        $data = ProjectScope::quote($market, $ref, null, true);
        [, , $quote, $link] = $data;
        Guard::check($input['version'] === $quote->row_version, 409, 'VERSION_CONFLICT');
        $engine = app(SceneReservationService::class);
        if ($release) {
            Shape::valid(Shape::uuid($input['hold_group']));
            Guard::check(DB::table('pc_reservation_scopes')->where(['quote_scope_id' => $link->id,
                'hold_group' => $input['hold_group']])->lockForUpdate()->first() !== null, 404, 'NOT_FOUND');
            $result = $engine->release($quote->id, $input['hold_group'], $key, $actor->adminId);
        } else {
            ProjectScope::verify($market, $data, 'reserve', true, $actor);
            Shape::valid(is_array($input['resource_refs']));
            $pins = self::resolve($market, $data, $input['resource_refs'], $actor);
            try {
                $result = $engine->hold($quote->id, ['resource_ids' => array_keys($pins)], $key, $actor->adminId, $market->channel_id);
            } catch (SceneWorkflowException $e) {
                if (in_array($e->errorCode, ['SCENE_RESOURCE_CONFLICT', 'SCENE_ACTIVE_HOLD_EXISTS', 'SCENE_RESOURCE_RETURN_PENDING'], true)) {
                    throw new Guard(409, 'SLOT_TAKEN');
                }
                throw $e;
            }
            self::verifyRows($quote, $result['hold_group'], $pins);
            DB::table('pc_reservation_scopes')->insert(['quote_scope_id' => $link->id, 'hold_group' => $result['hold_group'],
                'members' => Shape::encode($input['resource_refs']), 'manifest_hash' => Shape::digest($pins),
                'held_by' => $actor->subject, 'created_at' => now('UTC')]);
        }

        return ['ref' => $ref, 'version' => $quote->row_version, 'status' => $result['state'],
            'hold_group' => $result['hold_group'], 'expires_at' => $result['expires_at'] ?? null];
    }

    public static function ensure(object $market, array $data, ?string $group): void
    {
        [, , $quote, $link] = $data;
        if (! self::required($quote)) {
            Shape::valid($group === null);

            return;
        }
        Guard::check(Shape::uuid($group), 409, 'HOLD_REQUIRED');
        $hold = DB::table('pc_reservation_scopes')->where(['quote_scope_id' => $link->id, 'hold_group' => $group])->lockForUpdate()->first();
        Guard::check($hold !== null, 409, 'HOLD_REQUIRED');
        $pins = self::resolve($market, $data, SceneWorkflow::unpack($hold->members), null);
        Guard::check($hold->manifest_hash === Shape::digest($pins), 409, 'RESOURCE_CHANGED');
        self::verifyRows($quote, $group, $pins);
    }
}
