<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Http\Controllers\API\AfterSaleController;
use Webkul\Shop\Models\RefundRequest;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Merchant\OrderFunds;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\SceneLinkedOrderService;

final class DomesticAfterSales extends AfterSaleController
{
    private const PHYSICAL = ['return_refund', 'refund', 'exchange', 'repair', 'complaint'];

    private static function enabled(object $market): bool
    {
        return $market->runtime_region === 'CN' && in_array($market->code, explode(',', (string) getenv('PC_AFTER_SALES_MARKETS', true)), true)
            && RegionalModules::installed('pc.claims');
    }

    /** 订单、商家和技能三条原处理路径保留各自的退款事实。 */
    private static function ticketState(object $market, object $case): array
    {
        $ticket = DB::table('merchant_after_sales_tickets')->where('after_sale_id', $case->id)->first();
        $refund = DB::table('refund_request')->where('after_sale_id', $case->id)->orderByDesc('id')->first();
        $confirmed = $ticket && $ticket->refund_cents > 0 && OrderFunds::confirmed('refund', $ticket->id, $ticket->refund_cents);
        $value = $confirmed ? ['currency' => 'CNY', 'exponent' => 2, 'amount_minor' => (string) $ticket->refund_cents]
            : ($refund?->status === RefundRequest::STATUS_SUCCESS ? CustomerOrders::amount($refund->amount, 'CNY', 2) : null);
        $state = $value ? 'refunded' : ($refund?->status === RefundRequest::STATUS_FAILED ? 'failed'
            : ($ticket?->refund_cents || $refund ? 'pending' : 'none'));
        $status = $ticket?->status === 'resolved' && ! $ticket->refund_cents ? 'resolved' : $case->status;

        return ['ticket_ref' => CustomerRecords::ref($market, 'after_sales', $case->id), 'status' => $status,
            'domain' => $case->target_domain, 'type' => $case->type, 'quantity' => $case->affected_qty ?? 1,
            'refund_state' => $state, 'refunded' => $value, 'created_at' => $case->created_at, 'allowed_actions' => []];
    }

