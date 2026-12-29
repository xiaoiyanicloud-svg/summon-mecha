<?php

namespace Webkul\Shop\Services\Merchant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Webkul\Shop\Models\AfterSale;
use Webkul\Shop\Models\MerchantOrder;
use Webkul\Shop\Models\OperationLog;
use Webkul\Shop\Services\Ops\OperationLogger;
use Webkul\Shop\Services\Scenes\SceneLinkedOrderService;

/** 每张凭证对应一次足额核销，原始凭证和复核结果都保留。 */
class OrderFunds
{
    public const LABELS = [
        'order' => '商城订单收款',
        'merchant' => '独立商家单收款',
        'deposit' => '商家单押金到账',
        'deduction' => '商家单押金扣减核准',
        'deposit_return' => '商家单押金退回',
        'refund' => '商家售后工单退款',
        'payout' => '结算单实际付款',
    ];

    public function __construct(private OperationLogger $log) {}

    public static function confirmed(string $kind, int $id, int $cents): bool
    {
        return DB::table('merchant_cash_records')->where('active_key', "$kind:$id")
            ->where('state', 'approved')->where('amount_cents', $cents)
            ->whereColumn('recorded_by', '!=', 'reviewed_by')->exists();
    }

    public static function paid(object $order): bool
    {
        $amount = (int) round($order->grand_total * 100);
        if (! in_array($order->status, ['processing', 'completed'], true) || $amount <= 0) {
            return false;
        }
        if (self::confirmed('order', $order->id, $amount)) {
            return true;
        }

        return Schema::hasTable('payment_transaction') && DB::table('payment_transaction')
            ->where('order_id', $order->id)->where('status', 'paid')->whereNotNull('paid_at')
            ->whereNotNull('transaction_id')->where('transaction_id', '<>', '')
            ->where('amount', $amount / 100)->where('gateway', '<>', 'mock')->exists();
    }

    public static function assertPaid(MerchantOrder $line, bool $checkDeposit = true): void
    {
        if ($line->bagisto_order_id) {
            $order = DB::table('orders')->where('id', $line->bagisto_order_id)->lockForUpdate()->first();
            $paid = $order && self::paid($order);
        } else {
            $paid = self::confirmed('merchant', $line->id, $line->subtotal_cents - $line->discount_cents);
        }
        if (! $paid) {
            throw new \RuntimeException('UNPAID_ORDER:请先核实订单收款凭证。', 409);
        }
        if ($checkDeposit && $line->deposit_cents > 0 && ! self::confirmed('deposit', $line->id, $line->deposit_cents)) {
            throw new \RuntimeException('UNPAID_DEPOSIT:押金尚未核销。', 409);
        }
    }

