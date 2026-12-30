<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\Orders\OrderLedger;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 所有资金写入均由外层事务持有订单锁。按外部事实追加，证据或状态变化不能覆盖原账。 */
final class MoneyBook
{
    public static function order(object $market, int $id): array
    {
        Guard::check(DB::transactionLevel() > 0 && $market->runtime_region === 'INTL');
        $order = DB::table('orders')->where(['id' => $id, 'channel_id' => $market->channel_id])->lockForUpdate()->first();
        Guard::check($order !== null, 404, 'NOT_FOUND');
        $ctx = OrderLedger::find($market, $order, true);
        Guard::check($ctx?->source === 'pc.intl' && $ctx->currency === $market->currency, 404, 'NOT_FOUND');
        $contract = MarketContract::read($ctx);
        $totals = LocalMoney::total($market, [$contract->terms['totals']]);
        Guard::check((int) $totals['order_due_minor'] === LocalMoney::fromDecimal($market, $order->grand_total),
            409, 'CONTRACT_MISMATCH');

        return [$order, $ctx, $contract, $totals];
    }

    public static function dispute(object $market, ?object $attempt, string $reason, array $expected, array $observed,
        ?int $order = null): array
    {
        $order ??= $attempt?->order_id;
        $key = Shape::digest([$market->code, $order, $attempt?->ref, $reason, $expected, $observed]);
        $where = ['market_id' => $market->id, 'case_key' => $key];
        $row = DB::table('reconciliation_cases')->where($where)->lockForUpdate()->first();
        $ref = $row?->ref ?? (string) Str::uuid();
        if (! $row) {
            DB::table('reconciliation_cases')->insert($where + ['ref' => $ref, 'order_id' => $order, 'attempt_id' => $attempt?->id,
                'reason' => $reason, 'expected' => Shape::encode($expected), 'observed' => Shape::encode($observed),
                'status' => 'open', 'created_at' => now('UTC')]);
        }

        return ['ref' => $ref, 'status' => 'reconciling', 'reason' => $reason];
    }

    public static function blocked(int $order): bool
    {
        return DB::table('reconciliation_cases')->where('order_id', $order)->where('status', '<>', 'closed')
            ->sharedLock()->first(['id']) !== null;
    }

    public static function summary(int $order): array
    {
        $summary = ['payment' => 0, 'deposit' => 0, 'refund' => 0, 'deposit_return' => 0, 'deduction' => 0];
        foreach (DB::table('regional_money_entries')->where('order_id', $order)->sharedLock()->get() as $row) {
            Guard::check(isset($summary[$row->kind]), 409, 'FUNDS_MISMATCH');
            $summary[$row->kind] += (int) $row->signed_minor;
        }

        return $summary;
    }

    public static function confirmed(object $ctx): bool
    {
        $t = json_decode($ctx->totals, true, 12, JSON_THROW_ON_ERROR);
        $balances = self::summary($ctx->order_id);

        return $balances['payment'] === (int) $t['order_due_minor'] && $balances['payment'] > 0
            && $balances['deposit'] === (int) $t['deposit_separate_minor'] && ! self::blocked($ctx->order_id);
    }

    public static function append(object $attempt, string $fact, string $kind, int $signed, string $occurred,
        ?int $reviewer, ?int $receipt, ?int $original = null): void
    {
        Guard::check(DB::transactionLevel() > 0 && $signed !== 0 && ($reviewer || $receipt)
            && ($signed > 0) === ($original === null), 409, 'FUNDS_MISMATCH');
        DB::table('regional_money_entries')->insert(['ref' => (string) Str::uuid(), 'order_id' => $attempt->order_id,
            'attempt_id' => $attempt->id, 'account_id' => $attempt->account_id, 'external_fact_key' => $fact,
            'original_entry_id' => $original, 'kind' => $kind, 'signed_minor' => $signed, 'currency' => $attempt->currency,
            'exponent' => $attempt->exponent, 'occurred_at' => $occurred, 'source_receipt_id' => $receipt,
            'reviewer_id' => $reviewer, 'created_at' => now('UTC')]);
    }

    public static function chargeField(string $operation): string
    {
        Guard::check(in_array($operation, ['bank', 'charge', 'bank_deposit', 'charge_deposit'], true), 409, 'STATE_CONFLICT');

        return str_ends_with($operation, '_deposit') ? 'deposit_separate_minor' : 'order_due_minor';
    }

