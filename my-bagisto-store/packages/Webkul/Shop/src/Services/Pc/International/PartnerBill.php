<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 合同对应的伙伴往来，确认账单不产生支付指令。历史更正通过下一期增量体现。 */
final class PartnerBill
{
    public static function read(Request $request, AdminAccess $actor, object $market, array $input, ?string $ref): array
    {
        Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['cursor', 'limit', 'partner_ref']));
        $q = DB::table('market_fulfillments')->where(['market_id' => $market->id, 'status' => 'completed']);
        if (isset($input['partner_ref'])) {
            Shape::valid(Shape::uuid($input['partner_ref']));
            $q->whereIn('partner_id', DB::table('regional_partners')->select('id')->where(['ref' => $input['partner_ref'],
                'market_id' => $market->id]));
        }
        $project = static function ($row) use ($market, $ref) {
            $ctx = DB::table('pc_order_contexts')->where(['id' => $row->context_id, 'market_id' => $market->id])->sole();
            $partner = DB::table('regional_partners')->where(['market_id' => $market->id, 'id' => $row->partner_id])->sole();
            $bills = DB::table('pc_partner_settlements')->where('fulfillment_id', $row->id)->orderByDesc('revision')->get();
            $latest = $bills->first();
            $out = ['ref' => $row->ref, 'version' => $latest->version ?? 0, 'bill_ref' => $latest?->ref,
                'revision' => $latest->revision ?? 0, 'status' => $latest->status ?? 'unbilled',
                'partner' => $partner->display_name, 'partner_ref' => $partner->ref, 'currency' => $ctx->currency,
                'display_no' => DB::table('orders')->where('id', $ctx->order_id)->value('increment_id')];
            if ($ref) {
                $out['funds'] = MoneyBook::summary($ctx->order_id);
                $out['blocked'] = ! DeliveryDesk::clear($ctx);
                $out['statements'] = $bills->map(static function ($bill) {
                    $notice = DB::table('pc_settlement_notices')->where('settlement_id', $bill->id)->first();

                    return ['bill_ref' => $bill->ref, 'status' => $bill->status, 'revision' => $bill->revision,
                        'notice_ref' => $notice?->ref, 'notice_status' => $notice?->status,
                        'proof_ref' => $notice?->proof_ref, 'digest' => $bill->facts_digest,
                        'delta_minor' => (string) $bill->delta_minor, 'facts' => json_decode($bill->snapshot, true, 12, JSON_THROW_ON_ERROR)];
                })->all();
                $out['payout'] = 'manual_only';
            }

            return $out;
        };
        if ($ref) {
            $row = $q->where('ref', $ref)->first();
            Guard::check($row !== null, 404, 'NOT_FOUND');

            return $project($row);
        }

        return CustomerRecords::page($request, $q, 'partner.statement.'.$actor->fingerprint(), $input, $project, 'INTL');
    }

    private static function calculate(object $market, object $row, object $ctx, object $contract): array
    {
        Guard::check(DeliveryDesk::clear($ctx), 409, 'RECONCILIATION_REQUIRED');
        $terms = $contract->terms['partner_terms'] ?? [];
        $partner = DB::table('regional_partners')->where(['market_id' => $market->id, 'id' => $row->partner_id])->sharedLock()->sole();
        Guard::check(($terms['partner_ref'] ?? '') === $partner->ref && $contract->seller_ref === $partner->legal_ref
            && ($terms['agreement_ref'] ?? null) === $partner->agreement_ref && Shape::uuid($partner->agreement_ref)
            && ($terms['currency'] ?? '') === $ctx->currency && ($terms['basis'] ?? null) === 'net_collected_ex_deposit'
            && ($terms['rounding'] ?? null) === 'floor' && Shape::uuid($terms['approval_ref'] ?? null)
            && is_int($terms['share_bps'] ?? null) && $terms['share_bps'] >= 0 && $terms['share_bps'] <= 10000
            && ($terms['timezone'] ?? null) === $ctx->service_timezone, 409, 'AGREEMENT_REQUIRED');
        $rows = DB::table('regional_money_entries')->where('order_id', $ctx->order_id)->orderBy('id')->lockForUpdate()->get();
        $items = [];
        $basis = $deposit = 0;
        foreach ($rows as $entry) {
            Guard::check($entry->currency === $ctx->currency && $entry->exponent === $ctx->exponent, 409, 'CURRENCY_MISMATCH');
            if ($entry->kind !== 'deduction') {
                Guard::check(DB::table('pc_statement_rows as r')->join('pc_statement_batches as b', 'r.batch_ref', '=', 'b.ref')
                    ->where(['r.entry_id' => $entry->id, 'r.account_id' => $entry->account_id, 'r.market_id' => $market->id,
                        'r.status' => 'matched', 'b.differences' => 0, 'b.account_id' => $entry->account_id])
                    ->sharedLock()->first(['r.id']) !== null, 409, 'RECONCILIATION_REQUIRED');
            }
            $net = in_array($entry->kind, ['payment', 'refund'], true) ? (int) $entry->signed_minor : 0;
            $basis += $net;
            $deposit += $entry->signed_minor - $net;
            $items[] = ['entry_id' => $entry->id, 'kind' => $entry->kind, 'signed_minor' => $entry->signed_minor,
                'basis_minor' => $net, 'occurred_at' => (new \DateTimeImmutable($entry->occurred_at, new \DateTimeZone('UTC')))
                    ->setTimezone(new \DateTimeZone($ctx->service_timezone))->format(DATE_ATOM)];
        }
        Guard::check($basis >= 0 && $deposit === 0, 409, 'RECONCILIATION_REQUIRED');
        $due = intdiv($basis * $terms['share_bps'], 10000);
        $accepted = (int) DB::table('pc_partner_settlements')->where(['fulfillment_id' => $row->id, 'status' => 'acknowledged'])
            ->sum('delta_minor');

        return ['terms' => $terms, 'items' => $items, 'basis' => LocalMoney::format($market, $basis),
            'payable' => LocalMoney::format($market, $due), 'previous_minor' => (string) $accepted,
            'delta_minor' => (string) ($due - $accepted), 'contract_ref' => $contract->ref];
    }

    public static function change(AdminAccess $actor, object $market, string $ref, array $input, string $action): array
    {
        Shape::fields($input, $action === 'prepare' ? ['version', 'reason', 'evidence_ref']
            : ['version', 'bill_ref', 'reason', 'evidence_ref']);
        $row = DB::table('market_fulfillments')->where(['ref' => $ref, 'market_id' => $market->id, 'status' => 'completed'])->first();
        Guard::check($row !== null, 404, 'NOT_FOUND');
        $orderId = DB::table('pc_order_contexts')->where(['id' => $row->context_id, 'market_id' => $market->id])->value('order_id');
        [, $ctx, $contract] = MoneyBook::order($market, $orderId);
        $last = DB::table('pc_partner_settlements')->where('fulfillment_id', $row->id)->orderByDesc('revision')->lockForUpdate()->first();
        Guard::check(($last->version ?? 0) === $input['version'], 409, 'VERSION_CONFLICT');
        $v = $input['version'] + 1;
        $now = PartnerRules::now();
        if ($action === 'prepare') {
            Guard::check(! $last || in_array($last->status, ['acknowledged', 'voided'], true), 409, 'STATE_CONFLICT');
            $facts = self::calculate($market, $row, $ctx, $contract);
            Guard::check(! $last || $last->status === 'voided' || (int) $facts['delta_minor'] !== 0, 409, 'NO_ADJUSTMENT');
            $bill = (string) Str::uuid();
            $id = DB::table('pc_partner_settlements')->insertGetId(['ref' => $bill, 'market_id' => $market->id,
                'fulfillment_id' => $row->id, 'partner_id' => $row->partner_id, 'agreement_ref' => $facts['terms']['agreement_ref'],
                'revision' => ($last->revision ?? 0) + 1, 'version' => $v, 'currency' => $market->currency, 'exponent' => $market->exponent,
                'delta_minor' => (int) $facts['delta_minor'], 'expected_minor' => (int) $facts['payable']['amount_minor'],
                'snapshot' => Shape::encode($facts), 'facts_digest' => Shape::digest($facts), 'status' => 'prepared',
                'preparer_id' => $actor->adminId, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($facts['items'] as $item) {
                unset($item['occurred_at']);
                DB::table('pc_partner_settlement_items')->insert($item + ['settlement_id' => $id, 'created_at' => $now]);
            }
            $status = 'prepared';
        } else {
            Guard::check($last && $last->ref === $input['bill_ref'] && $last->preparer_id !== $actor->adminId
                && in_array($last->status, ['prepared', 'awaiting_partner'], true), 409, 'STATE_CONFLICT');
            $bill = $last->ref;
            $notice = DB::table('pc_settlement_notices')->where('settlement_id', $last->id);
            if ($action === 'void') {
                $status = 'voided';
                $notice->update(['status' => 'withdrawn', 'updated_at' => $now]);
            } else {
                $facts = self::calculate($market, $row, $ctx, $contract);
                Guard::check(hash_equals($last->facts_digest, Shape::digest($facts)), 409, 'STATEMENT_STALE');
                if ($action === 'review') {
                    Guard::check($last->status === 'prepared', 409, 'STATE_CONFLICT');
                    $status = 'awaiting_partner';
                    DB::table('pc_settlement_notices')->insert(['ref' => (string) Str::uuid(), 'settlement_id' => $last->id,
                        'recipient_ref' => $facts['terms']['partner_ref'], 'digest' => $last->facts_digest,
                        'status' => 'manual_delivery', 'created_at' => $now, 'updated_at' => $now]);
                } else {
                    Guard::check($action === 'ack' && $last->status === 'awaiting_partner', 409, 'STATE_CONFLICT');
                    $out = (clone $notice)->lockForUpdate()->sole();
                    $proof = json_decode((string) getenv('PC_FINANCE_EVIDENCE', true), true, 10)[$market->code][$input['evidence_ref']] ?? [];
                    Guard::check(($proof['region'] ?? '') === 'INTL' && ($proof['result'] ?? '') === 'partner_acknowledged'
                        && ($proof['partner_ref'] ?? '') === $out->recipient_ref && ($proof['notice_ref'] ?? '') === $out->ref
                        && ($proof['digest'] ?? '') === $out->digest && ($proof['bill_ref'] ?? '') === $bill, 409, 'EVIDENCE_REQUIRED');
                    $status = 'acknowledged';
                    $notice->update(['status' => 'acknowledged', 'proof_ref' => $input['evidence_ref'], 'updated_at' => $now]);
                }
            }
            DB::table('pc_partner_settlements')->where('id', $last->id)->update(['status' => $status, 'version' => $v,
                'reviewer_id' => $last->reviewer_id ?? $actor->adminId, 'evidence_ref' => $input['evidence_ref'], 'updated_at' => $now]);
        }
        PaymentAccount::audit($actor, $market, $bill, 'settlement.'.$action, $input);

        return ['ref' => $ref, 'bill_ref' => $bill, 'status' => $status, 'version' => $v];
    }
}
