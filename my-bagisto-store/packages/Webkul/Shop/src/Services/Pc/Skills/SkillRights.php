<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Skills;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Deploy\KillSwitchService;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\International\MoneyBook;
use Webkul\Shop\Services\Pc\Orders\OrderLedger;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\SkillDelivery\RiskDisclosureService;
use Webkul\Shop\Services\SkillDelivery\SkillEligibility;

final class SkillRights
{
    public static function entitlement(object $market, int $owner, string $ref): array
    {
        Guard::check(SkillAccess::enabled($market) && RegionalModules::installed('pc.packages'), 404, 'NOT_FOUND');
        $row = CustomerRecords::locate(CustomerRecords::owned($market, $owner, 'entitlements'),
            $market, 'entitlements', $ref, true);
        $e = SkillEntitlement::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();

        return [$e, CustomerRecords::version($row)];
    }

    public static function funded(object $market, SkillEntitlement $e): void
    {
        Guard::check($e->order_id && $e->order_item_id && $e->customer_id && $e->skill_version_id
            && $e->isUsable() && ! $e->isTrial() && $e->delivery_channel === 'app', 409, 'ENTITLEMENT_UNAVAILABLE');
        $order = DB::table('orders')->where(['id' => $e->order_id, 'customer_id' => $e->customer_id,
            'channel_id' => $market->channel_id, 'order_currency_code' => $market->currency])->lockForUpdate()->first();
        $line = DB::table('order_items')->where(['order_id' => $e->order_id, 'id' => $e->order_item_id,
            'product_id' => $e->product_id])->lockForUpdate()->first();
        Guard::check($order && $line && $order->order_type === 'skill' && ! in_array($order->status, ['canceled', 'closed'], true)
            && (int) $line->qty_ordered === 1 && ! $line->qty_refunded && ! $line->qty_canceled
            && ! ($order->grand_total_refunded > 0) && ! DB::table('refund_items')->where('order_item_id', $line->id)
                ->sharedLock()->first(['id']) && ! DB::table('after_sale')->where('order_id', $order->id)
                ->where(fn ($q) => $q->where('order_item_id', $line->id)->orWhereNull('order_item_id'))
                ->whereNotIn('status', ['rejected', 'cancelled'])->sharedLock()->first(['id']), 409, 'REFUND_REVIEW');
        $ctx = OrderLedger::find($market, $order, true);
        if ($market->runtime_region === 'INTL' && $ctx?->source === 'pc.intl') {
            Guard::check(RegionalModules::installed('intl.funds') && in_array($order->status, ['processing', 'completed'], true)
                && MoneyBook::confirmed($ctx) && MoneyBook::summary($order->id)['refund'] === 0, 409, 'PAYMENT_UNVERIFIED');
        } else {
            Guard::check(($market->runtime_region === 'CN' || $ctx?->source === 'pc.scene')
                && app(SkillEligibility::class)->funded($e), 409, 'PAYMENT_UNVERIFIED');
        }
        Guard::check(RegionalModules::installed('pc.skill_safety') && ! DB::table('pc_skill_suspensions')
            ->where(['market_id' => $market->id, 'entitlement_id' => $e->id])->lockForUpdate()->first(['id']),
            409, 'ENTITLEMENT_UNAVAILABLE');
        if (! ($order->grand_total > 0 && $line->total > 0)) {
            SkillRecovery::free($market, $e, $order, $line);
        }
    }

