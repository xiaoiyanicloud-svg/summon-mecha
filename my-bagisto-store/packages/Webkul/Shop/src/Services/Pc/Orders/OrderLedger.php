<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalEvents;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class OrderLedger
{
    public static function context(object $market, object $order, object $area, string $flow, string $source, string $submission,
        string $preview, string $terms, array $totals, ?int $quote = null, bool $invoice = false): object
    {
        Guard::check(DB::transactionLevel() > 0 && ! $order->is_guest && $order->channel_id === $market->channel_id
            && $order->customer_id && $order->order_currency_code === $market->currency && $area->market_id === $market->id
            && $totals['currency'] === $market->currency && $totals['exponent'] === $market->exponent,
            409, 'STATE_CONFLICT');
        $data = ['ref' => (string) Str::uuid(), 'market_id' => $market->id, 'area_id' => $area->id,
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'channel_id' => $market->channel_id,
            'source' => $source, 'flow' => $flow, 'submission_hash' => $submission, 'preview_digest' => $preview,
            'terms_hash' => $terms, 'policy_rev' => $market->policy_rev, 'currency' => $market->currency,
            'exponent' => $market->exponent, 'totals' => Shape::encode($totals), 'service_timezone' => $area->timezone,
            'source_quote_id' => $quote, 'invoice_requested' => $invoice, 'created_at' => now('UTC')];
        $id = DB::table('pc_order_contexts')->insertGetId($data);
        $context = (object) (['id' => $id] + $data);
        CustomerRecords::attach($market, $order->customer_id, 'orders', $order->id, $area->id);
        app(RegionalEvents::class)->recordOrder($market->code, $context);

        return $context;
    }

    public static function line(object $context, object $line, ?int $offer, string $key, array $sku,
        string $unit, string $version, array $amounts, ?array $schedule, array $terms): void
    {
        Guard::check($line->order_id === $context->order_id && $line->qty_ordered > 0 && $line->parent_id === null,
            409, 'STATE_CONFLICT');
        $values = ['context_id' => $context->id, 'order_item_id' => $line->id, 'offer_id' => $offer,
            'source_line_key' => $key, 'sku_snapshot' => Shape::encode($sku), 'quantity' => (int) $line->qty_ordered,
            'unit' => $unit, 'rate_rev' => $version, 'amounts' => Shape::encode($amounts),
            'schedule' => $schedule ? Shape::encode($schedule) : null, 'terms' => Shape::encode($terms)];
        DB::table('pc_order_line_snapshots')->insert($values + ['digest' => Shape::digest($values), 'created_at' => now('UTC')]);
    }

    public static function find(object $market, object $order, bool $lock = false): ?object
    {
        if (! RegionalModules::installed('pc.orders')) {
            return null;
        }
        $row = DB::table('pc_order_contexts')->where('order_id', $order->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        Guard::check(! $row || ($row->market_id === $market->id && $row->customer_id === $order->customer_id
            && $row->channel_id === $order->channel_id && $row->currency === $order->order_currency_code
            && $row->exponent === $market->exponent), 404, 'NOT_FOUND');

        return $row;
    }

    public static function decorate(object $market, object $order, array $view): array
    {
        $row = self::find($market, $order);
        if (! $row) {
            return $view;
        }
        $view['source'] = $row->source;
        $view['flow'] = $row->flow;
        if ($row->source === 'pc.scene' && RegionalModules::installed('pc.projects')) {
            $terms = DB::table('project_market_terms as t')->join('scene_projects as p', 'p.id', '=', 't.project_id')
                ->where(['t.market_id' => $market->id, 't.quote_id' => $row->source_quote_id, 'p.quote_id' => $row->source_quote_id])
                ->first(['t.ref', 'p.payment_state']);
            Guard::check($terms !== null, 409, 'STATE_CONFLICT');
            $view['project_ref'] = $terms->ref;
            $view['payment_state'] = $terms->payment_state;
        }
        $view['totals'] += json_decode($row->totals, true, 12, JSON_THROW_ON_ERROR);
        if ($market->runtime_region === 'INTL' && $row->source === 'pc.intl') {
            $view = \Webkul\Shop\Services\Pc\International\MarketContract::decorate($market, $order, $row, $view);
        }
        if (isset($view['lines'])) {
            if ($row->flow === 'rent' && $row->source !== 'pc.scene') {
                $view['rental_units'] = RentalAllocations::publicUnits($row);
            }
            if ($row->invoice_requested) {
                $view['invoice_preference'] = 'registered';
            }
            if ($row->source === 'pc.cn' && RegionalModules::installed('pc.cancellations')) {
                $case = DB::table('pc_order_cancellations')->where('context_id', $row->id)->first();
                $view['cancel_request'] = $case?->status;
                if (! $case && in_array($order->status, ['pending', 'pending_payment'], true)
                    && in_array($market->code, explode(',', (string) getenv('PC_CANCEL_MARKETS', true)), true)) {
                    $view['allowed_actions'][] = 'cancel';
                }
            }
            if ($market->runtime_region === 'CN') {
                $view = DomesticPayment::decorate($market, $order, $row, $view);
            }
            $snapshots = DB::table('pc_order_line_snapshots')->where('context_id', $row->id)->get();
            $lookup = [];
            foreach ($snapshots as $saved) {
                $lookup[CustomerRecords::ref($market, 'order_items', $saved->order_item_id)] = $saved;
            }
            foreach ($view['lines'] as &$line) {
                if ($saved = $lookup[$line['line_ref']] ?? null) {
                    $line['unit'] = $saved->unit;
                    $line['amounts'] = json_decode($saved->amounts, true, 12, JSON_THROW_ON_ERROR);
                    $line['schedule'] = $saved->schedule ? json_decode($saved->schedule, true, 12, JSON_THROW_ON_ERROR) : null;
                }
            }
            unset($line);
        }

        return $view;
    }
}