    public static function readCase(Request $request, string $ref, array $input): array
    {
        Shape::valid(! $input);
        $market = CustomerRecords::market($request);
        $customer = PcIdentity::current($request);
        Guard::check($market->runtime_region === 'CN', 404, 'NOT_FOUND');
        $case = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'after_sales'), $market, 'after_sales', $ref);
        $order = CustomerRecords::owned($market, $customer->id, 'orders')->where('id', $case->order_id)->first();
        Guard::check($order !== null, 404, 'NOT_FOUND');
        $out = self::ticketState($market, $case) + ['order_ref' => CustomerRecords::ref($market, 'orders', $order->id),
            'line_ref' => $case->order_item_id ? CustomerRecords::ref($market, 'order_items', $case->order_item_id) : null];
        if (RegionalModules::installed('pc.claims')) {
            $link = DB::table('pc_after_sale_claims')->where(['market_id' => $market->id, 'after_sale_id' => $case->id])->first();
            if ($link) {
                $out['requested_limit'] = ['currency' => 'CNY', 'exponent' => 2, 'amount_minor' => (string) $link->max_minor];
                $out['evidence_count'] = count(json_decode($link->evidence_refs, true, 8, JSON_THROW_ON_ERROR));
            }
        }

        return $out;
    }

    private static function eligibility(object $line, object $order, $cases): array
    {
        if (! in_array($order->status, ['processing', 'completed'], true)
            || ! in_array($order->order_type, ['rent', 'buy', 'accessory', 'skill'], true) || $order->order_currency_code !== 'CNY') {
            return [0, [], 0, 0];
        }
        $used = 0;
        foreach ($cases as $case) {
            if ($case->order_item_id && $case->order_item_id !== $line->id) {
                continue;
            }
            if (in_array($case->status, ['cancelled', 'rejected'], true)) {
                continue;
            }
            if (in_array($case->status, ['applied', 'reviewing'], true)) {
                return [0, [], 0, 0];
            }
            if (in_array($case->type, ['refund', 'return_refund'], true)) {
                $used += $case->affected_qty ?? 1;
            }
        }
        $units = (int) $line->qty_ordered;
        $used = max((int) $line->qty_refunded, $used) + (int) $line->qty_canceled;
        $gross = CustomerOrders::amount($line->total, 'CNY', 2);
        $discount = CustomerOrders::amount($line->discount_amount ?? '0', 'CNY', 2);
        if (! $gross || ! $discount || $units <= $used || $units < 1) {
            return [0, [], 0, 0];
        }
        $net = max(0, (int) $gross['amount_minor'] - (int) $discount['amount_minor']);

        return [$units - $used, $order->order_type === 'skill' ? ['refund'] : self::PHYSICAL, $net, $used];
    }

    public static function details(object $market, object $order, array $out): array
    {
        if ($market->runtime_region !== 'CN' || ! $order->customer_id || $order->is_guest) {
            return $out;
        }
        $cases = DB::table('after_sale')->where(['order_id' => $order->id, 'customer_id' => $order->customer_id])->orderByDesc('id')->get();
        $out['after_sales'] = $cases->map(static fn ($case) => self::ticketState($market, $case))->all();
        if (! self::enabled($market) || $out['bucket'] === 'scene') {
            return $out;
        }
        $lines = DB::table('order_items')->where('order_id', $order->id)->whereNull('parent_id')->orderBy('id')->get();
        foreach ($lines as $i => $line) {
            [$qty, $types] = self::eligibility($line, $order, $cases);
            $out['lines'][$i] += ['claimable' => $qty, 'claim_types' => $types];
        }

        return $out;
    }

    public function claim(Request $request, string $ref, array $input): array
    {
        $market = CustomerRecords::market($request);
        $customer = PcIdentity::current($request, true, true);
        Guard::check($market->runtime_region === 'CN' && RegionalModules::installed('pc.claims'), 403, 'FEATURE_DISABLED');
        $order = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'orders'), $market, 'orders', $ref, true);
        Shape::valid(! array_diff(array_keys($input), ['version', 'line_ref', 'type', 'quantity', 'reason', 'evidence_refs'])
            && Shape::uuid($input['line_ref'] ?? null) && is_string($input['reason'] ?? null)
            && mb_strlen(trim($input['reason'])) >= 4 && mb_strlen($input['reason']) <= 1900
            && is_int($input['quantity'] ?? null) && $input['quantity'] >= 1 && is_string($input['type'] ?? null));

        return PcIdentity::once($request, $customer, 'orders.after_sale', [$ref, $input],
            function () use ($order, $customer, $input, $request, $market, $ref) {
                Guard::check(self::enabled($market), 403, 'FEATURE_DISABLED');
                Guard::check(CustomerRecords::version($order) === ($input['version'] ?? null)
                    && ! app(SceneLinkedOrderService::class)->context($order->id), 409, 'STATE_CONFLICT');
                $line = CustomerRecords::locate(DB::table('order_items')->where('order_id', $order->id)->whereNull('parent_id'),
                    $market, 'order_items', $input['line_ref'], true);
                $cases = DB::table('after_sale')->where('order_id', $order->id)->lockForUpdate()->get();
                [$limit, $types, $net, $used] = self::eligibility($line, $order, $cases);
                $qty = $input['quantity'];
                Guard::check($qty <= $limit && in_array($input['type'], $types, true), 409, 'QUANTITY_EXCEEDED');
                $evidence = $input['evidence_refs'] ?? [];
                Shape::valid(is_array($evidence) && array_is_list($evidence) && count($evidence) <= 10);
                foreach ($evidence as $proof) {
                    PrivateProof::checked($request, $proof, 'after_sale', $ref);
                }
                Shape::valid(count(array_unique($evidence)) === count($evidence));
                $total = (int) $line->qty_ordered;
                $amount = intdiv($net, $total) * $qty + max(0, min($qty, ($net % $total) - $used));
                if ($order->order_type === 'skill') {
                    $entitlement = DB::table('skill_entitlements')->where(['order_id' => $order->id,
                        'order_item_id' => $line->id, 'customer_id' => $customer->id])->lockForUpdate()->first();
                    Guard::check($entitlement && $qty === 1, 409, 'STATE_CONFLICT');
                    $answer = $this->service->apply($customer->id, $entitlement->id, 'refund', $input['reason']);
                    Guard::check($answer['ok'], 409, 'STATE_CONFLICT');
                    $ticket = $answer['data'];
                } else {
                    $response = $this->storeOrderAfterSale(Request::create('/', 'POST', ['order_id' => $order->id,
                        'order_item_id' => $line->id, 'qty' => $qty, 'type' => $input['type'],
                        'reason_category' => $input['type'], 'detail' => $input['reason']]), $customer->id);
                    Guard::check($response->isSuccessful(), 409, 'STATE_CONFLICT');
                    $ticket = $response->getData(true)['data'];
                }
                DB::table('pc_after_sale_claims')->insert(['market_id' => $market->id, 'order_id' => $order->id,
                    'after_sale_id' => $ticket['id'], 'order_item_id' => $line->id, 'quantity' => $qty, 'max_minor' => $amount,
                    'evidence_refs' => Shape::encode($evidence), 'created_at' => now('UTC')]);
                CustomerRecords::attach($market, $customer->id, 'after_sales', $ticket['id']);

                return ['ticket_ref' => CustomerRecords::ref($market, 'after_sales', $ticket['id']),
                    'status' => $ticket['status'], 'allowed_actions' => ['check_status']];
            });
    }
}