    public static function inspect(object $market, int $owner, SkillEntitlement $e, string $device, bool $file = false): array
    {
        self::funded($market, $e);
        $match = SkillAccess::match($market, $owner, $e->product_id, $device, $e->skill_version_id, $file);
        $claim = $match['claim'];
        $grant = $match['grant'];
        Guard::check($e->customer_id === $owner && (! $e->device_id || $e->device_id === $claim->device_id)
            && $match['p']['download'] && ! app(KillSwitchService::class)->isBlockedFor($e->product_id, 'download', true)
            && (! $e->device_id || app(SkillEligibility::class)->device($e, $match['binding']->did, true)),
            409, 'DELIVERY_BLOCKED');
        $ctx = DB::table('pc_order_contexts')->where(['market_id' => $market->id, 'order_id' => $e->order_id])->sharedLock()->first();
        if ($ctx && $ctx->source !== 'pc.scene') {
            $purchase = DB::table('pc_skill_purchases')->where(['context_id' => $ctx->id, 'entitlement_id' => $e->id,
                'order_item_id' => $e->order_item_id, 'market_id' => $market->id])->sharedLock()->first();
            Guard::check($purchase && $purchase->claim_id === $claim->id && $purchase->grant_id === $grant->id
                && $purchase->proof_hash === Shape::digest([$claim->proof_hash, Shape::digest($match['p'])]), 409, 'LICENSE_REVIEW');
        }
        $area = PartnerRules::area($market->id, $match['p']['area_ref'], $match['p']['mode']);
        Guard::check((! $ctx || $ctx->area_id === $area->id) && $area->status === 'published'
            && ($area->valid_to === null || $area->valid_to > PartnerRules::now()), 409, 'SERVICE_AREA_REQUIRED');
        $risk = app(RiskDisclosureService::class)->profile($e->product_id);
        Guard::check($risk && $risk['risk_level'] && $risk['skill_version_id'] === $e->skill_version_id,
            409, 'RISK_PROFILE_REQUIRED');
        $instructions = $match['p']['manual'] ?? [];
        foreach (['zh', 'en', 'ja'] as $lang) {
            Guard::check(is_string($instructions[$lang] ?? null) && trim($instructions[$lang]) !== '', 409, 'MANUAL_REQUIRED');
        }
        $digest = Shape::digest([$risk['disclosure_hash'], $claim->proof_hash, Shape::digest($match['p']), $grant->asset_digest]);

        return $match + compact('risk', 'digest', 'instructions');
    }

    public static function details(object $market, int $owner, string $ref, array $input, string $locale): array
    {
        Shape::valid(! array_diff(array_keys($input), ['device_ref']) && (! isset($input['device_ref']) || Shape::uuid($input['device_ref'])));
        [$e, $version] = self::entitlement($market, $owner, $ref);
        $device = $input['device_ref'] ?? ($e->device_id ? CustomerRecords::ref($market, 'devices', $e->device_id) : null);
        $result = ['ref' => $ref, 'version' => $version, 'status' => $e->status, 'device_ref' => $device,
            'expires_at' => $e->expires_at?->toIso8601String(), 'region' => $market->runtime_region, 'market' => $market->code,
            'allowed_actions' => [], 'delivery_channel' => $e->delivery_channel];
        $last = DB::table('pc_skill_deliveries')->where(['market_id' => $market->id, 'entitlement_id' => $e->id])
            ->orderByDesc('id')->first();
        if ($last) {
            $status = $last->status === 'issued' && $last->expires_at <= PartnerRules::now() ? 'expired' : $last->status;
            $result['last_delivery'] = ['delivery_ref' => $last->ref, 'status' => $status, 'served_at' => PartnerRules::iso($last->served_at),
                'customer_report' => DB::table('pc_installation_reports')->where('delivery_id', $last->id)->value('result')];
        }
        $result += SkillRecovery::history($market, $e);
        if (! $device) {
            return $result + ['reason' => 'DEVICE_REQUIRED'];
        }
        try {
            $match = self::inspect($market, $owner, $e, $device);
            $risk = $match['risk'];
            unset($risk['product_id'], $risk['skill_version_id']);
            if (SkillAccess::enabled($market, 'PC_SKILL_DELIVERY_MARKETS')) {
                $result['allowed_actions'][] = 'acknowledge';
            }

            return $result + ['model' => $match['claim']->model_key, 'firmware' => $match['claim']->firmware,
                'skill_version' => $match['version']->version, 'asset_ref' => $match['asset']->asset_ref,
                'manual' => $match['instructions'][$locale], 'license_until' => PartnerRules::iso($match['grant']->valid_to),
                'disclosure' => $risk, 'digest' => $match['digest']];
        } catch (Guard $e) {
            return $result + ['reason' => $e->status === 404 ? 'DEVICE_UNAVAILABLE' : $e->reason];
        }
    }
}