    public function record(string $kind, int $id, array $data, int $actor): int
    {
        return DB::transaction(function () use ($kind, $id, $data, $actor) {
            $key = "$kind:$id";
            $reference = trim($data['payment_ref']);
            $amount = (int) $data['amount_cents'];
            if (! isset(self::LABELS[$kind]) || $actor < 1 || $amount <= 0 || $reference === ''
                || mb_strlen($reference) > 120 || empty($data['occurred_at']) || now()->lt($data['occurred_at'])) {
                $this->invalid('请检查凭证、金额和实际发生时间。');
            }
            $subject = $kind === 'order' ? DB::table('orders')->where('id', $id)->lockForUpdate()->first() : null;
            $late = $subject && in_array($subject->status, ['canceled', 'fraud'], true)
                && $subject->order_currency_code === 'CNY' && ! app(SceneLinkedOrderService::class)->context($id);
            $existing = DB::table('merchant_cash_records')->where('active_key', $key)->lockForUpdate()->first();
            if ($existing && $existing->reference === $reference && (int) $existing->amount_cents === $amount) {
                return $existing->id;
            }
            if ($existing || (! $late && $this->due($kind, $id) !== $amount)) {
                $this->invalid('单据已登记、状态不符或凭证金额与应核销金额不一致。');
            }
            $created = DB::table('merchant_cash_records')->insertOrIgnore([
                'state' => $late ? 'exception' : 'pending',
                'kind' => $kind, 'subject_id' => $id, 'active_key' => $key, 'reference' => $reference,
                'amount_cents' => $amount, 'recorded_by' => $actor, 'occurred_at' => $data['occurred_at'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $created) {
                $this->invalid('流水号已登记，请核对原单。');
            }
            $recordId = DB::table('merchant_cash_records')->where('active_key', $key)->value('id');
            $this->log->logOrFail(OperationLog::ACTOR_ADMIN, $actor, 'cash.record', 'merchant_cash', $recordId);

            return $recordId;
        }, 3);
    }

    public function review(int $recordId, bool $approve, int $actor): void
    {
        DB::transaction(function () use ($recordId, $approve, $actor) {
            $row = DB::table('merchant_cash_records')->where('id', $recordId)->lockForUpdate()->first();
            if (! $row || $actor < 1 || (int) $row->recorded_by === $actor) {
                $this->invalid('须由另一名财务人员复核有效凭证。');
            }
            if ($row->state === 'exception') {
                $this->invalid('取消后到账须人工核对，禁止推进订单。');
            }
            $state = $approve ? 'approved' : 'rejected';
            if ($row->state === $state) {
                return;
            }
            $id = (int) $row->subject_id;
            if ($row->state !== 'pending' || ($approve && $this->due($row->kind, $id) !== (int) $row->amount_cents)) {
                $this->invalid('单据已变更，请重新核对。');
            }
            DB::table('merchant_cash_records')->where('id', $recordId)->update([
                'state' => $state, 'reviewed_by' => $actor, 'reviewed_at' => now(),
                'active_key' => $approve ? $row->active_key : null, 'updated_at' => now(),
            ]);
            if ($approve && $row->kind === 'order') {
                DB::table('orders')->where('id', $id)->update(['status' => 'processing', 'updated_at' => now()]);
                if (DB::table('skill_entitlements')->where('order_id', $id)->exists()) {
                    $order = \Webkul\Sales\Models\OrderProxy::modelClass()::findOrFail($id);
                    app(\Webkul\Shop\Listeners\SkillDelivery::class)->afterOrderCreated($order);
                }
            }
            if ($approve && $row->kind === 'refund') {
                $ticket = DB::table('merchant_after_sales_tickets')->find($id);
                if ($ticket->after_sale_id) {
                    $updated = AfterSale::whereKey($ticket->after_sale_id)->where('status', AfterSale::STATUS_APPROVED)
                        ->update(['status' => AfterSale::STATUS_REFUNDED]);
                    if (! $updated) {
                        $this->invalid('客户售后状态已变更。');
                    }
                }
                $item = DB::table('merchant_settlement_items')->where('merchant_order_id', $ticket->merchant_order_id)
                    ->lockForUpdate()->first();
                if ($item) {
                    DB::table('merchant_settlement_adjustments')->insert([
                        'settlement_id' => $item->settlement_id, 'ticket_id' => $id,
                        'amount_cents' => -$row->amount_cents, 'created_at' => now(),
                    ]);
                }
            }
            if ($approve && $row->kind === 'payout') {
                DB::table('merchant_settlements')->where('id', $id)->update(['status' => 'paid', 'paid_at' => $row->occurred_at]);
            }
            $this->log->logOrFail(OperationLog::ACTOR_ADMIN, $actor, 'cash.'.$state, 'merchant_cash', $recordId);
        }, 3);
    }

    private function due(string $kind, int $id): int
    {
        if ($kind === 'order') {
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            if (! $order || ! in_array($order->status, ['pending', 'pending_payment'], true)
                || $order->order_type === 'custom'
                || ($order->order_type === 'skill' && ! DB::table('skill_entitlements')->where('order_id', $id)->exists())
                || $order->order_currency_code !== 'CNY' || app(SceneLinkedOrderService::class)->context($id)) {
                $this->invalid('仅支持待付款的人民币实物订单或已有待处理授权的技能订单。');
            }

            return (int) round($order->grand_total * 100);
        }
        if ($kind === 'payout') {
            $bill = DB::table('merchant_settlements')->where('id', $id)->lockForUpdate()->first();
            if (! $bill || $bill->status !== 'confirmed') {
                $this->invalid('请先核对结算单。');
            }
            self::assertBill($bill);

            return (int) $bill->net_amount_cents + (int) DB::table('merchant_settlement_adjustments')->where('settlement_id', $id)->sum('amount_cents');
        }
        if ($kind === 'refund') {
            $ticket = DB::table('merchant_after_sales_tickets')->where('id', $id)->lockForUpdate()->first();
            if (! $ticket || $ticket->status !== 'resolved' || ! $ticket->merchant_order_id) {
                $this->invalid('请选择已核定应退金额的工单。');
            }
            $id = $ticket->merchant_order_id;
        }
        $line = MerchantOrder::whereKey($id)->lockForUpdate()->first();
        if (! $line || $line->status === 'cancelled') {
            $this->invalid('商家单不存在或已取消。');
        }
        if ($kind === 'refund') {
            if ($ticket->seller_id != $line->seller_id || $ticket->shop_id != $line->shop_id) {
                $this->invalid('工单与履约商户不匹配。');
            }
            self::assertPaid($line, false);
            self::assertRefundLimit($line, $ticket->id, $ticket->refund_cents);

            return $ticket->refund_cents;
        }
        if ($kind === 'merchant' && ! $line->bagisto_order_id) {
            return $line->subtotal_cents - $line->discount_cents;
        }
        if ($kind === 'deposit' && $line->fulfillment_type === 'rental') {
            self::assertPaid($line, false);
            return $line->deposit_cents;
        }
        if (in_array($kind, ['deposit_return', 'deduction'], true) && $line->fulfillment_type === 'rental'
            && $line->inspected_at && self::confirmed('deposit', $id, $line->deposit_cents)) {
            $deduction = $line->damage_deduct_cents + $line->overdue_fee_cents;
            if ($kind === 'deduction') {
                return $deduction;
            }
            if ($deduction > 0 && ! self::confirmed('deduction', $id, $deduction)) {
                $this->invalid('请先核准押金扣费。');
            }
            return $line->refund_deposit_cents;
        }
        $this->invalid('收支类型与单据不符。');
    }

    public static function assertRefundLimit(MerchantOrder $line, int $ticketId, int $amount): void
    {
        $others = DB::table('merchant_after_sales_tickets')->where('merchant_order_id', $line->id)
            ->where('id', '<>', $ticketId)->where('status', 'resolved')->lockForUpdate()->get();
        if ($amount + $others->sum('refund_cents') > $line->subtotal_cents - $line->discount_cents) {
            throw new \RuntimeException('REFUND_LIMIT:累计应退款超过本行实收。', 409);
        }
    }

    public static function assertFulfilled(MerchantOrder $line): void
    {
        if ($line->status !== 'completed' || ! $line->shipped_at || ! $line->handed_over_at || ! $line->handover_ref) {
            throw new \RuntimeException('INVALID_STATE:缺少交接或完结依据。', 409);
        }
        self::assertPaid($line);
        if ($line->fulfillment_type === 'rental') {
            self::assertDepositClosed($line);
        }
    }

    public static function assertDepositClosed(MerchantOrder $line): void
    {
        $fee = $line->damage_deduct_cents + $line->overdue_fee_cents;
        if (! $line->returned_at || ! $line->inspected_at
            || $line->refund_deposit_cents + $line->damage_deduct_cents + $line->overdue_fee_cents !== (int) $line->deposit_cents
            || ($fee > 0 && ! self::confirmed('deduction', $line->id, $fee))
            || ($line->refund_deposit_cents > 0 && ! self::confirmed('deposit_return', $line->id, $line->refund_deposit_cents))) {
            throw new \RuntimeException('INVALID_STATE:归还、验机或押金记录不完整。', 409);
        }
    }

    public static function assertBill(object $bill): void
    {
        $items = DB::table('merchant_settlement_items')->where('settlement_id', $bill->id)->lockForUpdate()->get();
        if ($items->isEmpty() || $items->count() !== (int) $bill->orders_count
            || (int) $items->sum('gross_cents') !== (int) $bill->gross_amount_cents
            || (int) $items->sum('damage_income_cents') !== (int) $bill->damage_income_cents
            || (int) $items->sum('platform_fee_cents') !== (int) $bill->platform_fee_cents
            || (int) $items->sum('refund_cents') !== (int) $bill->refund_deduct_cents
            || (int) $items->sum('net_cents') !== (int) $bill->net_amount_cents) {
            throw new \RuntimeException('BILL_MISMATCH:结算总额与明细不一致。', 409);
        }
        foreach ($items as $item) {
            $line = MerchantOrder::whereKey($item->merchant_order_id)->lockForUpdate()->firstOrFail();
            self::assertFulfilled($line);
            $refund = self::settledRefunds($line);
            $adjusted = (int) DB::table('merchant_settlement_adjustments as a')
                ->join('merchant_after_sales_tickets as t', 't.id', '=', 'a.ticket_id')
                ->where('a.settlement_id', $bill->id)->where('t.merchant_order_id', $line->id)->sum('a.amount_cents');
            if ($line->shop_id != $bill->shop_id || $refund !== (int) $item->refund_cents - $adjusted
                || $item->gross_cents != $line->subtotal_cents - $line->discount_cents
                || $item->damage_income_cents != $line->damage_deduct_cents + $line->overdue_fee_cents
                || $item->net_cents != $item->gross_cents + $item->damage_income_cents - $item->platform_fee_cents - $item->refund_cents) {
                throw new \RuntimeException('BILL_MISMATCH:结算行与原始收支不一致。', 409);
            }
        }
    }

    public static function settledRefunds(MerchantOrder $line): int
    {
        $tickets = DB::table('merchant_after_sales_tickets')->where('merchant_order_id', $line->id)->lockForUpdate()->get();
        $refunds = 0;
        foreach ($tickets as $ticket) {
            if (in_array($ticket->status, ['open', 'processing'], true)) {
                throw new \RuntimeException('DISPUTED:请先处理未结售后。', 409);
            }
            if ($ticket->status === 'resolved' && $ticket->refund_cents > 0) {
                if (! self::confirmed('refund', $ticket->id, $ticket->refund_cents)) {
                    throw new \RuntimeException('REFUND_PENDING:退款尚未核销。', 409);
                }
                $refunds += $ticket->refund_cents;
            }
        }

        return $refunds;
    }

    private function invalid(string $reason): never
    {
        throw ValidationException::withMessages(['payment_ref' => $reason]);
    }
}
