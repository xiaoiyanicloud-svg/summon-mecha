<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneAssetGuard;

final class DeliveryUnits
{
    private static function sale(object $market, object $hold, string $ref): string
    {
        $mapping = json_decode((string) getenv('PC_DELIVERY_UNITS', true), true, 10)[$market->code][$ref] ?? null;
        $partner = DB::table('regional_partners')->where(['market_id' => $market->id, 'id' => $hold->partner_id])->value('ref');
        $sku = DB::table('products')->where('id', $hold->product_id)->value('sku');
        Guard::check(($mapping['region'] ?? null) === 'INTL' && ($mapping['partner_ref'] ?? '') === $partner && $partner
            && Shape::uuid($mapping['approval_ref'] ?? null) && ($mapping['sku'] ?? '') === $sku && $sku
            && ($mapping['warehouse_id'] ?? null) === $hold->inventory_source_id
            && is_string($mapping['serial'] ?? null) && preg_match('/^[A-Z0-9_.:-]{1,64}$/D', $mapping['serial'])
            && PartnerRules::date($mapping['valid_until'] ?? null) > PartnerRules::now(), 409, 'UNIT_UNAVAILABLE');
        $serial = $mapping['serial'];
        Guard::check(! DB::table('device_binding')->where('sn', $serial)->lockForUpdate()->first()
            && ! DB::table('merchant_order_devices')->where('occupied_serial', $serial)->lockForUpdate()->first(),
            409, 'UNIT_UNAVAILABLE');

        return $serial;
    }

    private static function rental(object $ctx, object $hold, string $ref): array
    {
        $slot = DB::table('pc_rental_allocations')->where(['context_id' => $ctx->id, 'order_item_id' => $hold->order_item_id,
            'kind' => 'robot', 'status' => 'booked', 'ref' => $ref])->lockForUpdate()->first();
        Guard::check($slot !== null, 409, 'SCHEDULE_CONFLICT');
        $unit = DB::table('scene_resources')->where(['id' => $slot->resource_id, 'binding_id' => $slot->binding_id,
            'kind' => 'robot', 'state' => 'ready', 'row_version' => $slot->resource_rev])->lockForUpdate()->first();
        Guard::check($unit && $unit->product_id === $hold->product_id && ! DB::table('scene_reservations')
            ->where('resource_id', $slot->resource_id)->where(fn ($q) => $q->where(fn ($w) =>
                $w->where('state', 'held')->where('hold_expires_at', '>', now('UTC')))
                ->orWhere(fn ($w) => $w->where('state', 'confirmed')->whereNull('returned_at')))->lockForUpdate()->first(),
            409, 'SCHEDULE_CONFLICT');

        return [$slot, app(SceneAssetGuard::class)->forScene($slot->binding_id)];
    }

