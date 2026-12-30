<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Models\OrderCorporatePayment;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Merchant\OrderFunds;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** 仅登记获批桌面对公路径。到账必须回到既有独立财务核销，凭证和返回页均不直接改订单。 */
final class DomesticPayment
{
    public static function decorate(object $market, object $order, object $context, array $out): array
    {
        if ($context->source !== 'pc.cn' || ! RegionalModules::installed('pc.transfers')) {
            return $out;
        }
        $intent = DB::table('pc_bank_intents')->where('context_id', $context->id)->first();
        if ($intent) {
            $out['payment_attempt'] = $intent->ref;
        } elseif (in_array($order->status, ['pending', 'pending_payment'], true)
            && empty($out['cancel_request']) && $out['payment_state'] === 'unconfirmed') {
            $out['payment_methods'] = array_keys(DomesticMethods::frozen($market, $context));
            if ($out['payment_methods']) {
                $out['allowed_actions'][] = 'payment';
            }
        }

        return $out;
    }

    public static function run(Request $request, string $ref, array $input, string $action, ?string $attempt = null): array
    {
        $market = CustomerRecords::market($request);
        $customer = PcIdentity::current($request, true, true);
        Guard::check($market->runtime_region === 'CN' && RegionalModules::installed('pc.transfers'), 403, 'FEATURE_DISABLED');
        $order = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'orders'), $market, 'orders', $ref, true);
        $context = OrderLedger::find($market, $order, true);
        Guard::check($context?->source === 'pc.cn' && $context->currency === 'CNY', 404, 'NOT_FOUND');
        $amount = CustomerOrders::amount($order->grand_total, 'CNY', 2);
        $totals = json_decode($context->totals, true, 12, JSON_THROW_ON_ERROR);
        Guard::check($amount && (int) $amount['amount_minor'] > 0 && $amount['amount_minor'] === $totals['order_due_minor'],
            409, 'AMOUNT_MISMATCH');
        if ($action === 'query') {
            Shape::valid(! $input && Shape::uuid($attempt));
        } else {
            $receipt = PcIdentity::once($request, $customer, 'orders.payment.'.$action, [$ref, $input],
                static function () use ($market, $customer, $order, $context, $input, $amount, $request, $action, $ref) {
                    Guard::check(($input['version'] ?? null) === CustomerRecords::version($order)
                        && in_array($order->status, ['pending', 'pending_payment'], true)
                        && ! DB::table('pc_order_cancellations')->where('context_id', $context->id)->lockForUpdate()->first(),
                        409, 'STATE_CONFLICT');
                    if ($action === 'start') {
                        Shape::fields($input, ['version', 'method', 'return_key']);
                        Shape::valid($input['return_key'] === 'order' && $input['method'] === 'corporate');
                    }
                    $row = DB::table('pc_bank_intents')->where('context_id', $context->id)->lockForUpdate()->first();
                    if (! $row) {
                        $method = DomesticMethods::frozen($market, $context)['corporate'] ?? null;
                        Guard::check($method && ! SharedInventory::unsettled($order->id, false), 409, 'PAYMENT_UNAVAILABLE');
                        $id = DB::table('pc_bank_intents')->insertGetId(['ref' => (string) Str::uuid(), 'context_id' => $context->id,
                            'method' => 'corporate', 'account_digest' => $method['account_digest'], 'approval_ref' => $method['approval_ref'],
                            'amount_minor' => (int) $amount['amount_minor'], 'expires_at' => now('UTC')->addMinutes(15),
                            'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
                        $row = DB::table('pc_bank_intents')->where('id', $id)->lockForUpdate()->firstOrFail();
                    }
                    if ($action === 'notice') {
                        return self::notice($request, $market, $customer, $order, $ref, $row, $input, $amount);
                    }

                    return ['attempt_ref' => $row->ref];
                });
            if ($action === 'notice') {
                return $receipt;
            }
            $attempt = $receipt['attempt_ref'];
        }
        $row = DB::table('pc_bank_intents')->where(['ref' => $attempt, 'context_id' => $context->id])->sharedLock()->first();
        Guard::check($row && (string) $row->amount_minor === $amount['amount_minor'], 404, 'NOT_FOUND');
        $state = 'reconciling';
        $next = null;
        if (OrderFunds::paid($order)) {
            $state = 'confirmed';
        } elseif ($order->status === 'canceled') {
            $state = 'canceled';
        } elseif ($row->notice_id) {
            $status = DB::table('order_corporate_payments')->where(['id' => $row->notice_id, 'order_id' => $order->id])->value('status');
            $state = $status === OrderCorporatePayment::STATUS_REJECTED ? 'rejected' : 'reviewing';
        } elseif (in_array($order->status, ['pending', 'pending_payment'], true) && ! SharedInventory::unsettled($order->id, false)) {
            $method = DomesticMethods::frozen($market, $context)['corporate'] ?? [];
            if (($method['account_digest'] ?? null) === $row->account_digest && $method['approval_ref'] === $row->approval_ref
                && $row->expires_at > now('UTC')->format('Y-m-d H:i:s.u')) {
                $state = 'awaiting_transfer';
                $next = ['type' => 'transfer', 'return_key' => 'order', 'order_ref' => $ref, 'account' =>
                    array_intersect_key(config('payment_gateways.corporate'), array_flip(['account_name', 'account_no', 'bank_name']))];
            }
        }

        return ['attempt_ref' => $row->ref, 'amount' => $amount, 'status' => $state, 'state' => $state,
            'updated_at' => $row->updated_at, 'expires_at' => str_replace(' ', 'T', $row->expires_at).'Z',
            'next_action' => $next, 'can_report' => ! $row->notice_id && in_array($state, ['awaiting_transfer', 'reconciling'], true),
            'replayed' => $receipt['replayed'] ?? false];
    }

    private static function notice(Request $request, object $market, object $customer, object $order,
        string $ref, object $row, array $input, array $amount): array
    {
        Shape::valid(! array_diff(array_keys($input), ['version', 'payer_name', 'bank_reference', 'transferred_at', 'amount', 'proof_ref'])
            && is_string($input['payer_name'] ?? null) && trim($input['payer_name']) !== '' && mb_strlen($input['payer_name']) <= 120
            && is_string($input['bank_reference'] ?? null) && preg_match('/^[a-zA-Z0-9_.:\/-]{4,120}$/D', $input['bank_reference'])
            && is_string($input['transferred_at'] ?? null) && is_array($input['amount'] ?? null));
        Guard::check(Shape::digest($input['amount']) === Shape::digest($amount)
            && (string) $row->amount_minor === $amount['amount_minor'], 422, 'AMOUNT_MISMATCH');
        $when = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $input['transferred_at'], new \DateTimeZone('UTC'));
        Shape::valid($when && $when->format('Y-m-d\TH:i:s\Z') === $input['transferred_at']
            && $when->getTimestamp() <= time() && $when->getTimestamp() >= strtotime($order->created_at));
        if (isset($input['proof_ref'])) {
            PrivateProof::checked($request, $input['proof_ref'], 'corporate', $ref);
        }
        $bank = strtoupper(trim($input['bank_reference']));
        $bankHash = PcIdentity::fingerprint('transfer|'.$bank);
        Guard::check(! $row->notice_id && ! DB::table('order_corporate_payments')->where('bank_reference', $bank)
            ->lockForUpdate()->first() && ! DB::table('pc_bank_intents')->where('bank_digest', $bankHash)
            ->lockForUpdate()->first(), 409, 'REFERENCE_IN_USE');
        $notice = OrderCorporatePayment::create(['order_id' => $order->id, 'customer_id' => $customer->id,
            'payer_name' => trim($input['payer_name']), 'bank_reference' => $bank,
            'amount_cents' => (int) $amount['amount_minor'], 'transferred_at' => $when->setTimezone(new \DateTimeZone(config('app.timezone'))),
            'status' => OrderCorporatePayment::STATUS_SUBMITTED]);
        $public = (string) Str::uuid();
        DB::table('pc_bank_intents')->where('id', $row->id)->update(['bank_digest' => $bankHash, 'notice_id' => $notice->id,
            'notice_ref' => $public, 'proof_ref' => $input['proof_ref'] ?? null, 'updated_at' => now('UTC')]);

        return ['notice_ref' => $public, 'status' => 'submitted'];
    }
}
