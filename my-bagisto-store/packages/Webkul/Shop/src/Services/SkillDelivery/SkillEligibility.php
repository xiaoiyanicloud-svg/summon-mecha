<?php

namespace Webkul\Shop\Services\SkillDelivery;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Models\Device;
use Webkul\Shop\Models\DeviceBinding;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Merchant\OrderFunds;
use Webkul\Shop\Services\Scenes\SceneSkillOrderGate;

final class SkillEligibility
{
    public function funded(SkillEntitlement $e): bool
    {
        if ($e->isTrial()) {
            return ! $e->order_id && ! $e->order_item_id && $e->delivery_channel === 'agent'
                && $e->device_id && $e->skill_version_id && $e->expires_at && $e->granted_at
                && $e->expires_at->lte($e->granted_at->copy()->addMinutes(SkillEntitlement::TRIAL_MINUTES))
                && $e->isUsable();
        }

        $order = $e->order;
        $item = $e->orderItem;
        if (! $order || ! $item || ! $e->customer_id || (int) $e->customer_id !== (int) $order->customer_id
            || (int) $item->order_id !== (int) $order->id || (int) $item->product_id !== (int) $e->product_id
            || $item->qty_refunded > 0 || $item->qty_canceled > 0 || $order->grand_total_refunded > 0) {
            return false;
        }
        if (($item->additional['scene']['protocol'] ?? null) === 'scene-sc3-v1') {
            return app(SceneSkillOrderGate::class)->allows($order);
        }
        if (! in_array($order->status, ['processing', 'completed'], true)
            || DB::table('refund_items')->where('order_item_id', $item->id)->exists()) {
            return false;
        }

        return $order->grand_total !== null && (float) $order->grand_total === 0.0
            ? $item->total !== null && (float) $item->total === 0.0 && (float) $item->price === 0.0
            : OrderFunds::paid($order);
    }

    // A self-registered device is sufficient for manual reporting only.
    public function device(SkillEntitlement $e, ?string $did, bool $current): bool
    {
        $device = Device::whereKey($e->device_id)->where('customer_id', $e->customer_id)
            ->where('bind_status', Device::STATUS_BOUND)->when($current, fn ($q) => $q->lockForUpdate())->first();
        if (! $device || ! $e->customer_id) {
            return false;
        }
        $meta = (array) $e->meta;
        if (! $device->binding_id) {
            return $did === null && empty($meta['bound_did']) && empty($meta['installed_did']);
        }
        $binding = DeviceBinding::whereKey($device->binding_id)->where('bind_status', 'bound')
            ->where('devices_id', $device->id)->where('owner_customer_id', $e->customer_id)
            ->when($current, fn ($q) => $q->lockForUpdate())->first();

        return $binding && $binding->did && ($did === null || $did === $binding->did)
            && ($meta['bound_did'] ?? $binding->did) === $binding->did
            && ($meta['installed_did'] ?? $binding->did) === $binding->did
            && ($meta['bound_at'] ?? $binding->getRawOriginal('bound_at')) === $binding->getRawOriginal('bound_at');
    }
}
