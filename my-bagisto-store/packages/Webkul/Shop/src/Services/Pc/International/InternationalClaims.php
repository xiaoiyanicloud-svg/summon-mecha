<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Models\AfterSale;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class InternationalClaims
{
    public static function allowance(object $market, object $context, string $lineRef): array
    {
        $line = CustomerRecords::locate(DB::table('order_items')->where('order_id', $context->order_id)->whereNull('parent_id'),
            $market, 'order_items', $lineRef);
        $snap = DB::table('pc_order_line_snapshots')->where(['context_id' => $context->id, 'order_item_id' => $line->id])->sole();
        $prior = DB::table('after_sale')->where(['order_id' => $context->order_id, 'order_item_id' => $line->id])
            ->whereNotIn('status', ['rejected', 'cancelled'])->sharedLock()->get();
        $used = (int) $prior->sum('affected_qty');
        $available = max(0, $snap->quantity - $used - (int) $line->qty_canceled);
        if ($prior->contains(fn ($case) => $case->status !== AfterSale::STATUS_REFUNDED)) {
            $available = 0;
        }

        return [$line, $snap, $used, $available];
    }

    public static function decorate(object $market, object $order, object $ctx, array $view): array
    {
        if (! isset($view['lines']) || ! RegionalModules::installed('intl.refunds')) {
            return $view;
        }
        $available = self::enabled($market) && MoneyBook::summary($order->id)['payment'] > 0;
        foreach ($view['lines'] as &$line) {
            $remaining = $available ? self::allowance($market, $ctx, $line['line_ref'])[3] : 0;
            $line['claimable'] = $remaining;
            $line['claim_types'] = $remaining ? ($ctx->flow === 'skills' ? ['refund'] : [
                $line['shipped'] ? 'return_refund' : 'refund', 'repair', 'complaint']) : [];
        }
        unset($line);
        $view['after_sales'] = DB::table('after_sale')->where(['order_id' => $order->id, 'customer_id' => $order->customer_id])
            ->orderByDesc('id')->get()->map(static fn ($case) => self::summary($market, $case))->all();

        return $view;
    }

    private static function enabled(object $market): bool
    {
        return $market->runtime_region === 'INTL' && RegionalModules::installed('intl.refunds')
            && in_array($market->code, explode(',', (string) getenv('PC_INTL_CLAIM_MARKETS', true)), true);
    }

    public static function claim(Request $request, string $ref, array $input): array
    {
        $market = CustomerRecords::market($request);
        $customer = PcIdentity::current($request, true, true);
        $order = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'orders'), $market, 'orders', $ref, true);
        Shape::valid(! array_diff(array_keys($input), ['version', 'line_ref', 'type', 'quantity', 'reason', 'evidence_refs'])
            && Shape::uuid($input['line_ref'] ?? null) && is_int($input['quantity'] ?? null) && $input['quantity'] > 0
            && is_string($input['reason'] ?? null) && mb_strlen(trim($input['reason'])) >= 4 && mb_strlen($input['reason']) <= 1900);

        return PcIdentity::once($request, $customer, 'orders.after_sale', [$ref, $input],
            static function () use ($request, $market, $order, $customer, $input, $ref) {
                Guard::check(self::enabled($market) && CustomerRecords::version($order) === ($input['version'] ?? null)
                    && MoneyBook::summary($order->id)['payment'] > 0, 409, 'STATE_CONFLICT');
                [, $ctx] = MoneyBook::order($market, $order->id);
                [$line, $snap, $offset, $limit] = self::allowance($market, $ctx, $input['line_ref']);
                $qty = $input['quantity'];
                Guard::check($qty <= $limit && in_array($input['type'] ?? '', [
                    $line->qty_shipped ? 'return_refund' : 'refund', 'repair', 'complaint'], true), 409, 'QUANTITY_EXCEEDED');
                $evidence = $input['evidence_refs'] ?? [];
                Shape::valid(is_array($evidence) && array_is_list($evidence) && count($evidence) <= 10);
                foreach ($evidence as $proof) {
                    PrivateProof::checked($request, $proof, 'after_sale', $ref);
                }
                Shape::valid(count(array_unique($evidence)) === count($evidence));
                $money = json_decode($snap->amounts, true, 8, JSON_THROW_ON_ERROR);
                $amount = LocalMoney::share((int) $money['order_due_minor'], $snap->quantity, $offset, $qty);
                $basis = $ctx->flow === 'rent' ? 'rental_sla' : 'physical_warranty';
                $entitlement = null;
                if ($ctx->flow === 'skills') {
                    Guard::check($input['type'] === 'refund' && $qty === 1, 409, 'STATE_CONFLICT');
                    $entitlement = \Webkul\Shop\Models\SkillEntitlement::query()
                        ->where(['customer_id' => $customer->id, 'order_id' => $order->id, 'order_item_id' => $line->id])
                        ->lockForUpdate()->sole();
                    $policy = \Webkul\Shop\Services\SkillDelivery\AfterSaleService::policyFor($entitlement);
                    Guard::check($policy['ok'] === true, 409, 'REFUND_REVIEW');
                    $basis = $policy['policy_basis'];
                }
                $case = AfterSale::query()->create(['order_id' => $order->id, 'customer_id' => $customer->id,
                    'target_domain' => AfterSale::DOMAIN_ORDER, 'order_item_id' => $line->id, 'affected_qty' => $qty,
                    'reason_category' => $input['type'], 'type' => $input['type'], 'detail' => $input['reason'],
                    'policy_basis' => $basis, 'entitlement_id' => $entitlement?->id, 'status' => AfterSale::STATUS_REVIEWING]);
                DB::table('pc_after_sale_claims')->insert(['market_id' => $market->id, 'order_id' => $order->id,
                    'order_item_id' => $line->id, 'after_sale_id' => $case->id, 'quantity' => $qty, 'max_minor' => $amount,
                    'evidence_refs' => Shape::encode($evidence), 'created_at' => now('UTC')]);
                CustomerRecords::attach($market, $customer->id, 'after_sales', $case->id);

                return ['ticket_ref' => CustomerRecords::ref($market, 'after_sales', $case->id), 'status' => $case->status,
                    'allowed_actions' => ['check_status']];
            });
    }

    private static function summary(object $market, object $case): array
    {
        $alloc = DB::table('pc_refund_allocations')->where('after_sale_id', $case->id)->orderByDesc('id')->get();
        $paid = (int) $alloc->where('status', 'confirmed')->sum('amount_minor');
        $status = $paid ? 'refunded' : match ($alloc->first()?->status) {
            'held' => 'pending', 'failed' => 'failed', default => 'none',
        };

        return ['ticket_ref' => CustomerRecords::ref($market, 'after_sales', $case->id),
            'order_ref' => CustomerRecords::ref($market, 'orders', $case->order_id),
            'type' => $case->type, 'quantity' => $case->affected_qty, 'status' => $case->status, 'domain' => 'order',
            'refund_state' => $status, 'refunded' => LocalMoney::format($market, $paid), 'allowed_actions' => ['check_status']];
    }

    public static function readCase(Request $request, string $ref, array $input): array
    {
        Shape::valid(! $input);
        $market = CustomerRecords::market($request);
        $customer = PcIdentity::current($request);
        Guard::check($market->runtime_region === 'INTL' && RegionalModules::installed('intl.refunds'), 404, 'NOT_FOUND');
        $case = CustomerRecords::locate(CustomerRecords::owned($market, $customer->id, 'after_sales'), $market, 'after_sales', $ref);
        Guard::check(CustomerRecords::owned($market, $customer->id, 'orders')->where('id', $case->order_id)->exists(),
            404, 'NOT_FOUND');

        return self::summary($market, $case);
    }

    public static function decide(\Webkul\Admin\Services\Regional\AdminAccess $actor, object $market, string $ref, array $input): array
    {
        Shape::fields($input, ['version', 'decision', 'reason', 'evidence_ref']);
        Shape::valid(in_array($input['decision'], ['approve', 'reject'], true));
        $query = DB::table('after_sale')->whereIn('id', DB::table('pc_after_sale_claims')
            ->where('market_id', $market->id)->select('after_sale_id'));
        $case = CustomerRecords::locate(clone $query, $market, 'after_sales', $ref);
        [, $ctx] = MoneyBook::order($market, $case->order_id);
        $case = $query->where('id', $case->id)->lockForUpdate()->sole();
        Guard::check($case->status === 'reviewing' && $input['version'] === CustomerRecords::version($case), 409, 'VERSION_CONFLICT');
        $approved = $input['decision'] === 'approve';
        if ($approved && $ctx->flow === 'skills') {
            $proof = json_decode((string) getenv('PC_FINANCE_EVIDENCE', true), true, 10)[$market->code][$input['evidence_ref']] ?? null;
            Guard::check($case->entitlement_id && ($proof['region'] ?? '') === 'INTL' && ($proof['ticket_ref'] ?? '') === $ref
                && ($proof['result'] ?? '') === 'skill_refund_reviewed', 409, 'INSPECTION_REQUIRED');
        }
        if ($approved && $case->type === 'return_refund') {
            $proof = json_decode((string) getenv('PC_FINANCE_EVIDENCE', true), true, 10)[$market->code][$input['evidence_ref']] ?? null;
            Guard::check(($proof['region'] ?? '') === 'INTL' && ($proof['ticket_ref'] ?? null) === $ref
                && ($proof['result'] ?? null) === 'return_inspected', 409, 'INSPECTION_REQUIRED');
        }
        PaymentAccount::audit($actor, $market, $ref, 'claim.'.$input['decision'], $input);
        $status = $approved ? 'approved' : 'rejected';
        DB::table('after_sale')->where('id', $case->id)->update(['status' => $status, 'reviewer_id' => $actor->adminId,
            'reviewed_at' => now('UTC'), 'review_note' => mb_substr($input['reason'], 0, 180), 'updated_at' => now('UTC')]);

        return ['ref' => $ref, 'status' => $status];
    }

    public static function queue(Request $request, object $actor, object $market, array $input): array
    {
        Shape::valid(! array_diff(array_keys($input), ['status', 'cursor', 'limit']));
        $q = DB::table('after_sale')->whereIn('id', DB::table('pc_after_sale_claims')
            ->where('market_id', $market->id)->select('after_sale_id'));
        if (isset($input['status'])) {
            Shape::valid(is_string($input['status']));
            $q->where('status', $input['status']);
        }

        return CustomerRecords::page($request, $q, 'refunds.claims.'.$actor->fingerprint(), $input, static function ($case) use ($market) {
            $line = DB::table('pc_after_sale_claims')->where(['market_id' => $market->id, 'after_sale_id' => $case->id])->sole();

            return self::summary($market, $case) + ['ref' => CustomerRecords::ref($market, 'after_sales', $case->id),
                'version' => CustomerRecords::version($case), 'detail' => $case->detail,
                'evidence_refs' => json_decode($line->evidence_refs, true), 'max_amount' => LocalMoney::format($market, $line->max_minor),
                'line_ref' => CustomerRecords::ref($market, 'order_items', $line->order_item_id)];
        }, 'INTL');
    }
}
