<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Skills;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Product\Models\Product;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Deploy\KillSwitchService;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\SkillDelivery\SkillMarketService;

final class SkillPurchase
{
    public static function validate(object $market, int $owner, array $state): array
    {
        $plan = $state['plan'];
        $product = $state['listing']->product_id;
        Guard::check(SkillAccess::enabled($market, 'PC_SKILL_SALES_MARKETS') && RegionalModules::installed('pc.packages')
            && config('skill_delivery.checkout_enabled', true) && config('skill_delivery.default') === 'app'
            && $plan['quantity'] === 1 && $state['offer']->source_kind === 'service'
            && $state['offer']->sku_id === $product && ! app(KillSwitchService::class)->isBlockedFor($product, 'sale', true),
            409, 'LICENSE_REVIEW');
        // 订单仓储按渠道解析商品属性。缺少渠道值时可能回退到要管库存的默认值。
        $manage = DB::table('product_attribute_values as v')->join('attributes as a', 'a.id', '=', 'v.attribute_id')
            ->where(['v.product_id' => $product, 'a.code' => 'manage_stock', 'a.type' => 'boolean'])
            ->sharedLock()->get(['v.boolean_value', 'v.channel', 'v.locale', 'a.value_per_channel', 'a.value_per_locale']);
        $flag = $manage->first();
        $channel = DB::table('channels')->where('id', $market->channel_id)->sharedLock()->value('code');
        Guard::check($manage->count() === 1 && $flag->boolean_value !== null && (int) $flag->boolean_value === 0
            && is_string($channel) && $channel !== ''
            && $flag->channel === ($flag->value_per_channel ? $channel : null)
            && $flag->locale === ($flag->value_per_locale ? core()->getRequestedLocaleCodeInRequestedChannel() : null),
            409, 'PHYSICAL_ITEM');
        $item = Product::query()->whereKey($product)->sharedLock()->first();
        Guard::check($item && ! $item->getTypeInstance()->isComposite()
            && in_array($item->manage_stock, [false, 0, '0'], true), 409, 'PHYSICAL_ITEM');
        $version = SkillAccess::current($market, $product);
        $match = SkillAccess::match($market, $owner, $product, $plan['device_ref'], $version->id);
        $p = $match['p'];
        Guard::check($p['purchase'] && $p['download'] && $p['public_id'] === $state['product']['link']->public_ref
            && $p['area_ref'] === $plan['area_ref'] && $p['mode'] === $plan['mode']
            && ($plan['firmware'] ?? $match['claim']->firmware) === $match['claim']->firmware, 409, 'LICENSE_DENIED');
        $current = DB::table('skill_entitlements as e')->join('orders as o', 'o.id', '=', 'e.order_id')
            ->where(['e.customer_id' => $owner, 'e.product_id' => $product, 'e.device_id' => $match['device']->id,
                'e.skill_version_id' => $version->id])->whereNull('e.revoked_at')
            ->whereNotIn('e.status', ['revoked', 'expired'])->whereNotIn('o.status', ['canceled', 'closed'])
            ->where(fn ($q) => $q->whereNull('e.expires_at')->orWhere('e.expires_at', '>', now()))
            ->lockForUpdate()->first(['e.id']);
        Guard::check(! $current, 409, 'ALREADY_OWNED');
        if ($market->runtime_region === 'CN') {
            Guard::check(! app(SkillMarketService::class)->purchaseProblem([$product], $owner, 'skill'), 409, 'LICENSE_DENIED');
        }

        return ['version_id' => $version->id, 'product_id' => $product, 'device_id' => $match['device']->id,
            'claim_id' => $match['claim']->id, 'grant_id' => $match['grant']->id,
            'proof_hash' => Shape::digest([$match['claim']->proof_hash, Shape::digest($p)])];
    }

    public static function attach(object $market, object $context, object $line, array $skill): void
    {
        Guard::check($line->order_id === $context->order_id && (int) $line->qty_ordered === 1
            && $line->product_id === $skill['product_id'], 409, 'STATE_CONFLICT');
        $e = SkillEntitlement::query()->where('order_item_id', $line->id)->lockForUpdate()->first();
        Guard::check($e && $e->customer_id === $context->customer_id && $e->order_id === $line->order_id
            && $e->product_id === $line->product_id && $e->device_id === $skill['device_id'] && $e->delivery_channel === 'app'
            && $e->skill_version_id === $skill['version_id'] && ! $e->revoked_at && ! $e->isTrial(), 409, 'ENTITLEMENT_REQUIRED');
        DB::table('pc_skill_purchases')->insert(['ref' => (string) Str::uuid(), 'market_id' => $market->id,
            'context_id' => $context->id, 'order_item_id' => $line->id, 'entitlement_id' => $e->id, 'claim_id' => $skill['claim_id'],
            'grant_id' => $skill['grant_id'], 'proof_hash' => $skill['proof_hash'], 'created_at' => now('UTC')]);
        CustomerRecords::attach($market, $context->customer_id, 'entitlements', $e->id, $context->area_id);
    }
}
