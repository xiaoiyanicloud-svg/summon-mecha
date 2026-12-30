<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** 输入为本区经授权的完整原币结算窗口，窗口左闭右开。只记录差异，不从账单自动创造实收。 */
final class StatementMatching
{
    public static function import(): array
    {
        $runtime = app(RegionRuntime::class);
        $raw = stream_get_contents(STDIN, 1048577);
        Guard::check($runtime->region === 'INTL' && $runtime->role === 'import' && RegionalModules::installed('intl.refunds')
            && strlen($raw) <= 1048576 && hash_equals((string) getenv('PC_STATEMENT_SHA256', true), hash('sha256', $raw)));
        $data = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        Shape::fields($data, ['region', 'market', 'batch_ref', 'account_ref', 'currency', 'from', 'until', 'rows']);
        Shape::valid($data['region'] === 'INTL' && Shape::uuid($data['account_ref']) && Shape::uuid($data['batch_ref'])
            && is_array($data['rows']) && array_is_list($data['rows']) && count($data['rows']) <= 2500
            && PartnerRules::date($data['from']) < PartnerRules::date($data['until'])
            && PartnerRules::date($data['until']) <= PartnerRules::now());

        return DB::transaction(static function () use ($runtime, $data, $raw) {
            $market = PartnerRules::market($runtime, $data['market']);
            Guard::check($data['currency'] === $market->currency);
            $account = DB::table('market_payment_accounts')->where(['account_ref' => $data['account_ref'], 'market_id' => $market->id])
                ->lockForUpdate()->sole();
            PaymentAccount::bound($market, $account);
            $batch = DB::table('pc_statement_batches')->where('ref', $data['batch_ref'])->lockForUpdate()->first();
            if ($batch) {
                Guard::check($batch->account_id === $account->id && hash_equals($batch->digest, hash('sha256', $raw)), 409, 'VERSION_CONFLICT');

                return ['matched' => $batch->matched, 'differences' => $batch->differences];
            }
            $from = PartnerRules::date($data['from']);
            $end = PartnerRules::date($data['until']);
            $entries = DB::table('regional_money_entries')->where(['account_id' => $account->id, 'currency' => $market->currency,
                'exponent' => $market->exponent])->where('occurred_at', '>=', $from)->where('occurred_at', '<', $end)
                ->where('kind', '<>', 'deduction')->limit(5001)->lockForUpdate()->get();
            Shape::valid(count($entries) <= 5000);
            $index = $entries->keyBy(fn ($entry) => $entry->external_fact_key.'.'.$entry->kind);
            $matched = $differences = 0;
            $seen = [];
            foreach ($data['rows'] as $pos => $r) {
                Shape::fields($r, ['provider_tx', 'merchant_order_no', 'kind', 'amount', 'occurred_at']);
                $when = PartnerRules::date($r['occurred_at']);
                Shape::valid($when >= $from && $when < $end && is_string($r['provider_tx'])
                    && preg_match('/^[a-zA-Z0-9_.:\/-]{1,128}$/D', $r['provider_tx'])
                    && is_string($r['merchant_order_no']) && preg_match('/^I[0-9a-f]{32}$/D', $r['merchant_order_no'])
                    && in_array($r['kind'], ['payment', 'deposit', 'refund', 'deposit_return'], true));
                $in = in_array($r['kind'], ['payment', 'deposit'], true);
                $minor = LocalMoney::parse($market, $r['amount']) * ($in ? 1 : -1);
                $tx = $account->provider === 'bank' ? strtoupper($r['provider_tx']) : $r['provider_tx'];
                $fact = Shape::digest([$in ? 'incoming' : 'outgoing', $tx]);
                $entry = $index->get($fact.'.'.$r['kind']);
                $attempt = DB::table('payment_attempts')->where(['account_id' => $account->id, 'market_id' => $market->id,
                    'merchant_order_no' => $r['merchant_order_no']])->first();
                $ok = $entry && ! isset($seen[$entry->id]) && $entry->signed_minor === $minor
                    && $entry->attempt_id === $attempt?->id && $entry->order_id === $attempt->order_id;
                if ($ok) {
                    $seen[$entry->id] = true;
                    $matched++;
                } else {
                    $differences++;
                    MoneyBook::dispute($market, $attempt, 'STATEMENT_DIFFERENCE', ['fact' => $fact, 'kind' => $r['kind']],
                        ['batch' => $data['batch_ref'], 'position' => $pos, 'amount' => $r['amount']]);
                }
                DB::table('pc_statement_rows')->insert(['market_id' => $market->id, 'account_id' => $account->id,
                    'row_digest' => Shape::digest([$data['batch_ref'], $pos, $r]), 'batch_ref' => $data['batch_ref'],
                    'provider_tx' => $fact, 'kind' => $r['kind'], 'signed_minor' => $minor, 'currency' => $market->currency,
                    'exponent' => $market->exponent, 'occurred_at' => $when, 'entry_id' => $entry?->id,
                    'status' => $ok ? 'matched' : 'unmatched', 'created_at' => now('UTC')]);
            }
            foreach ($entries as $entry) {
                if (! isset($seen[$entry->id])) {
                    $differences++;
                    MoneyBook::dispute($market, null, 'STATEMENT_MISSING', ['entry' => $entry->ref],
                        ['batch' => $data['batch_ref']], $entry->order_id);
                }
            }
            DB::table('pc_statement_batches')->insert(['ref' => $data['batch_ref'], 'account_id' => $account->id,
                'digest' => hash('sha256', $raw), 'matched' => $matched, 'differences' => $differences,
                'from_at' => $from, 'until_at' => $end, 'created_at' => now('UTC')]);

            return compact('matched', 'differences');
        }, 3);
    }
}
