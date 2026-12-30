<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class RefundOrder
{
    private static function newLine(object $market, object $ctx, object $source, array $row, bool $deposit): array
    {
        Shape::fields($row, $deposit ? ['line_ref', 'amount'] : ['line_ref', 'ticket_ref', 'amount']);
        Shape::valid(Shape::uuid($row['line_ref']));
        $item = CustomerRecords::locate(DB::table('order_items')->where(['order_id' => $ctx->order_id])
            ->whereNull('parent_id'), $market, 'order_items', $row['line_ref'], true);
        $amount = LocalMoney::parse($market, $row['amount']);
        $snap = DB::table('pc_order_line_snapshots')->where(['context_id' => $ctx->id, 'order_item_id' => $item->id])->sole();
        $line = json_decode($snap->amounts, true, 8, JSON_THROW_ON_ERROR);
        $assigned = DB::table('pc_refund_allocations')->where(['source_id' => $source->id, 'order_item_id' => $item->id])
            ->whereIn('status', ['held', 'confirmed'])->lockForUpdate()->get();
        $case = null;
        $quantity = 0;
        if ($deposit) {
            Guard::check($ctx->flow === 'rent', 409, 'DEPOSIT_UNAVAILABLE');
            $units = DB::table('pc_rental_allocations')->where(['context_id' => $ctx->id, 'order_item_id' => $item->id,
                'kind' => 'robot'])->lockForUpdate()->get();
            Guard::check(count($units) === $snap->quantity && $units->every(fn ($u) => $u->inspected_at !== null
                || $u->status === 'canceled'), 409, 'INSPECTION_REQUIRED');
            $limit = (int) $line['deposit_separate_minor'] - $units->sum('damage_minor') - $units->sum('overdue_minor');
        } else {
            Shape::valid(Shape::uuid($row['ticket_ref']));
            $case = CustomerRecords::locate(DB::table('after_sale')->where(['order_id' => $ctx->order_id,
                'order_item_id' => $item->id, 'customer_id' => $ctx->customer_id]), $market, 'after_sales', $row['ticket_ref'], true);
            $claim = DB::table('pc_after_sale_claims')->where(['after_sale_id' => $case->id, 'market_id' => $market->id,
                'order_item_id' => $item->id, 'order_id' => $ctx->order_id])->lockForUpdate()->first();
            Guard::check($claim && $case->status === 'approved' && in_array($case->type, ['refund', 'return_refund'], true)
                && ! $assigned->contains('after_sale_id', $case->id) && $amount <= $claim->max_minor,
                409, 'AFTER_SALE_REQUIRED');
            $quantity = $claim->quantity;
            Guard::check($assigned->sum('quantity') + $quantity <= $snap->quantity, 409, 'QUANTITY_EXCEEDED');
            $limit = (int) $line['order_due_minor'];
        }
        Guard::check($amount + $assigned->sum('amount_minor') <= $limit, 409, 'REFUND_EXCEEDED');

        return ['source_id' => $source->id, 'order_item_id' => $item->id, 'after_sale_id' => $case?->id,
            'quantity' => $quantity, 'amount_minor' => $amount, 'kind' => $deposit ? 'deposit_return' : 'refund',
            'status' => 'held', 'created_at' => now('UTC'), 'updated_at' => now('UTC')];
    }

    public static function request(AdminAccess $actor, object $market, string $ref, array $input, string $key): array
    {
        Shape::valid(! array_diff(array_keys($input), ['version', 'attempt_ref', 'lines', 'amount', 'reason', 'evidence_ref'])
            && Shape::uuid($input['attempt_ref'] ?? null) && is_array($input['lines'] ?? null)
            && array_is_list($input['lines']) && count($input['lines']) >= 1 && count($input['lines']) <= 20
            && is_string($input['reason'] ?? null) && trim($input['reason']) !== '' && mb_strlen($input['reason']) <= 1000
            && (! isset($input['evidence_ref']) || Shape::uuid($input['evidence_ref'])));
        $where = ['ref' => $input['attempt_ref'], 'market_id' => $market->id, 'status' => 'confirmed'];
        $hint = DB::table('payment_attempts')->where($where)->first();
        Guard::check($hint && CustomerRecords::ref($market, 'orders', $hint->order_id) === $ref, 404, 'NOT_FOUND');
        [$order, $ctx, $contract] = MoneyBook::order($market, $hint->order_id);
        Guard::check(($input['version'] ?? null) === CustomerRecords::version($order) && ! MoneyBook::blocked($order->id),
            409, 'VERSION_CONFLICT');
        $a = DB::table('payment_attempts')->where($where)->lockForUpdate()->sole();
        $account = PaymentAccount::resolve($market, $contract, $a->method, false);
        Guard::check($a->account_id === $account->id && $a->provider_ref && $a->currency === $market->currency
            && $a->exponent === $market->exponent, 409, 'ACCOUNT_MISMATCH');
        $deposit = MoneyBook::chargeField($a->operation) === 'deposit_separate_minor';
        $source = DB::table('regional_money_entries')->where(['attempt_id' => $a->id, 'account_id' => $account->id,
            'order_id' => $order->id, 'kind' => $deposit ? 'deposit' : 'payment'])->lockForUpdate()->sole();
        $amount = LocalMoney::parse($market, $input['amount'] ?? null);
        $rows = [];
        foreach ($input['lines'] as $row) {
            Shape::valid(is_array($row));
            $allocation = self::newLine($market, $ctx, $source, $row, $deposit);
            Shape::valid(! isset($rows[$allocation['order_item_id']]));
            $rows[$allocation['order_item_id']] = $allocation;
        }
        $spent = (int) DB::table('regional_money_entries')->where('original_entry_id', $source->id)
            ->lockForUpdate()->get()->sum('signed_minor');
        $busy = DB::table('pc_refund_allocations')->where(['source_id' => $source->id, 'status' => 'held'])
            ->lockForUpdate()->get()->sum('amount_minor');
        Guard::check($amount === array_sum(array_column($rows, 'amount_minor')) && $amount + $busy <= $source->signed_minor + $spent,
            409, 'REFUND_EXCEEDED');
        $id = (string) Str::uuid();
        $attempt = DB::table('payment_attempts')->insertGetId(['ref' => $id, 'market_id' => $market->id, 'order_id' => $order->id,
            'account_id' => $account->id, 'method' => $a->method, 'operation' => $deposit ? 'deposit_return' : 'refund',
            'original_id' => $a->id, 'attempt_key' => Shape::digest([$actor->subject, $key]),
            'merchant_order_no' => 'I'.str_replace('-', '', $id), 'amount_minor' => $amount, 'currency' => $market->currency,
            'exponent' => $market->exponent, 'status' => 'under_review', 'proof' => Crypt::encryptString(Shape::encode($input)),
            'recorded_by' => $actor->adminId, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
        foreach ($rows as $row) {
            DB::table('pc_refund_allocations')->insert($row + ['attempt_id' => $attempt]);
        }

        return ['refund_ref' => $id, 'status' => 'under_review', 'version' => 1];
    }

    public static function review(AdminAccess $actor, object $market, object $a, object $contract, array $input): array
    {
        Guard::check(in_array($a->operation, ['refund', 'deposit_return'], true) && $a->status === 'under_review'
            && $actor->adminId !== $a->recorded_by && ! MoneyBook::blocked($a->order_id));
        Shape::valid(in_array($input['decision'], ['approve', 'reject'], true));
        PaymentAccount::audit($actor, $market, $a->ref, 'refund.'.$input['decision'], $input);
        $account = PaymentAccount::resolve($market, $contract, $a->method, false);
        Guard::check($account->id === $a->account_id);
        $original = self::original($a);
        if ($input['decision'] === 'reject') {
            return self::fail($a, 'rejected', $actor->adminId);
        }
        $manual = $account->provider === 'bank';
        $status = $manual ? 'awaiting_return' : 'pending';
        DB::table('payment_attempts')->where('id', $a->id)->update(['status' => $status, 'reviewed_by' => $actor->adminId,
            'version' => $a->version + 1, 'updated_at' => now('UTC')]);
        if (! $manual) {
            Guard::check(in_array($market->code, explode(',', (string) getenv('PC_GATEWAY_REFUND_MARKETS', true)), true),
                403, 'FEATURE_DISABLED');
            GatewayWorker::enqueue($market, $account, $a->id, $original->provider_ref);
        }

        return ['ref' => $a->ref, 'status' => $status, 'version' => $a->version + 1];
    }

    private static function original(object $a): object
    {
        $source = DB::table('payment_attempts')->where(['id' => $a->original_id, 'market_id' => $a->market_id,
            'order_id' => $a->order_id, 'account_id' => $a->account_id, 'currency' => $a->currency, 'exponent' => $a->exponent,
            'status' => 'confirmed'])->lockForUpdate()->first();
        Guard::check($source && $source->provider_ref && $a->amount_minor <= $source->amount_minor
            && (($a->operation === 'deposit_return') === (MoneyBook::chargeField($source->operation) === 'deposit_separate_minor')),
            409, 'ORIGINAL_REQUIRED');

        return $source;
    }

    private static function fail(object $a, string $status, ?int $actor = null): array
    {
        DB::table('payment_attempts')->where('id', $a->id)->update(['status' => $status, 'version' => $a->version + 1,
            'reviewed_by' => $actor ?? $a->reviewed_by, 'updated_at' => now('UTC')]);
        DB::table('pc_refund_allocations')->where(['attempt_id' => $a->id, 'status' => 'held'])
            ->update(['status' => 'failed', 'updated_at' => now('UTC')]);

        return ['ref' => $a->ref, 'status' => $status];
    }

    public static function bank(AdminAccess $actor, object $market, string $ref, array $input): array
    {
        Shape::fields($input, ['version', 'evidence_ref', 'reason']);
        $where = ['market_id' => $market->id, 'ref' => $ref];
        $found = DB::table('payment_attempts')->where($where)->first();
        Guard::check($found !== null, 404, 'NOT_FOUND');
        [, , $contract] = MoneyBook::order($market, $found->order_id);
        $a = DB::table('payment_attempts')->where($where)->lockForUpdate()->sole();
        Guard::check($a->status === 'awaiting_return' && $a->method === 'corporate' && $a->version === $input['version']
            && $actor->adminId !== $a->recorded_by && $a->reviewed_by, 409, 'STATE_CONFLICT');
        PaymentAccount::audit($actor, $market, $ref, 'refund.bank', $input);
        $account = PaymentAccount::resolve($market, $contract, $a->method, false);
        $proof = json_decode((string) getenv('PC_FINANCE_EVIDENCE', true), true, 12)[$market->code][$input['evidence_ref']] ?? null;
        Guard::check(($proof['region'] ?? null) === 'INTL' && ($proof['account_ref'] ?? null) === $account->account_ref
            && $a->account_id === $account->id && ($proof['attempt_ref'] ?? '') === $ref
            && ($proof['contract_ref'] ?? '') === $contract->ref && ($proof['original_ref'] ?? '') === self::original($a)->ref
            && in_array($proof['result'] ?? null, ['returned', 'failed'], true), 409, 'EVIDENCE_REQUIRED');
        if ($proof['result'] === 'failed') {
            return self::fail($a, 'failed');
        }
        Shape::valid(is_string($proof['bank_reference'] ?? null) && preg_match('/^[a-zA-Z0-9_.:\/-]{4,120}$/D', $proof['bank_reference'])
            && PartnerRules::date($proof['occurred_at'] ?? null) <= PartnerRules::now());
        if (LocalMoney::parse($market, $proof['amount'] ?? null) !== $a->amount_minor) {
            return MoneyBook::dispute($market, $a, 'BANK_RETURN_MISMATCH', LocalMoney::format($market, $a->amount_minor),
                ['evidence_ref' => $input['evidence_ref']]);
        }

        return self::finish($market, $a, strtoupper($proof['bank_reference']), PartnerRules::date($proof['occurred_at']),
            $actor->adminId, null);
    }

    public static function provider(object $market, object $a, array $doc, int $receipt): array
    {
        $original = self::original($a);
        if (! hash_equals($original->provider_ref, $doc['original_tx']) || $a->method === 'corporate' || ! $a->reviewed_by) {
            return MoneyBook::dispute($market, $a, 'REFUND_MISMATCH', ['ref' => $a->ref], ['receipt' => $receipt]);
        }
        if ($doc['status'] === 'success') {
            return self::finish($market, $a, $doc['tx'], PartnerRules::date($doc['occurred_at']), null, $receipt);
        }
        if (in_array($a->status, ['confirmed', 'rejected', 'failed', 'expired'], true)) {
            if ($a->status === 'confirmed' && in_array($doc['status'], ['failed', 'expired'], true)) {
                return MoneyBook::dispute($market, $a, 'REFUND_CONFLICT', ['status' => 'confirmed'], ['receipt' => $receipt]);
            }

            return ['status' => $a->status];
        }
        if (in_array($doc['status'], ['failed', 'expired'], true)) {
            return self::fail($a, $doc['status']);
        }

        return ['status' => $doc['status']];
    }

    private static function finish(object $market, object $a, string $tx, string $when, ?int $reviewer, ?int $receipt): array
    {
        $key = Shape::digest(['outgoing', $tx]);
        $posted = DB::table('regional_money_entries')->where(['account_id' => $a->account_id,
            'external_fact_key' => $key])->lockForUpdate()->first();
        if ($posted && $posted->attempt_id === $a->id && (int) $posted->signed_minor === -$a->amount_minor) {
            return ['ref' => $a->ref, 'status' => 'confirmed'];
        }
        if ($posted || ! in_array($a->status, ['awaiting_return', 'pending', 'processing', 'unknown'], true)) {
            return MoneyBook::dispute($market, $a, 'REFUND_CONFLICT', ['status' => $a->status], ['fact' => $key]);
        }
        $rows = DB::table('pc_refund_allocations')->where(['attempt_id' => $a->id, 'status' => 'held'])
            ->orderBy('id')->lockForUpdate()->get();
        Guard::check($rows->sum('amount_minor') === $a->amount_minor && $rows->pluck('source_id')->unique()->count() === 1,
            409, 'REFUND_MISMATCH');
        $source = DB::table('regional_money_entries')->where(['id' => $rows->first()->source_id,
            'attempt_id' => $a->original_id, 'account_id' => $a->account_id, 'order_id' => $a->order_id])->lockForUpdate()->sole();
        $spent = (int) DB::table('regional_money_entries')->where('original_entry_id', $source->id)
            ->lockForUpdate()->get()->sum('signed_minor');
        Guard::check($a->amount_minor <= $source->signed_minor + $spent, 409, 'REFUND_EXCEEDED');
        MoneyBook::append($a, $key, $a->operation, -$a->amount_minor, $when, $reviewer, $receipt, $source->id);
        DB::table('payment_attempts')->where('id', $a->id)->update(['status' => 'confirmed',
            'provider_ref' => $reviewer ? $key : $tx, 'version' => $a->version + 1, 'updated_at' => now('UTC')]);
        DB::table('pc_refund_allocations')->where('attempt_id', $a->id)->update(['status' => 'confirmed', 'updated_at' => now('UTC')]);
        foreach ($rows as $r) {
            if ($r->after_sale_id) {
                Guard::check(DB::table('after_sale')->where(['id' => $r->after_sale_id, 'order_id' => $a->order_id,
                    'status' => 'approved'])->update(['status' => 'refunded', 'updated_at' => now('UTC')]) === 1, 409, 'STATE_CONFLICT');
                DB::table('order_items')->where(['order_id' => $a->order_id, 'id' => $r->order_item_id])
                    ->update(['qty_refunded' => DB::raw('COALESCE(qty_refunded, 0) + '.(int) $r->quantity)]);
                $ctx = DB::table('pc_order_contexts')->where(['order_id' => $a->order_id, 'market_id' => $market->id])->sole();
                if ($ctx->flow === 'skills') {
                    \Webkul\Shop\Services\Pc\Skills\SkillRecovery::stop($ctx, $r->order_item_id, 'refund_confirmed');
                }
            }
        }

        return ['ref' => $a->ref, 'status' => 'confirmed'];
    }
}
