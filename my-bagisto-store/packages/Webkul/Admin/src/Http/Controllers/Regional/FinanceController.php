<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\International\BankReview;
use Webkul\Shop\Services\Pc\International\LocalMoney;
use Webkul\Shop\Services\Pc\International\MarketContract;
use Webkul\Shop\Services\Pc\International\MoneyBook;
use Webkul\Shop\Services\Pc\International\PaymentAccount;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class FinanceController
{
    use RunsMarketDesk;

    private const MODULE = 'intl.funds';
    private const RESOURCE = 'international_funds';
    private const READ_MARKETS = 'PC_FINANCE_MARKETS';
    private const WRITE_MARKETS = 'PC_FINANCE_REVIEW_MARKETS';
    private const READ_ACTION = 'finance.read';

    private function rows(Request $request, string $table): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static function ($actor, $market, $input) use ($request, $table) {
            Guard::check($market->runtime_region === 'INTL');
            Shape::valid(! array_diff(array_keys($input), ['status', 'cursor', 'limit', 'ref']));
            $q = DB::table($table)->where('market_id', $market->id);
            $accounts = $table === 'market_payment_accounts';
            if (isset($input['status'])) {
                Shape::valid(is_string($input['status']) && preg_match('/^[a-z_]{2,30}$/D', $input['status']));
                $q->where($accounts ? 'state' : 'status', $input['status']);
            }
            if (isset($input['ref'])) {
                Shape::valid(Shape::uuid($input['ref']));
                $q->where($accounts ? 'account_ref' : 'ref', $input['ref']);
            }

            return CustomerRecords::page($request, $q, $table.'.'.$actor->fingerprint(), $input,
                static function ($r) use ($market, $accounts, $table, $actor) {
                    $out = ['ref' => $accounts ? $r->account_ref : $r->ref, 'version' => $r->version,
                        'created_at' => $r->created_at, 'status' => $accounts ? $r->state : $r->status];
                    if ($accounts) {
                        return $out + ['provider' => $r->provider, 'beneficiary' => $r->beneficiary,
                            'legal_ref' => $r->legal_ref, 'approval_ref' => $r->approval_ref,
                            'methods' => json_decode($r->methods, true), 'valid_until' => $r->valid_until,
                            'can_review' => $actor->adminId !== $r->recorded_by];
                    }
                    if ($r->order_id) {
                        $order = DB::table('orders')->where(['id' => $r->order_id, 'channel_id' => $market->channel_id])->first();
                        Guard::check($order !== null, 404, 'NOT_FOUND');
                        $out['display_no'] = $order->increment_id;
                        $out['order_ref'] = CustomerRecords::ref($market, 'orders', $order->id);
                    }
                    if ($table === 'reconciliation_cases') {
                        return $out + ['reason' => $r->reason, 'expected' => json_decode($r->expected, true),
                            'observed' => json_decode($r->observed, true), 'assigned' => (bool) $r->owner_id];
                    }
                    $context = DB::table('pc_order_contexts')->where(['market_id' => $market->id, 'order_id' => $r->order_id])->sole();
                    $contract = MarketContract::read($context);
                    $account = DB::table('market_payment_accounts')->where(['market_id' => $market->id, 'id' => $r->account_id])->sole();
                    if (in_array($r->operation, ['bank', 'bank_deposit'], true) && $r->proof) {
                        $data = json_decode(Crypt::decryptString($r->proof), true, 8, JSON_THROW_ON_ERROR);
                        $out['reference_tail'] = '••••'.substr($data['bank_reference'], -4);
                        $out['transferred_at'] = $data['transferred_at'];
                        $out['proof_ref'] = $data['proof_ref'] ?? null;
                    }

                    if (\Webkul\Shop\Services\Region\RegionalModules::installed('intl.refunds')
                        && $r->status === 'confirmed' && ! $r->original_id) {
                        $source = DB::table('regional_money_entries')->where('attempt_id', $r->id)
                            ->whereIn('kind', ['deposit', 'payment'])->first();
                        if ($source) {
                            $returned = DB::table('regional_money_entries')->where('original_entry_id', $source->id)->sum('signed_minor');
                            $held = DB::table('pc_refund_allocations')->where(['source_id' => $source->id, 'status' => 'held'])->sum('amount_minor');
                            $out['remaining'] = LocalMoney::format($market, $source->signed_minor + (int) $returned - (int) $held);
                        }
                    }

                    return $out + ['contract_ref' => $contract->ref, 'account_ref' => $account->account_ref,
                        'beneficiary' => $account->beneficiary, 'operation' => $r->operation, 'method' => $r->method,
                        'can_review' => $actor->adminId !== $r->recorded_by, 'amount' => LocalMoney::format($market, $r->amount_minor),
                        'totals' => $contract->terms['totals'], 'ledger' => MoneyBook::summary($r->order_id),
                        'merchant_order_no' => $r->merchant_order_no];
                }, $actor->installation->region);
        });
    }

    public function accounts(Request $request): JsonResponse
    {
        return $this->rows($request, 'market_payment_accounts');
    }

    public function payments(Request $request): JsonResponse
    {
        return $this->rows($request, 'payment_attempts');
    }

    public function reconciliation(Request $request): JsonResponse
    {
        return $this->rows($request, 'reconciliation_cases');
    }

    public function enroll(Request $request): JsonResponse
    {
        return $this->modify($request, 'finance.account.record', null, static fn ($a, $m, $i) =>
            PaymentAccount::manage($a, $m, null, $i), 'POST', 201, 'PC_ACCOUNT_ENROLL_MARKETS');
    }

    public function confirm(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'finance.account.review', $ref, static fn ($a, $m, $i) =>
            PaymentAccount::manage($a, $m, $ref, $i), 'POST', 200, 'PC_ACCOUNT_ENROLL_MARKETS');
    }

    public function record(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'finance.record', $ref, static fn ($a, $m, $i) =>
            BankReview::decide($a, $m, $ref, $i, true));
    }

    public function review(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'finance.review', $ref, static fn ($a, $m, $i) =>
            BankReview::decide($a, $m, $ref, $i, false));
    }

    public function resolve(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'finance.resolve', $ref, static fn ($a, $m, $i) =>
            MoneyBook::resolve($a, $m, $ref, $i));
    }
}
