<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class GatewayWorker
{
    public static function enqueue(object $market, object $account, int $id, ?string $original = null): void
    {
        Guard::check(DB::transactionLevel() > 0 && RegionalModules::installed('intl.gateway'), 409, 'GATEWAY_DISABLED');
        $a = DB::table('payment_attempts')->where(['id' => $id, 'account_id' => $account->id,
            'market_id' => $market->id])->lockForUpdate()->sole();
        $config = PaymentAccount::bound($market, $account);
        $payload = ['account' => $account->account_ref, 'merchant' => $config['merchant'], 'region' => 'INTL',
            'market' => $market->code, 'method' => $a->method, 'operation' => $a->operation,
            'merchant_order_no' => $a->merchant_order_no, 'original_tx' => $original,
            'amount' => LocalMoney::format($market, (int) $a->amount_minor), 'expires_at' => PartnerRules::iso($a->expires_at)];
        DB::table('pc_gateway_dispatches')->insert(['attempt_id' => $id, 'market_id' => $market->id,
            'operation' => $original === null ? 'create' : 'refund', 'status' => 'ready', 'payload' => Shape::encode($payload),
            'digest' => Shape::digest($payload), 'next_at' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    public static function work(): array
    {
        $runtime = app(RegionRuntime::class);
        Guard::check($runtime->role === 'worker' && $runtime->region === 'INTL'
            && RegionalModules::installed('intl.gateway') && class_exists(GatewayInbox::class), 403, 'FEATURE_DISABLED');
        $job = DB::transaction(static function () use ($runtime) {
            $row = DB::table('pc_gateway_dispatches')->whereIn('status', ['ready', 'query', 'leased'])
                ->where('next_at', '<=', PartnerRules::now())->where(fn ($q) => $q->whereNull('lease_until')
                    ->orWhere('lease_until', '<=', PartnerRules::now()))->orderBy('next_at')->orderBy('id')->first();
            if (! $row) {
                return null;
            }
            $market = PartnerRules::market($runtime, DB::table('business_markets')->where('id', $row->market_id)->value('code'));
            $id = DB::table('payment_attempts')->where('id', $row->attempt_id)->value('order_id');
            [$order, $ctx, $contract] = MoneyBook::order($market, $id);
            $a = DB::table('payment_attempts')->where('id', $row->attempt_id)->lockForUpdate()->sole();
            $q = DB::table('pc_gateway_dispatches')->where('id', $row->id);
            $fresh = (clone $q)->lockForUpdate()->first();
            if ($fresh->status === 'done' || $fresh->next_at > PartnerRules::now()
                || ($fresh->lease_until && $fresh->lease_until > PartnerRules::now())) {
                return null;
            }
            if (in_array($a->status, ['confirmed', 'failed', 'rejected', 'expired'], true)) {
                $q->update(['status' => 'done', 'updated_at' => now('UTC')]);

                return null;
            }
            $operation = $fresh->tries > 0 ? 'query' : $fresh->operation;
            $send = $operation === 'create';
            $account = PaymentAccount::resolve($market, $contract, $a->method, false);
            $payload = json_decode($fresh->payload, true, 8, JSON_THROW_ON_ERROR);
            Guard::check($account->id === $a->account_id && $account->account_ref === $payload['account']
                && $a->merchant_order_no === $payload['merchant_order_no'] && $a->amount_minor === LocalMoney::parse($market, $payload['amount'])
                && $a->operation === $payload['operation'] && hash_equals($fresh->digest, Shape::digest($payload)), 409, 'GATEWAY_MISMATCH');
            if ($send && (! GatewayTransport::enabled($market, $account) || ! $account->accept_new
                || ! PaymentAccount::open($market, $account) || $account->valid_until <= PartnerRules::now()
                || $a->expires_at <= PartnerRules::now() || MoneyBook::blocked($order->id)
                || ! in_array($order->status, ['pending', 'pending_payment'], true)
                || DB::table('pc_order_cancellations')->where('context_id', $ctx->id)->lockForUpdate()->first())) {
                $q->update(['status' => 'done', 'last_error' => 'START_DISABLED', 'updated_at' => now('UTC')]);
                DB::table('payment_attempts')->where('id', $a->id)->update(['status' => 'failed',
                    'version' => $a->version + 1, 'updated_at' => now('UTC')]);

                return null;
            }
            GatewayTransport::key($market, $account);
            $lease = (string) Str::uuid();
            $q->update(['lease_ref' => $lease, 'lease_until' => now('UTC')->addSeconds(45), 'tries' => $fresh->tries + 1,
                'status' => 'leased', 'updated_at' => now('UTC')]);
            DB::table('payment_attempts')->where('id', $a->id)->update(['status' => 'processing',
                'version' => $a->version + 1, 'updated_at' => now('UTC')]);

            return compact('lease', 'market', 'account', 'payload', 'operation', 'a');
        }, 3);
        if (! $job) {
            return ['status' => 'idle'];
        }

        try {
            [$raw, $headers] = GatewayTransport::exchange($job['market'], $job['account'], $job['payload'], $job['operation']);
            $response = GatewayInbox::accept($job['account']->provider, $job['account']->account_ref, $raw, $headers,
                'response', $job['a']->merchant_order_no);
        } catch (\Throwable) {
            $response = ['status' => 'unknown'];
        }

        return DB::transaction(static function () use ($job, $response) {
            $a = DB::table('payment_attempts')->where('id', $job['a']->id)->lockForUpdate()->sole();
            $q = DB::table('pc_gateway_dispatches')->where(['attempt_id' => $a->id, 'lease_ref' => $job['lease']]);
            $row = (clone $q)->lockForUpdate()->first();
            if (! $row) {
                return ['status' => 'superseded'];
            }
            $done = in_array($a->status, ['confirmed', 'failed', 'rejected', 'expired'], true);
            $unknown = $response['status'] === 'unknown';
            if (! $done && $unknown) {
                DB::table('payment_attempts')->where('id', $a->id)->update(['status' => 'unknown',
                    'version' => $a->version + 1, 'updated_at' => now('UTC')]);
            }
            $q->update(['status' => $done ? 'done' : 'query', 'next_at' => now('UTC')->addSeconds(min(300, 2 ** min(9, $row->tries))),
                'lease_ref' => null, 'lease_until' => null, 'last_error' => $unknown ? 'GATEWAY_UNKNOWN' : null,
                'updated_at' => now('UTC')]);

            return ['status' => $done ? $a->status : ($unknown ? 'unknown' : 'query')];
        }, 3);
    }
}