    public static function credit(object $market, object $attempt, string $tx, array $money,
        string $occurred, ?int $reviewer, ?int $receipt): array
    {
        [$order, $ctx, $contract, $totals] = self::order($market, $attempt->order_id);
        $account = PaymentAccount::resolve($market, $contract, $attempt->method, false);
        $field = self::chargeField($attempt->operation);
        $deposit = $field === 'deposit_separate_minor';
        $expected = LocalMoney::format($market, (int) $totals[$field]);
        $fact = Shape::digest(['incoming', $tx]);
        if ($account->id !== $attempt->account_id || $attempt->market_id !== $market->id
            || (int) $expected['amount_minor'] < 1 || $attempt->currency !== $market->currency
            || $attempt->exponent !== $market->exponent || (string) $attempt->amount_minor !== $expected['amount_minor']
            || Shape::digest($money) !== Shape::digest($expected)) {
            return self::dispute($market, $attempt, 'FUNDS_MISMATCH', $expected, $money);
        }
        $previous = DB::table('regional_money_entries')->where(['account_id' => $account->id, 'external_fact_key' => $fact])
            ->lockForUpdate()->get();
        if ($previous->isNotEmpty()) {
            if ($previous->every(fn ($e) => $e->attempt_id === $attempt->id && $e->order_id === $order->id)
                && $previous->sum('signed_minor') === $attempt->amount_minor) {
                return ['ref' => $attempt->ref, 'status' => 'confirmed'];
            }

            return self::dispute($market, $attempt, 'TRANSFER_REUSED', $expected, ['fact' => $fact]);
        }
        if ($order->status !== ($deposit ? 'pending_payment' : 'pending') || ! in_array($attempt->status, ['recorded', 'pending', 'processing', 'unknown'], true)
            || DB::table('pc_order_cancellations')->where('context_id', $ctx->id)->lockForUpdate()->first()
            || self::blocked($order->id) || DB::table('regional_money_entries')->where('order_id', $order->id)
                ->where('kind', $deposit ? 'deposit' : 'payment')->lockForUpdate()->first()
            || ($deposit && self::summary($order->id)['payment'] !== (int) $totals['order_due_minor'])) {
            return self::dispute($market, $attempt, 'LATE_OR_CONFLICTING_RECEIPT', $expected, ['fact' => $fact, 'status' => $order->status]);
        }
        self::append($attempt, $fact, $deposit ? 'deposit' : 'payment', (int) $totals[$field], $occurred, $reviewer, $receipt);
        DB::table('payment_attempts')->where('id', $attempt->id)->update(['status' => 'confirmed',
            'provider_ref' => str_starts_with($attempt->operation, 'bank') ? $fact : $tx, 'reviewed_by' => $reviewer,
            'version' => $attempt->version + 1, 'updated_at' => now('UTC')]);
        DB::table('orders')->where('id', $order->id)->update([
            'status' => $deposit || (int) $totals['deposit_separate_minor'] === 0 ? 'processing' : 'pending_payment',
            'updated_at' => now('UTC')]);

        return ['ref' => $attempt->ref, 'status' => 'confirmed'];
    }

    public static function resolve(AdminAccess $actor, object $market, string $ref, array $input): array
    {
        Shape::fields($input, ['version', 'resolution', 'evidence_ref', 'reason']);
        Shape::valid(in_array($input['resolution'], ['investigate', 'duplicate_verified', 'no_transfer', 'matched'], true));
        $q = DB::table('reconciliation_cases')->where(['market_id' => $market->id, 'ref' => $ref]);
        $row = (clone $q)->first();
        Guard::check($row !== null, 404, 'NOT_FOUND');
        if ($row->order_id) {
            self::order($market, $row->order_id);
        }
        $row = (clone $q)->lockForUpdate()->sole();
        Guard::check($row->version === $input['version'] && $row->status !== 'closed', 409, 'VERSION_CONFLICT');
        $close = $input['resolution'] !== 'investigate';
        if ($close) {
            Guard::check($row->owner_id && $actor->adminId !== $row->owner_id);
            $facts = json_decode((string) getenv('PC_FINANCE_EVIDENCE', true), true, 12);
            $proof = $facts[$market->code][$input['evidence_ref']] ?? null;
            Guard::check(($proof['case_ref'] ?? null) === $ref && ($proof['resolution'] ?? null) === $input['resolution']
                && ($proof['region'] ?? null) === 'INTL', 409, 'EVIDENCE_REQUIRED');
        }
        PaymentAccount::audit($actor, $market, $ref, 'case.'.$input['resolution'], $input);
        $q->update(['owner_id' => $row->owner_id ?? $actor->adminId, 'resolution' => Crypt::encryptString(Shape::encode($input)),
            'closed_at' => $close ? now('UTC') : null, 'status' => $close ? 'closed' : 'reviewing', 'version' => $row->version + 1]);

        return ['ref' => $ref, 'status' => $close ? 'closed' : 'reviewing', 'version' => $row->version + 1];
    }
}
