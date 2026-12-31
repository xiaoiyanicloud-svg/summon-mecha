<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\MarketCalendar;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Market\StockSource;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class RentalAllocations
{
    private const OPEN = ['booked', 'shipped', 'inspection', 'maintenance'];

    private static function rules(): ?array
    {
        $source = getenv('PC_RENTAL_LINKS', true);
        if (! $source) {
            return null;
        }
        $p = json_decode($source, true, 6);
        if (! in_array($p['region'] ?? '', ['CN', 'INTL'], true) || ! Shape::uuid($p['approval_ref'] ?? null)
            || ! is_string($p['instance_tag'] ?? null)
            || ! preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $p['instance_tag'])
            || ! is_array($p['markets'] ?? null)
            || ! DB::table('region_identity')->where(['id' => 1, 'region' => $p['region'], 'instance_tag' => $p['instance_tag']])
                ->whereNotNull('verified_at')->exists() || ! RegionalModules::installed('pc.rentals')) {
            throw new \RuntimeException('INVALID_STATE:排期配置未通过本区校验。', 409);
        }

        return $p;
    }

    public static function enabled(object $market): bool
    {
        $rules = self::rules();

        return $rules && $rules['region'] === $market->runtime_region && ($rules['markets'][$market->code] ?? false) === true;
    }

    public static function blocked(object $resource, array $interval): bool
    {
        if (! self::rules()) {
            return false;
        }
        $records = DB::table('pc_rental_allocations')->where('resource_id', $resource->id)->whereIn('status', self::OPEN);
        // 机身与配件出库后不能单凭计划结束解锁。人员及其他班次按含缓冲的半开区间计算。
        if (! in_array($resource->kind, ['robot', 'accessory'], true)) {
            $records->where('occupies_from', '<', $interval['occupies_until'])->where('occupies_until', '>', $interval['occupies_from']);
        }

        return $records->lockForUpdate()->first(['id']) !== null;
    }

    public static function count(int $id): int
    {
        return self::rules() ? DB::table('pc_rental_allocations')->where('resource_id', $id)->whereIn('status', self::OPEN)->count() : 0;
    }

    public static function reserve(object $market, object $context, object $line, array $state, ?int $merchant): void
    {
        Guard::check(DB::transactionLevel() > 0 && self::enabled($market) && $context->flow === 'rent'
            && $market->id === $context->market_id && $line->order_id === $context->order_id
            && ($market->runtime_region !== 'CN' || $merchant), 409, 'SCHEDULE_DISABLED');
        $calendar = $state['calendar'];
        $robots = 0;
        foreach ($calendar['members'] as $member) {
            $r = DB::table('scene_resources')->where('id', $member['id'])->lockForUpdate()->first();
            $window = $member['interval'];
            Guard::check($r && $r->row_version === $member['revision'] && $r->kind === $member['kind']
                && $r->state === 'ready' && ! self::blocked($r, $window), 409, 'SCHEDULE_CONFLICT');
            if ($r->kind === 'robot') {
                $robots++;
                Guard::check($r->binding_id && ! DB::table('scene_reservations')->where('resource_id', $r->id)
                    ->where(fn ($q) => $q->where(fn ($w) => $w->where('state', 'held')->where('hold_expires_at', '>', now('UTC')))
                        ->orWhere(fn ($w) => $w->where('state', 'confirmed')->whereNull('returned_at')))
                    ->lockForUpdate()->first(), 409, 'SCHEDULE_CONFLICT');
            }
            DB::table('pc_rental_allocations')->insert($window + [
                'ref' => (string) Str::uuid(), 'context_id' => $context->id, 'order_item_id' => $line->id,
                'resource_id' => $r->id, 'binding_id' => $r->binding_id, 'resource_rev' => $r->row_version,
                'merchant_order_id' => $merchant, 'kind' => $r->kind, 'link_ref' => $member['ref'],
                'source_id' => $state['facts']['source']->id, 'service_end' => $calendar['schedule']['service_ends_at'],
                'status' => 'booked', 'created_at' => now('UTC')]);
        }
        Guard::check($robots === (int) $line->qty_ordered, 409, 'SCHEDULE_INCOMPLETE');
    }

    public static function cancel(object $context): void
    {
        if ($context->flow !== 'rent') {
            return;
        }
        $lines = DB::table('pc_rental_allocations')->where('context_id', $context->id)->orderBy('resource_id')->lockForUpdate()->get();
        Guard::check($lines->isNotEmpty() && $lines->every(fn ($v) => $v->status === 'booked'), 409, 'SCHEDULE_CONFLICT');
        DB::table('pc_rental_allocations')->where('context_id', $context->id)->update(['status' => 'canceled', 'released_at' => now('UTC')]);
    }

    public static function shipment(object $order, ?int $binding): void
    {
        if (! self::rules()) {
            return;
        }
        $context = $order->bagisto_order_id ? DB::table('pc_order_contexts')
            ->where(['order_id' => $order->bagisto_order_id, 'flow' => 'rent', 'source' => 'pc.cn'])->first() : null;
        $active = $binding ? DB::table('pc_rental_allocations')->where('binding_id', $binding)->where('kind', 'robot')
            ->whereIn('status', self::OPEN)->lockForUpdate()->get() : collect();
        if (! $context && $active->isEmpty()) {
            return;
        }
        $unit = $active->first();
        if (! $context || count($active) !== 1 || $unit->context_id !== $context->id || $unit->merchant_order_id !== $order->id
            || $unit->status !== 'booked' || $unit->service_end <= PartnerRules::now()) {
            throw new \RuntimeException('INVALID_STATE:机身不属于本单或排期已失效。', 409);
        }
        $market = DB::table('business_markets')->where('id', $context->market_id)->firstOrFail();
        $source = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'id' => $unit->source_id])->firstOrFail();
        $planned = DB::table('pc_rental_allocations')->where('merchant_order_id', $order->id)->orderBy('resource_id')->lockForUpdate()->get();
        foreach ($planned as $entry) {
            $r = DB::table('scene_resources')->where('id', $entry->resource_id)->lockForUpdate()->firstOrFail();
            $link = DB::table('market_resource_links')->where(['ref' => $entry->link_ref, 'source_id' => $source->id,
                'resource_id' => $r->id, 'market_id' => $market->id])->firstOrFail();
            if ($r->state !== 'ready' || $r->row_version !== $entry->resource_rev || $r->identity_hash !== $link->identity_hash
                || $r->binding_id !== $entry->binding_id || $r->verification_expires_at < $entry->occupies_until
                || StockSource::policy($market, $source)['paused'] || StockSource::policy($market, MarketCalendar::key($source, $link))['paused']) {
                throw new \RuntimeException('INVALID_STATE:资源暂停或证据变更，请重新核实。', 409);
            }
        }
        DB::table('pc_rental_allocations')->where('id', $unit->id)->update(['status' => 'shipped', 'shipped_at' => now('UTC')]);
    }

    /** 商家验机已经更新 SKU 和仓库汇总，这里只按实机释放一次 Bagisto 的渠道预占。 */
    public static function returned(int $merchant): void
    {
        if (! self::rules()) {
            return;
        }
        $allocated = DB::table('pc_rental_allocations')->where('merchant_order_id', $merchant)
            ->where('kind', 'robot')->orderBy('resource_id')->lockForUpdate()->get();
        if ($allocated->isEmpty()) {
            return;
        }
        $units = DB::table('merchant_order_devices')->where('merchant_order_id', $merchant)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('binding_id');
        $row = DB::table('pc_order_contexts')->where('id', $allocated->first()->context_id)->firstOrFail();
        $released = 0;
        foreach ($allocated as $unit) {
            if ($unit->released_at) {
                continue;
            }
            $device = $units->get($unit->binding_id);
            if (! $device || ! $device->returned_at) {
                continue;
            }
            $status = ! $device->inspected_at ? 'inspection' : ($device->occupied_serial ? 'maintenance' : 'released');
            $patch = ['status' => $status, 'returned_at' => $device->returned_at, 'inspected_at' => $device->inspected_at,
                'inspection_result' => $device->inspection_result, 'damage_minor' => $device->damage_cents ?? 0,
                'overdue_minor' => $device->overdue_cents ?? 0];
            if ($status === 'released') {
                $patch['released_at'] = now('UTC');
                $released++;
            }
            DB::table('pc_rental_allocations')->where('id', $unit->id)->update($patch);
        }
        if ($released) {
            $line = DB::table('order_items')->where(['id' => $allocated->first()->order_item_id, 'order_id' => $row->order_id])
                ->lockForUpdate()->firstOrFail();
            Guard::check((int) $line->qty_shipped === 0, 409, 'STATE_CONFLICT');
            $managed = DB::table('product_attribute_values as v')->join('attributes as a', 'a.id', '=', 'v.attribute_id')
                ->where(['a.code' => 'manage_stock', 'v.product_id' => $line->product_id])->sharedLock()->get(['v.boolean_value']);
            Guard::check(count($managed) === 1, 409, 'STATE_CONFLICT');
            if ($managed[0]->boolean_value) {
                DB::table('product_inventories')->where('product_id', $line->product_id)->orderBy('id')->lockForUpdate()->get();
                $q = DB::table('product_ordered_inventories')->where(['product_id' => $line->product_id, 'channel_id' => $row->channel_id]);
                Guard::check((clone $q)->lockForUpdate()->value('qty') >= $released
                    && $q->where('qty', '>=', $released)->decrement('qty', $released) === 1, 409, 'STATE_CONFLICT');
            }
        }
        if (! DB::table('pc_rental_allocations')->where(['merchant_order_id' => $merchant, 'kind' => 'robot'])
            ->whereNull('inspected_at')->lockForUpdate()->first()) {
            DB::table('pc_rental_allocations')->where('merchant_order_id', $merchant)->where('kind', '!=', 'robot')
                ->whereNull('released_at')->update(['status' => 'released', 'released_at' => now('UTC')]);
        }
    }

    public static function publicUnits(object $context): array
    {
        if (! RegionalModules::installed('pc.rentals')) {
            return [];
        }

        return DB::table('pc_rental_allocations')->where(['context_id' => $context->id, 'kind' => 'robot'])
            ->orderBy('id')->get()->map(static fn ($unit) => [
                'ref' => $unit->ref, 'status' => $unit->status, 'inspection' => $unit->inspection_result,
                'overdue' => ! $unit->returned_at && ! $unit->released_at && $unit->service_end <= PartnerRules::now(),
                'damage_minor' => (string) $unit->damage_minor, 'overdue_minor' => (string) $unit->overdue_minor,
            ])->all();
    }
}
