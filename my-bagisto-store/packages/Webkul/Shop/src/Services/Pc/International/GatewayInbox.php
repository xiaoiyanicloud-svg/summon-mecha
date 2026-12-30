<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class GatewayInbox
{
    /** 只接收已签约协议的原字节。校验前不将消息作为正文、日志或支付凭据保存。 */
    public static function accept(string $provider, string $ref, string $raw, array $headers,
        string $purpose = 'hook', ?string $expected = null): array
    {
        $runtime = app(RegionRuntime::class);
        Guard::check($runtime->region === 'INTL' && RegionalModules::installed('intl.gateway')
            && ($purpose === 'hook' ? $runtime->role === 'http' && $expected === null
                : $purpose === 'response' && $runtime->role === 'worker' && $expected !== null)
            && $provider === 'sandbox' && Shape::uuid($ref) && strlen($raw) > 0 && strlen($raw) <= 16384);
        $account = DB::table('market_payment_accounts')->where(['provider' => $provider, 'account_ref' => $ref,
            'accept_callbacks' => true])->whereIn('state', ['approved', 'paused'])->first();
        Guard::check($account && $account->account_ref === $ref && $account->reviewed_by
            && $account->reviewed_by !== $account->recorded_by);
        $market = DB::table('business_markets')->where('id', $account->market_id)->sole();
        $market->runtime_region = $runtime->region;
        $conf = PaymentAccount::bound($market, $account);
        $key = GatewayTransport::key($market, $account);
        $ts = $headers['time'] ?? null;
        $nonce = $headers['nonce'] ?? null;
        $sig = $headers['signature'] ?? null;
        Guard::check(is_string($ts) && preg_match('/^[1-9][0-9]{9}$/D', $ts) && abs(time() - (int) $ts) <= 180
            && Shape::uuid($nonce) && is_string($sig) && preg_match('/^[0-9a-f]{64}$/D', $sig)
            && hash_equals(GatewayTransport::signature($key['key'], $purpose, $ref, (int) $ts, $nonce, $raw), $sig));
        try {
            $doc = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Guard(422, 'INVALID_RECEIPT');
        }
        Shape::valid(is_array($doc) && Shape::encode($doc) === $raw);
        Shape::fields($doc, ['region', 'account', 'market', 'merchant', 'merchant_order_no', 'amount', 'operation',
            'event_id', 'tx', 'original_tx', 'status', 'occurred_at']);
        Guard::check($doc['region'] === 'INTL' && $doc['account'] === $ref && $doc['market'] === $market->code
            && $doc['merchant'] === $conf['merchant'] && ($expected === null || $doc['merchant_order_no'] === $expected));
        Shape::valid(is_string($doc['merchant_order_no']) && preg_match('/^I[a-f0-9]{32}$/D', $doc['merchant_order_no'])
            && Shape::uuid($doc['event_id']) && in_array($doc['operation'], ['charge', 'charge_deposit', 'refund', 'deposit_return'], true)
            && in_array($doc['status'], ['pending', 'success', 'failed', 'expired', 'unknown'], true)
            && is_array($doc['amount']) && PartnerRules::date($doc['occurred_at']) <= gmdate('Y-m-d H:i:s', time() + 180));
        foreach (['tx', 'original_tx'] as $k) {
            Shape::valid($doc[$k] === null || (is_string($doc[$k]) && preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $doc[$k])));
        }
        Shape::valid($doc['status'] !== 'success' || $doc['tx'] !== null);
        $money = $doc['amount'];
        Shape::fields($money, ['amount_minor', 'currency', 'exponent']);
        Shape::valid(is_string($money['currency']) && preg_match('/^[A-Z]{3}$/D', $money['currency']) && is_int($money['exponent'])
            && is_string($money['amount_minor']) && preg_match('/^(0|[1-9][0-9]{0,15})$/D', $money['amount_minor']));

        return DB::transaction(static function () use ($doc, $market, $account, $raw, $money) {
            $where = ['market_id' => $market->id, 'account_id' => $account->id, 'merchant_order_no' => $doc['merchant_order_no']];
            $hint = DB::table('payment_attempts')->where($where)->first();
            $attempt = null;
            if ($hint) {
                MoneyBook::order($market, $hint->order_id);
                $attempt = DB::table('payment_attempts')->where($where)->lockForUpdate()->sole();
                Guard::check($attempt->merchant_order_no === $doc['merchant_order_no']);
            }
            Guard::check(DB::table('market_payment_accounts')->where(['id' => $account->id, 'market_id' => $market->id,
                'version' => $account->version, 'accept_callbacks' => true])->sharedLock()->first() !== null);
            $event = ['account_id' => $account->id, 'event_key' => Shape::digest([$doc['event_id']])];
            $hash = hash('sha256', $raw);
            $seen = DB::table('payment_event_receipts')->where($event)->lockForUpdate()->first();
            if ($seen) {
                if ($seen->payload_digest !== $hash) {
                    $prior = $seen->attempt_id ? DB::table('payment_attempts')->where('id', $seen->attempt_id)->first() : null;
                    if ($prior && $prior->order_id !== $attempt?->order_id) {
                        MoneyBook::dispute($market, $prior, 'EVENT_CONFLICT', ['digest' => $seen->payload_digest], ['digest' => $hash]);
                    }

                    return MoneyBook::dispute($market, $attempt, 'EVENT_CONFLICT', ['digest' => $seen->payload_digest], ['digest' => $hash]);
                }

                return ['status' => $seen->status];
            }
            $receipt = DB::table('payment_event_receipts')->insertGetId($event + ['payload_digest' => $hash,
                'attempt_id' => $attempt?->id, 'provider_tx' => $doc['tx'], 'verified_at' => now('UTC'),
                'received_at' => now('UTC'), 'status' => 'verified', 'event_type' => $doc['operation'].'.'.$doc['status']]);
            $result = self::apply($market, $attempt, $doc, $money, $receipt);
            DB::table('payment_event_receipts')->where('id', $receipt)->update(['status' => $result['status'],
                'result_code' => $result['reason'] ?? null]);

            return $result;
        }, 3);
    }

    private static function apply(object $market, ?object $attempt, array $doc, array $money, int $receipt): array
    {
        if (! $attempt) {
            return MoneyBook::dispute($market, null, 'UNMAPPED_PAYMENT', [], ['merchant_order_no' => $doc['merchant_order_no']]);
        }
        $expected = LocalMoney::format($market, $attempt->amount_minor);
        $return = in_array($attempt->operation, ['refund', 'deposit_return'], true);
        if ($doc['operation'] !== $attempt->operation || $attempt->currency !== $market->currency
            || $attempt->exponent !== $market->exponent || Shape::digest($expected) !== Shape::digest($money)
            || $return !== ($doc['original_tx'] !== null)) {
            return MoneyBook::dispute($market, $attempt, 'PROVIDER_MISMATCH', $expected,
                ['operation' => $doc['operation'], 'amount' => $money, 'receipt' => $receipt]);
        }
        if ($return && RegionalModules::installed('intl.refunds')) {
            return RefundOrder::provider($market, $attempt, $doc, $receipt);
        }
        if ($return) {
            return MoneyBook::dispute($market, $attempt, 'UNMAPPED_REFUND', $expected, ['receipt' => $receipt]);
        }
        if ($doc['status'] === 'success') {
            return MoneyBook::credit($market, $attempt, $doc['tx'], $money, PartnerRules::date($doc['occurred_at']), null, $receipt);
        }
        if (in_array($attempt->status, ['confirmed', 'failed', 'expired', 'rejected'], true)) {
            if ($attempt->status === 'confirmed' && in_array($doc['status'], ['failed', 'expired'], true)) {
                return MoneyBook::dispute($market, $attempt, 'CONFLICTING_RESULT', ['status' => 'confirmed'], ['receipt' => $receipt]);
            }

            return ['status' => $attempt->status];
        }
        $result = $doc['status'] === 'pending' ? 'processing' : $doc['status'];
        DB::table('payment_attempts')->where('id', $attempt->id)->update(['status' => $result,
            'updated_at' => now('UTC'), 'version' => $attempt->version + 1]);

        return ['status' => $result];
    }
}
