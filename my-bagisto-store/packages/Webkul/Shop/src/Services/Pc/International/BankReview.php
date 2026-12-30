<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class BankReview
{
    public static function decide(AdminAccess $actor, object $market, string $ref, array $input, bool $record): array
    {
        Shape::fields($input, $record ? ['version', 'reason', 'evidence_ref'] : ['version', 'reason', 'decision', 'evidence_ref']);
        $where = ['market_id' => $market->id, 'ref' => $ref];
        $found = DB::table('payment_attempts')->where($where)->first();
        Guard::check($found !== null, 404, 'NOT_FOUND');
        [$order, $ctx, $contract, $totals] = MoneyBook::order($market, $found->order_id);
        $attempt = DB::table('payment_attempts')->where($where)->lockForUpdate()->sole();
        Guard::check($attempt->version === $input['version'], 409, 'VERSION_CONFLICT');
        if (! $record && in_array($attempt->operation, ['refund', 'deposit_return'], true)
            && \Webkul\Shop\Services\Region\RegionalModules::installed('intl.refunds')) {
            return RefundOrder::review($actor, $market, $attempt, $contract, $input);
        }
        Guard::check(in_array($attempt->operation, ['bank', 'bank_deposit'], true) && $attempt->method === 'corporate', 409, 'STATE_CONFLICT');
        $account = PaymentAccount::resolve($market, $contract, 'corporate', false);
        Guard::check($attempt->account_id === $account->id, 409, 'ACCOUNT_MISMATCH');
        $decision = $record ? 'record' : $input['decision'];
        Shape::valid($record || in_array($decision, ['approve', 'reject'], true));
        Guard::check($record ? in_array($attempt->status, ['submitted', 'awaiting_transfer'], true)
            : ($attempt->status === 'recorded' && $attempt->recorded_by && $attempt->recorded_by !== $actor->adminId));
        PaymentAccount::audit($actor, $market, $ref, 'bank.'.$decision, $input);
        $proof = json_decode((string) getenv('PC_FINANCE_EVIDENCE', true), true, 12)[$market->code][$input['evidence_ref']] ?? null;
        Guard::check(is_array($proof) && ($proof['region'] ?? null) === 'INTL'
            && ($proof['attempt_ref'] ?? null) === $ref && ($proof['account_ref'] ?? null) === $account->account_ref
            && ($proof['contract_ref'] ?? null) === $contract->ref && ($proof['payee_ref'] ?? null) === $account->legal_ref,
            409, 'EVIDENCE_REQUIRED');
        $update = ['updated_at' => now('UTC'), 'version' => $attempt->version + 1];
        if ($record && ($proof['result'] ?? null) === 'no_transfer') {
            $update += ['status' => 'recorded', 'recorded_by' => $actor->adminId,
                'review' => Crypt::encryptString(Shape::digest($proof))];
        } elseif ($decision === 'reject') {
            Guard::check(($proof['result'] ?? null) === 'no_transfer'
                && hash_equals(Crypt::decryptString($attempt->review), Shape::digest($proof)), 409, 'EVIDENCE_REQUIRED');
            $update += ['status' => 'rejected', 'reviewed_by' => $actor->adminId];
        } else {
            $expected = LocalMoney::format($market, (int) $totals[MoneyBook::chargeField($attempt->operation)]);
            $amount = $proof['amount'] ?? [];
            if (($proof['result'] ?? null) !== 'received' || ! is_array($amount)
                || Shape::digest($amount) !== Shape::digest($expected)) {
                return MoneyBook::dispute($market, $attempt, 'BANK_MISMATCH', $expected,
                    ['evidence_ref' => $input['evidence_ref'], 'digest' => Shape::digest([$amount])]);
            }
            $tx = $proof['bank_reference'] ?? null;
            Shape::valid(is_string($tx) && preg_match('/^[a-zA-Z0-9_.:\/-]{4,120}$/D', $tx)
                && PartnerRules::date($proof['occurred_at'] ?? null) <= PartnerRules::now());
            $tx = strtoupper($tx);
            $digest = Shape::digest(['bank', $tx]);
            if (($attempt->bank_digest !== null && $attempt->bank_digest !== $digest) || DB::table('payment_attempts')
                ->where(['account_id' => $account->id, 'bank_digest' => $digest])->where('id', '<>', $attempt->id)
                ->lockForUpdate()->first()) {
                return MoneyBook::dispute($market, $attempt, 'BANK_REFERENCE_MISMATCH', ['attempt_ref' => $ref], ['digest' => $digest]);
            }
            $digest = Shape::digest($proof);
            if (! $record) {
                Guard::check(hash_equals(Crypt::decryptString($attempt->review), $digest), 409, 'EVIDENCE_CHANGED');

                return MoneyBook::credit($market, $attempt, $tx, $amount, PartnerRules::date($proof['occurred_at']),
                    $actor->adminId, null);
            }
            $update += ['bank_digest' => Shape::digest(['bank', $tx]), 'status' => 'recorded', 'recorded_by' => $actor->adminId, 'review' => Crypt::encryptString($digest)];
        }
        DB::table('payment_attempts')->where('id', $attempt->id)->update($update);
        if ($update['status'] === 'rejected' && ! MoneyBook::blocked($order->id)) {
            $cancel = DB::table('pc_order_cancellations')->where(['context_id' => $ctx->id, 'status' => 'pending_review'])
                ->lockForUpdate()->first();
            if ($cancel && ! DB::table('regional_money_entries')->where('order_id', $order->id)->exists()) {
                InternationalOrder::release($ctx);
                DB::table('pc_order_cancellations')->where('id', $cancel->id)
                    ->update(['status' => 'canceled', 'released_at' => now('UTC')]);
            }
        }

        return ['ref' => $ref, 'status' => $update['status'], 'version' => $update['version']];
    }
}
