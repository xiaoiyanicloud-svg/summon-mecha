<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\MarketProduct;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Market\StockSource;
use Webkul\Shop\Services\Market\SupplySource;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class DeliveryDesk
{
    public static function read(Request $request, AdminAccess $actor, object $market, array $input, ?string $ref): array
    {
        Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['cursor', 'limit', 'flow']));
        $query = DB::table('pc_order_contexts')->where(['market_id' => $market->id, 'source' => 'pc.intl'])
            ->whereIn('flow', ['buy', 'parts', 'rent']);
        if (isset($input['flow'])) {
            Shape::valid(in_array($input['flow'], ['buy', 'parts', 'rent'], true));
            $query->where('flow', $input['flow']);
        }
        $map = static function ($ctx) use ($market, $ref) {
            $order = DB::table('orders')->where('id', $ctx->order_id)->sole();
            $row = DB::table('market_fulfillments')->where('context_id', $ctx->id)->first();
            $out = ['ref' => $ctx->ref, 'version' => $row->version ?? 0, 'display_no' => $order->increment_id, 'flow' => $ctx->flow,
                'status' => $row->status ?? ($order->status === 'processing' ? 'ready' : $order->status),
                'order_ref' => CustomerRecords::ref($market, 'orders', $ctx->order_id)];
            if (! $ref) {
                return $out;
            }
            $out['funded'] = MoneyBook::confirmed($ctx);
            $out['contract_ref'] = MarketContract::read($ctx)->ref;
            $out['timezone'] = $ctx->service_timezone;
            $out['schedule'] = $row ? json_decode($row->schedule, true) : null;
            foreach (DB::table('pc_market_holds')->where('context_id', $ctx->id)->get() as $hold) {
                $out['partner_ref'] = DB::table('regional_partners')->where(['id' => $hold->partner_id,
                    'market_id' => $market->id])->value('ref');
                $out['capability_ref'] = DB::table('partner_capabilities')->where(['id' => $hold->capability_id,
                    'market_id' => $market->id])->value('ref');
                $out['items'][] = ['line_ref' => CustomerRecords::ref($market, 'order_items', $hold->order_item_id),
                    'quantity' => $hold->quantity, 'status' => $hold->status, 'rental_refs' => DB::table('pc_rental_allocations')
                        ->where(['context_id' => $ctx->id, 'order_item_id' => $hold->order_item_id, 'kind' => 'robot'])->pluck('ref')->all()];
            }
            if ($row) {
                $out['units'] = DB::table('market_delivery_units')->where('fulfillment_id', $row->id)
                    ->get(['ref', 'status', 'resource_ref', 'inspection'])->all();
            }

            return $out;
        };
        if ($ref) {
            $row = $query->where('ref', $ref)->first();
            Guard::check($row !== null, 404, 'NOT_FOUND');

            return $map($row);
        }

        return CustomerRecords::page($request, $query, 'fulfillment.'.$actor->fingerprint(), $input, $map, 'INTL');
    }

    public static function clear(object $ctx): bool
    {
        return MoneyBook::confirmed($ctx) && ! DB::table('after_sale')->where('order_id', $ctx->order_id)
            ->where(fn ($q) => $q->whereIn('status', ['applied', 'reviewing'])
                ->orWhere(fn ($s) => $s->where('status', 'approved')->whereIn('type', ['refund', 'return_refund'])))
            ->sharedLock()->first() && ! DB::table('payment_attempts')->where('order_id', $ctx->order_id)
            ->whereIn('operation', ['refund', 'deposit_return'])->whereNotIn('status', ['rejected', 'failed', 'expired', 'confirmed'])
            ->sharedLock()->first();
    }

    private static function eligible(AdminAccess $actor, object $market, object $ctx, object $contract, $holds): array
    {
        Guard::check(self::clear($ctx) && MoneyBook::summary($ctx->order_id)['refund'] === 0 && $holds->isNotEmpty(),
            409, 'FULFILLMENT_BLOCKED');
        $identity = null;
        foreach ($holds as $h) {
            $line = DB::table('pc_order_line_snapshots')->where(['context_id' => $ctx->id,
                'order_item_id' => $h->order_item_id])->sole();
            $offer = DB::table('market_offers')->where(['id' => $line->offer_id, 'market_id' => $market->id])->sharedLock()->sole();
            $listing = DB::table('site_listings')->where(['id' => $offer->listing_id, 'market_id' => $market->id])->sharedLock()->sole();
            $product = MarketProduct::verify($market, $listing);
            $facts = SupplySource::offer($actor->installation, $market, $listing, $product, $offer, $h->quantity);
            $partner = $facts['partner'];
            $cap = $facts['cap'];
            $one = [$partner->id, $cap->id, $partner->ref, $cap->ref];
            $identity ??= $one;
            $stock = StockSource::inspect($market, $product, $facts, $h->quantity, $actor);
            Guard::check($one === $identity && $facts['ceiling'] === 'full' && $partner->id === $h->partner_id
                && $cap->id === $h->capability_id && $cap->area_id === $ctx->area_id && $listing->flow === $ctx->flow
                && $offer->seller_key === $contract->seller_ref && $h->status === 'held' && $line->quantity === $h->quantity
                && $listing->product_id === $h->product_id && $offer->source_kind === 'warehouse'
                && $offer->source_key === (string) $h->inventory_source_id && ! $stock['paused']
                && ($stock['reserved'] ?? 0) >= $h->quantity, 409, 'SUPPLY_CHANGED');
        }

        return $identity;
    }

    public static function change(AdminAccess $actor, object $market, string $ref, string $action, array $input): array
    {
        $hint = DB::table('pc_order_contexts')->where(['market_id' => $market->id, 'ref' => $ref, 'source' => 'pc.intl'])->first();
        Guard::check($hint !== null, 404, 'NOT_FOUND');
        [$order, $ctx, $contract] = MoneyBook::order($market, $hint->order_id);
        $q = DB::table('market_fulfillments')->where(['market_id' => $market->id, 'context_id' => $ctx->id]);
        $row = (clone $q)->lockForUpdate()->first();
        Guard::check(($row->version ?? 0) === ($input['version'] ?? null)
            && ($action === 'assign') === ! $row && $order->status === 'processing', 409, 'VERSION_CONFLICT');
        $holds = DB::table('pc_market_holds')->where('context_id', $ctx->id)->orderBy('product_id')->lockForUpdate()->get();
        if (in_array($action, ['assign', 'ship'], true)) {
            [$partner, $cap, $partnerRef, $capRef] = self::eligible($actor, $market, $ctx, $contract, $holds);
        }
        $evidence = $input['evidence_ref'] ?? $input['receipt_ref'] ?? null;
        $now = PartnerRules::now();
        $extra = [];
        if ($action === 'assign') {
            Shape::fields($input, ['version', 'partner_ref', 'capability_ref', 'schedule', 'resource_refs']);
            $schedule = $input['schedule'];
            Shape::valid(is_array($schedule));
            Shape::fields($schedule, ['start_at', 'end_at']);
            $start = PartnerRules::date($schedule['start_at']);
            $end = PartnerRules::date($schedule['end_at']);
            Guard::check($partnerRef === $input['partner_ref'] && $capRef === $input['capability_ref']
                && $start < $end && $end > $now && is_array($input['resource_refs']), 409, 'SUPPLY_CHANGED');
            $evidence = $ctx->ref;
            $id = DB::table('market_fulfillments')->insertGetId(['ref' => $ctx->ref, 'context_id' => $ctx->id,
                'market_id' => $market->id, 'partner_id' => $partner, 'capability_id' => $cap,
                'schedule' => Shape::encode($schedule), 'status' => 'assigned', 'assigned_by' => $actor->adminId,
                'created_at' => $now, 'updated_at' => $now]);
            DeliveryUnits::assign($market, $ctx, $holds, $id, $input['resource_refs'], $start, $end);
            $status = 'assigned';
        } else {
            $id = $row->id;
            if ($action === 'ship') {
                Shape::valid(! array_diff(array_keys($input), ['order_ref', 'contract_ref', 'version', 'units', 'carrier', 'tracking_no'])
                    && is_string($input['carrier'] ?? null) && trim($input['carrier']) && mb_strlen($input['carrier']) <= 120
                    && is_string($input['tracking_no'] ?? null) && trim($input['tracking_no']) && mb_strlen($input['tracking_no']) <= 180
                    && is_array($input['units'] ?? null));
                $schedule = json_decode($row->schedule, true);
                Guard::check($row->status === 'assigned' && $row->partner_id === $partner && $row->capability_id === $cap
                    && ($input['order_ref'] ?? '') === CustomerRecords::ref($market, 'orders', $ctx->order_id)
                    && ($input['contract_ref'] ?? $contract->ref) === $contract->ref && $now < PartnerRules::date($schedule['end_at']),
                    409, 'SHIPMENT_CONFLICT');
                DeliveryUnits::ship($market, $ctx, $row, $holds, $input['units']);
                $extra = ['carrier' => $input['carrier'], 'tracking' => Crypt::encryptString($input['tracking_no'])];
                $evidence = $contract->ref;
                $status = 'shipped';
            } elseif ($action === 'handover') {
                Shape::fields($input, ['version', 'unit_refs', 'handover_ref', 'evidence_ref']);
                Guard::check($row->status === 'shipped' && Shape::uuid($input['handover_ref']) && is_array($input['unit_refs']),
                    409, 'STATE_CONFLICT');
                $status = $ctx->flow === 'rent' ? 'in_use' : 'received';
                DeliveryUnits::handover($row, $input['unit_refs'], $status);
                $extra = ['handover_ref' => $input['handover_ref']];
            } elseif (in_array($action, ['return', 'inspect'], true)) {
                Guard::check($ctx->flow === 'rent' && in_array($row->status, ['in_use', 'inspection', 'maintenance'], true),
                    409, 'STATE_CONFLICT');
                $status = DeliveryUnits::receive($market, $ctx, $contract, $row, $input, $action);
            } else {
                Shape::fields($input, ['version', 'receipt_ref']);
                $money = MoneyBook::summary($order->id);
                Guard::check($action === 'complete' && self::clear($ctx) && $row->status === ($ctx->flow === 'rent' ? 'returned' : 'received')
                    && $money['deposit'] + $money['deposit_return'] + $money['deduction'] === 0, 409, 'FULFILLMENT_BLOCKED');
                $status = 'completed';
                $extra = ['receipt_ref' => $input['receipt_ref']];
                DB::table('orders')->where('id', $order->id)->update(['status' => $status, 'updated_at' => $now]);
            }
            $q->update($extra + ['status' => $status, 'version' => $row->version + 1, 'updated_at' => $now]);
        }
        Shape::valid(Shape::uuid($evidence));
        DB::table('market_delivery_actions')->insert(['fulfillment_id' => $id, 'revision' => $input['version'] + 1,
            'action' => $action, 'evidence_ref' => $evidence, 'actor_id' => $actor->adminId,
            'details' => Crypt::encryptString(Shape::encode($input)), 'created_at' => $now]);

        return ['ref' => $ref, 'version' => $input['version'] + 1, 'status' => $status];
    }
}
