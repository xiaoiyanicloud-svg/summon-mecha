<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class InternationalPayment
{
    public const OPEN = ['awaiting_transfer', 'submitted', 'recorded', 'pending', 'processing', 'unknown'];

    public static function decorate(object $market, object $order, object $ctx, object $contract, array $view): array
    {
        if (! RegionalModules::installed('intl.funds')) {
            return $view;
        }
        if (RegionalModules::installed('intl.delivery')) {
            $delivery = DB::table('market_fulfillments')->where(['market_id' => $market->id, 'context_id' => $ctx->id])->first();
            if ($delivery) {
                $view['fulfillment_state'] = $delivery->status;
                if (isset($view['lines'])) {
                    $view['shipment'] = ['carrier' => $delivery->carrier,
                        'tracking_no' => $delivery->tracking ? Crypt::decryptString($delivery->tracking) : null,
                        'schedule' => json_decode($delivery->schedule, true, 4, JSON_THROW_ON_ERROR)];
                }
            }
        }
        $attempt = self::active($order->id, false);
        $blocked = MoneyBook::blocked($order->id);
        $view['payment_state'] = $blocked ? 'reconciling' : (MoneyBook::confirmed($ctx) ? 'confirmed'
            : ($attempt ? 'reviewing' : 'unconfirmed'));
        if (! isset($view['lines'])) {
            return $view;
        }
        $view['payment_part'] = $order->status === 'pending_payment' ? 'deposit' : 'payment';
        $paid = MoneyBook::summary($order->id);
        $due = (int) $contract->terms['totals']['deposit_separate_minor'];
        if ($due > 0) {
            $deposit = ['amount' => LocalMoney::format($market, $due),
                'confirmed' => $paid['deposit'] > 0, 'returned' => $paid['deposit'] > 0 && $paid['deposit'] === -$paid['deposit_return']];
            // 保留原全额退押标记。仅计算已入账的押金分项，复核和在途申请不计为已退。
            $balance = $paid['deposit'] + $paid['deposit_return'] + $paid['deduction'];
            if ($paid['deposit'] === $due && $paid['deposit_return'] <= 0 && $paid['deduction'] <= 0 && $balance >= 0) {
                $deposit['settlement'] = [
                    'deducted' => LocalMoney::format($market, -$paid['deduction']),
                    'refunded' => LocalMoney::format($market, -$paid['deposit_return']),
                    'balance' => LocalMoney::format($market, $balance),
                    'state' => $blocked ? 'reconciling' : ($balance === 0 ? 'settled' : 'open'),
                ];
            } elseif ($paid['deposit'] || $paid['deposit_return'] || $paid['deduction']) {
                $deposit['settlement'] = ['state' => 'reconciling'];
            }
            $view['deposits'][] = $deposit;
        }
        if ($attempt) {
            $view['payment_attempt'] = $attempt->ref;
        } elseif (! $blocked && ! $view['cancel_request'] && in_array($order->status, ['pending', 'pending_payment'], true)) {
            foreach (array_keys($contract->methods) as $name) {
                try {
                    PaymentAccount::resolve($market, $contract, $name, true);
                    $view['payment_methods'][] = $name;
                } catch (Guard) {
                    continue;
                }
            }
            if (! empty($view['payment_methods'])) {
                $view['allowed_actions'][] = 'payment';
            }
        }

        return InternationalClaims::decorate($market, $order, $ctx, $view);
    }

    private static function active(int $id, bool $lock): ?object
    {
        return DB::table('payment_attempts')->where('order_id', $id)->whereIn('operation', ['bank', 'charge', 'bank_deposit', 'charge_deposit'])
            ->whereIn('status', self::OPEN)->orderByDesc('id')->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public static function run(Request $request, string $ref, array $input, string $action, ?string $attempt = null): array
    {
        $market = CustomerRecords::market($request);
        $customer = PcIdentity::current($request, true, true);
        Guard::check($market->runtime_region === 'INTL' && RegionalModules::installed('intl.funds'), 403, 'FEATURE_DISABLED');
        $owned = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'orders'), $market, 'orders', $ref, true);
        [$order, $ctx, $contract, $totals] = MoneyBook::order($market, $owned->id);
        $amount = LocalMoney::format($market, (int) $totals[$order->status === 'pending_payment'
            ? 'deposit_separate_minor' : 'order_due_minor']);
        if ($action === 'query') {
            Shape::valid(! $input && Shape::uuid($attempt));
        } else {
            $ack = PcIdentity::once($request, $customer, 'orders.payment.'.$action, [$ref, $input],
                static function () use ($action, $request, $ref, $market, $input, $order, $ctx, $contract, $amount) {
                    Guard::check(($input['version'] ?? null) === CustomerRecords::version($order)
                        && in_array($order->status, ['pending', 'pending_payment'], true), 409, 'VERSION_CONFLICT');
                    $active = self::active($order->id, true);
                    if ($action === 'notice') {
                        Guard::check($active && in_array($active->operation, ['bank', 'bank_deposit'], true) && $active->status === 'awaiting_transfer',
                            409, 'PAYMENT_UNAVAILABLE');

                        return self::notice($market, $request, $ref, $active, $contract, $input, $amount);
                    }
                    Shape::fields($input, ['version', 'method', 'return_key']);
                    Shape::valid($input['return_key'] === 'order' && is_string($input['method']));
                    Guard::check(! MoneyBook::blocked($order->id) && ! DB::table('pc_order_cancellations')
                        ->where('context_id', $ctx->id)->lockForUpdate()->first(), 409, 'STATE_CONFLICT');
                    if ($active) {
                        Guard::check($active->method === $input['method'], 409, 'PAYMENT_IN_PROGRESS');

                        return ['attempt_ref' => $active->ref];
                    }
                    $account = PaymentAccount::resolve($market, $contract, $input['method'], true);
                    $bank = $account->provider === 'bank';
                    Guard::check($bank || RegionalModules::installed('intl.gateway'), 409, 'PAYMENT_UNAVAILABLE');
                    $id = (string) Str::uuid();
                    $expiration = min(strtotime($account->valid_until.' UTC'), time() + 1800);
                    Guard::check((int) $amount['amount_minor'] > 0, 409, 'AMOUNT_MISMATCH');
                    $operation = ($bank ? 'bank' : 'charge').($order->status === 'pending_payment' ? '_deposit' : '');
                    $attemptId = DB::table('payment_attempts')->insertGetId(['ref' => $id, 'market_id' => $market->id,
                        'order_id' => $order->id, 'account_id' => $account->id, 'operation' => $operation,
                        'attempt_key' => PcIdentity::fingerprint($request->header('Idempotency-Key')),
                        'merchant_order_no' => 'I'.str_replace('-', '', $id), 'method' => $input['method'],
                        'amount_minor' => (int) $amount['amount_minor'], 'currency' => $market->currency, 'exponent' => $market->exponent,
                        'status' => $bank ? 'awaiting_transfer' : 'pending', 'expires_at' => gmdate('Y-m-d H:i:s', $expiration),
                        'created_at' => now('UTC'), 'updated_at' => now('UTC')]);

                    if (! $bank) {
                        GatewayWorker::enqueue($market, $account, $attemptId);
                    }

                    return ['attempt_ref' => $id];
                });
            if ($action === 'notice') {
                return $ack;
            }
            $attempt = $ack['attempt_ref'];
        }
        $row = DB::table('payment_attempts')->where(['market_id' => $market->id, 'ref' => $attempt,
            'order_id' => $order->id])->whereIn('operation', ['bank', 'charge', 'bank_deposit', 'charge_deposit'])->sharedLock()->first();
        Guard::check($row !== null, 404, 'NOT_FOUND');
        $amount = LocalMoney::format($market, (int) $totals[MoneyBook::chargeField($row->operation)]);
        Guard::check($row && $row->currency === $market->currency && $row->exponent === $market->exponent
            && (string) $row->amount_minor === $amount['amount_minor'], 404, 'NOT_FOUND');
        $status = match ($row->status) {
            'submitted', 'recorded' => 'reviewing', 'unknown' => 'reconciling', default => $row->status,
        };
        $next = null;
        $report = $row->status === 'awaiting_transfer';
        if (MoneyBook::blocked($order->id) || ($report && ($row->expires_at <= PartnerRules::now() || ! in_array($order->status, ['pending', 'pending_payment'], true)
            || DB::table('pc_order_cancellations')->where('context_id', $ctx->id)->exists()))) {
            $status = 'reconciling';
        } elseif ($report) {
            try {
                $account = PaymentAccount::resolve($market, $contract, 'corporate', true);
                $p = PaymentAccount::bound($market, $account);
                Guard::check($account->id === $row->account_id);
                $next = ['type' => 'transfer', 'order_ref' => $ref, 'account' => ['account_name' => $account->beneficiary,
                    'bank_name' => $p['bank_name'], 'account_no' => $p['account_no']]];
            } catch (Guard) {
                $status = 'reconciling';
            }
        }

        return ['attempt_ref' => $row->ref, 'amount' => $amount, 'status' => $status, 'state' => $status,
            'part' => str_ends_with($row->operation, '_deposit') ? 'deposit' : 'payment',
            'next_action' => $next, 'can_report' => $report && self::notices($market),
            'expires_at' => PartnerRules::iso($row->expires_at), 'updated_at' => PartnerRules::iso($row->updated_at)];
    }

    private static function notices(object $market): bool
    {
        return in_array($market->code, explode(',', (string) getenv('PC_BANK_NOTICE_MARKETS', true)), true);
    }

    private static function notice(object $market, Request $request, string $ref, object $attempt, object $contract,
        array $input, array $amount): array
    {
        Guard::check(self::notices($market), 403, 'FEATURE_DISABLED');
        Shape::valid(! array_diff(array_keys($input), ['version', 'payer_name', 'bank_reference', 'transferred_at', 'amount', 'proof_ref'])
            && is_string($input['payer_name'] ?? null) && trim($input['payer_name']) !== '' && mb_strlen($input['payer_name']) <= 120
            && is_string($input['bank_reference'] ?? null) && preg_match('/^[a-zA-Z0-9_.:\/-]{4,120}$/D', $input['bank_reference'])
            && PartnerRules::date($input['transferred_at'] ?? null) <= PartnerRules::now());
        Guard::check(LocalMoney::parse($market, $input['amount'] ?? null) === (int) $amount['amount_minor']
            && PaymentAccount::resolve($market, $contract, 'corporate', false)->id === $attempt->account_id, 422, 'AMOUNT_MISMATCH');
        if (isset($input['proof_ref'])) {
            PrivateProof::checked($request, $input['proof_ref'], 'corporate', $ref);
        }
        $digest = Shape::digest(['bank', strtoupper($input['bank_reference'])]);
        Guard::check(! DB::table('payment_attempts')->where(['account_id' => $attempt->account_id, 'bank_digest' => $digest])
            ->lockForUpdate()->first(), 409, 'REFERENCE_UNAVAILABLE');
        DB::table('payment_attempts')->where('id', $attempt->id)->update(['status' => 'submitted', 'bank_digest' => $digest,
            'proof' => Crypt::encryptString(Shape::encode($input)), 'updated_at' => now('UTC'), 'version' => $attempt->version + 1]);

        return ['notice_ref' => $attempt->ref, 'status' => 'submitted'];
    }
}