    public static function assign(object $market, object $ctx, $holds, int $id, array $refs, string $start, string $end): void
    {
        Shape::valid(array_is_list($refs) && count($refs) === $holds->sum('quantity'));
        $index = 0;
        foreach ($holds as $hold) {
            for ($n = 0; $n < $hold->quantity; $n++) {
                $ref = $refs[$index++];
                Shape::valid(Shape::uuid($ref));
                $slot = null;
                if ($ctx->flow === 'rent') {
                    [$slot, $serial] = self::rental($ctx, $hold, $ref);
                    Guard::check($start >= substr($slot->occupies_from, 0, 19) && $end <= substr($slot->occupies_until, 0, 19)
                        && $end <= substr($slot->service_end, 0, 19), 409, 'SCHEDULE_CONFLICT');
                } else {
                    $serial = self::sale($market, $hold, $ref);
                }
                $digest = Shape::digest(['serial', $serial]);
                Guard::check(! DB::table('market_delivery_units')->where('active_hash', $digest)->lockForUpdate()->first(),
                    409, 'UNIT_UNAVAILABLE');
                DB::table('market_delivery_units')->insert(['ref' => (string) Str::uuid(), 'fulfillment_id' => $id, 'hold_id' => $hold->id,
                    'rental_id' => $slot?->id, 'resource_ref' => $ref, 'serial_hash' => $digest, 'active_hash' => $digest,
                    'serial' => Crypt::encryptString($serial), 'status' => 'assigned', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            }
        }
    }

    private static function units(int $id, array $refs, array $states, bool $all = false)
    {
        Shape::valid(array_is_list($refs) && $refs !== [] && count($refs) === count(array_unique($refs)));
        foreach ($refs as $ref) {
            Shape::valid(Shape::uuid($ref));
        }
        $rows = DB::table('market_delivery_units')->where('fulfillment_id', $id)->orderBy('id')->lockForUpdate()->get();
        $chosen = $rows->filter(fn ($u) => in_array($u->status, $states, true) && in_array($u->ref, $refs, true));
        Guard::check(count($chosen) === count($refs) && (! $all || count($rows) === count($chosen)), 409, 'UNIT_UNAVAILABLE');

        return $chosen;
    }

    public static function ship(object $market, object $ctx, object $row, $holds, array $units): void
    {
        $refs = [];
        foreach ($units as $unit) {
            Shape::valid(is_array($unit));
            Shape::fields($unit, ['ref', 'serial']);
            Shape::valid(Shape::uuid($unit['ref']) && is_string($unit['serial']));
            $refs[$unit['ref']] = strtoupper(trim($unit['serial']));
        }
        Shape::valid(count($units) === count($refs));
        $rent = $ctx->flow === 'rent';
        foreach (self::units($row->id, array_keys($refs), ['assigned'], true) as $unit) {
            $hold = $holds->firstWhere('id', $unit->hold_id);
            $serial = $rent ? self::rental($ctx, $hold, $unit->resource_ref)[1] : self::sale($market, $hold, $unit->resource_ref);
            Guard::check(hash_equals($serial, $refs[$unit->ref]) && $unit->active_hash === Shape::digest(['serial', $serial]),
                409, 'UNIT_UNAVAILABLE');
            DB::table('market_delivery_units')->where('id', $unit->id)->update(['status' => 'shipped',
                'shipped_at' => now('UTC'), 'updated_at' => now('UTC')]);
        }
        foreach ($holds as $h) {
            if (! $rent) {
                self::release($ctx, $h, $h->quantity);
                Guard::check(DB::table('product_inventories')->where(['product_id' => $h->product_id,
                    'inventory_source_id' => $h->inventory_source_id, 'vendor_id' => 0])->where('qty', '>=', $h->quantity)
                    ->decrement('qty', $h->quantity) === 1, 409, 'STOCK_CONFLICT');
            }
            Guard::check(DB::table('order_items')->where(['order_id' => $ctx->order_id, 'id' => $h->order_item_id,
                'qty_ordered' => $h->quantity])->whereRaw('COALESCE(qty_shipped, 0) = 0')->update(['qty_shipped' => $h->quantity]) === 1,
                409, 'SHIPMENT_CONFLICT');
            DB::table('pc_market_holds')->where('id', $h->id)->update(['status' => $rent ? 'rented' : 'sold', 'updated_at' => now('UTC')]);
        }
        if ($rent) {
            DB::table('pc_rental_allocations')->where(['context_id' => $ctx->id, 'status' => 'booked'])
                ->update(['status' => 'shipped', 'shipped_at' => now('UTC')]);
        }
    }

    private static function release(object $ctx, object $hold, int $quantity): void
    {
        Guard::check(DB::table('product_ordered_inventories')->where(['product_id' => $hold->product_id,
            'channel_id' => $ctx->channel_id])->where('qty', '>=', $quantity)->decrement('qty', $quantity) === 1,
            409, 'STOCK_CONFLICT');
    }

    public static function handover(object $row, array $refs, string $status): void
    {
        self::units($row->id, $refs, ['shipped'], true);
        DB::table('market_delivery_units')->where('fulfillment_id', $row->id)->update(['status' => $status, 'updated_at' => now('UTC')]);
    }

    public static function receive(object $market, object $ctx, object $contract, object $row, array $input, string $action): string
    {
        $inspect = $action === 'inspect';
        Shape::valid(! array_diff(array_keys($input), $inspect
            ? ['version', 'units', 'evidence_ref', 'inspection_result', 'deductions'] : ['version', 'units', 'evidence_ref'])
            && is_array($input['units'] ?? null) && Shape::uuid($input['evidence_ref'] ?? null));
        $result = $input['inspection_result'] ?? null;
        Shape::valid(! $inspect || in_array($result, ['released', 'maintenance', 'repaired'], true));
        $states = ! $inspect ? ['in_use'] : ($result === 'repaired' ? ['maintenance'] : ['inspection']);
        $selected = self::units($row->id, $input['units'], $states);
        $deduct = $input['deductions'] ?? [];
        Shape::valid(is_array($deduct) && (! $deduct || (count($selected) === 1 && $result !== 'repaired')));
        foreach ($selected as $unit) {
            $h = DB::table('pc_market_holds')->where(['context_id' => $ctx->id, 'id' => $unit->hold_id])->lockForUpdate()->sole();
            $slot = DB::table('pc_rental_allocations')->where(['id' => $unit->rental_id, 'context_id' => $ctx->id,
                'kind' => 'robot'])->lockForUpdate()->sole();
            $status = ! $inspect ? 'inspection' : ($result === 'maintenance' ? 'maintenance' : 'released');
            $unitPatch = ['status' => $status, 'updated_at' => now('UTC')];
            $slotPatch = ['status' => $status];
            if (! $inspect) {
                $slotPatch['returned_at'] = $unitPatch['returned_at'] = now('UTC');
            } else {
                $slotPatch['inspected_at'] = $unitPatch['inspected_at'] = now('UTC');
                $slotPatch['inspection_result'] = $unitPatch['inspection'] = $result;
                if ($deduct) {
                    $slotPatch += self::deduct($market, $ctx, $contract, $h, $unit, $slot, $input);
                }
                if ($status === 'released') {
                    $slotPatch['released_at'] = now('UTC');
                    $unitPatch['active_hash'] = null;
                    self::release($ctx, $h, 1);
                }
            }
            DB::table('market_delivery_units')->where('id', $unit->id)->update($unitPatch);
            DB::table('pc_rental_allocations')->where('id', $slot->id)->update($slotPatch);
        }
        $states = DB::table('market_delivery_units')->where('fulfillment_id', $row->id)->lockForUpdate()->pluck('status');
        if ($states->contains('in_use')) {
            return 'in_use';
        }
        if ($states->contains('inspection')) {
            return 'inspection';
        }
        if ($states->contains('maintenance')) {
            return 'maintenance';
        }
        Guard::check($states->every(fn ($status) => $status === 'released'), 409, 'STATE_CONFLICT');
        DB::table('pc_rental_allocations')->where('context_id', $ctx->id)->where('kind', '<>', 'robot')
            ->whereNull('released_at')->update(['status' => 'released', 'released_at' => now('UTC')]);
        DB::table('pc_market_holds')->where('context_id', $ctx->id)->update(['status' => 'released', 'updated_at' => now('UTC')]);

        return 'returned';
    }

    private static function deduct(object $market, object $ctx, object $contract, object $hold, object $unit, object $slot, array $input): array
    {
        $d = $input['deductions'];
        Shape::fields($d, ['damage', 'overdue', 'approval_ref']);
        $policy = $contract->terms['deduction_policy'] ?? [];
        Shape::valid(Shape::uuid($d['approval_ref']));
        $proof = json_decode((string) getenv('PC_FINANCE_EVIDENCE', true), true, 12)[$market->code][$d['approval_ref']] ?? null;
        Guard::check(($proof['region'] ?? null) === 'INTL' && ($proof['unit_ref'] ?? null) === $unit->ref
            && ($proof['contract_ref'] ?? null) === $contract->ref && ($proof['evidence_ref'] ?? null) === $input['evidence_ref']
            && ($proof['result'] ?? null) === 'deduction_approved' && Shape::uuid($policy['clause_ref'] ?? null)
            && ($proof['clause_ref'] ?? '') === $policy['clause_ref'] && is_int($proof['reviewer_id'] ?? null)
            && DB::table('admins')->where(['id' => $proof['reviewer_id'], 'status' => 1])->sharedLock()->first(),
            409, 'DEDUCTION_NOT_APPROVED');
        $damage = LocalMoney::parse($market, $d['damage'], false);
        $overdue = LocalMoney::parse($market, $d['overdue'], false);
        $total = $damage + $overdue;
        Guard::check($total > 0 && ($overdue === 0 || $slot->returned_at > $slot->service_end)
            && $total === LocalMoney::parse($market, $proof['amount'] ?? null)
            && $total <= LocalMoney::parse($market, $policy['unit_cap'] ?? null), 409, 'DEDUCTION_NOT_APPROVED');
        $snap = DB::table('pc_order_line_snapshots')->where('order_item_id', $hold->order_item_id)->sole();
        $max = (int) json_decode($snap->amounts, true)['deposit_separate_minor'];
        Guard::check($total <= intdiv($max, $snap->quantity), 409, 'DEDUCTION_NOT_APPROVED');
        $source = DB::table('regional_money_entries')->where(['order_id' => $ctx->order_id, 'kind' => 'deposit'])->lockForUpdate()->sole();
        $attempt = DB::table('payment_attempts')->where('id', $source->attempt_id)->lockForUpdate()->sole();
        $sum = MoneyBook::summary($ctx->order_id);
        $held = DB::table('pc_refund_allocations')->where(['source_id' => $source->id, 'status' => 'held'])->lockForUpdate()
            ->get()->sum('amount_minor');
        Guard::check($sum['deposit'] + $sum['deposit_return'] + $sum['deduction'] - $held >= $total, 409, 'DEPOSIT_EXCEEDED');
        MoneyBook::append($attempt, Shape::digest(['deduction', $d['approval_ref']]), 'deduction', -$total,
            PartnerRules::now(), $proof['reviewer_id'], null, $source->id);

        return ['damage_minor' => $damage, 'overdue_minor' => $overdue];
    }
}
