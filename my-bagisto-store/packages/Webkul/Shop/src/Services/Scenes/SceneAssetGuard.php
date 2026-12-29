<?php

namespace Webkul\Shop\Services\Scenes;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** 两入口在同一事务内先锁实机档案，再当前读对方占用。未归还不能靠预定结束时间自动解锁。 */
class SceneAssetGuard
{
    public function forScene(int $bindingId): string
    {
        // 先取索引查找值，再与出库入口按同一 SN 索引加锁，复核当前读结果，避免主键与 SN 反向争锁。
        $serial = strtoupper((string) DB::table('device_binding')->where('id', $bindingId)->value('sn'));
        $matches = DB::table('device_binding')->where('sn', $serial)->lockForUpdate()->get();
        $binding = $matches->first();
        if (! preg_match('/^[A-Z0-9_.:-]{1,64}$/D', $serial) || $matches->count() !== 1
            || (int) $binding->id !== $bindingId || $binding->bind_status !== 'bound' || strtoupper($binding->sn) !== $serial) {
            throw new SceneWorkflowException('SCENE_ASSET_MANUAL', '无法唯一匹配在用机身编号，请转人工排期。', 409);
        }
        $busy = DB::table('merchant_order_devices')->whereNotNull('occupied_serial')
            ->where(fn ($q) => $q->where('binding_id', $bindingId)->orWhere('occupied_serial', $serial))
            ->lockForUpdate()->first();
        if ($busy) {
            throw new SceneWorkflowException('SCENE_ASSET_OCCUPIED', '普通租赁尚未验收入库或仍在维修，不能预留。', 409);
        }

        return $serial;
    }

    /** 普通租赁在出库时才首次选定实机。出库后归期不确定，对跨渠道已有承诺保守转人工。 */
    public function forShipment(?int $bindingId, int $productId): void
    {
        $resources = DB::table('scene_resources')->where('kind', 'robot');
        if (! $bindingId) {
            if ($resources->where('product_id', $productId)->lockForUpdate()->first()) {
                throw new RuntimeException('INVALID_STATE:同商品有场景资源，机身编号未绑定，须人工排期。', 409);
            }

            return;
        }
        $resource = $resources->where('binding_id', $bindingId)->lockForUpdate()->first();
        if (! $resource) {
            return;
        }
        $active = DB::table('scene_reservations as r')
            ->leftJoin('scene_order_links as l', 'l.quote_id', '=', 'r.quote_id')
            ->leftJoin('scene_projects as p', 'p.id', '=', 'l.project_id')
            ->where('r.resource_id', $resource->id)
            ->where(fn ($q) => $q->where(fn ($hold) => $hold->where('r.state', 'held')->where('r.hold_expires_at', '>', now('UTC')))
                ->orWhere(fn ($confirmed) => $confirmed->where('r.state', 'confirmed')
                    ->where(fn ($open) => $open->where('r.occupies_until', '>', now('UTC'))->orWhereNull('p.id')
                        ->orWhere(fn ($late) => $late->whereNull('r.returned_at')->where('p.returned', false)->where('p.state', '!=', 'cancelled')))))
            ->lockForUpdate()->first(['r.id']);
        if ($resource->state !== 'ready' || $active) {
            throw new RuntimeException('INVALID_STATE:场景资源已占用、未归还或不可用，请人工排期。', 409);
        }
    }
}
