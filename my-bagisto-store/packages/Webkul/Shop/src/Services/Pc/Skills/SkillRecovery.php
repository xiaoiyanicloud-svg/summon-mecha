<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Skills;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Deploy\KillSwitchService;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\SkillDelivery\AppChannel;

/** 保留原订单行和许可。失效时只收紧权限，不创建新权益或代发安装指令。 */
final class SkillRecovery
{
    public static function free(object $market, SkillEntitlement $e, object $order, object $item): void
    {
        $ref = CustomerRecords::ref($market, 'entitlements', $e->id);
        $key = json_decode((string) getenv('PC_SKILL_FREE_REFS', true), true, 8)[$market->code][$ref] ?? null;
        Guard::check(Shape::uuid($key) && $market->runtime_region === 'CN'
            && $order->grand_total !== null && $order->grand_total == 0 && $item->price !== null && $item->price == 0
            && $item->total !== null && $item->total == 0, 409, 'FREE_LICENSE_REVIEW');
        $proof = DeviceRights::proof($market, $key, 'free');
        Guard::check(($proof['entitlement_ref'] ?? '') === $ref && ($proof['customer_id'] ?? null) === $e->customer_id
            && ($proof['order_item_id'] ?? null) === $item->id && ($proof['version_id'] ?? null) === $e->skill_version_id
            && ($proof['delivery_channel'] ?? '') === 'app', 409, 'FREE_LICENSE_REVIEW');
    }

    public static function stop(object $ctx, int $line, string $reason): void
    {
        Guard::check($ctx->flow === 'skills' && in_array($reason, ['refund_confirmed', 'cancelled'], true)
            && DB::transactionLevel() > 0 && RegionalModules::installed('pc.skill_safety'), 409, 'STATE_CONFLICT');
        $e = SkillEntitlement::query()->where(['order_id' => $ctx->order_id, 'order_item_id' => $line,
            'customer_id' => $ctx->customer_id])->lockForUpdate()->sole();
        Guard::check($e->delivery_channel === 'app', 409, 'STATE_CONFLICT');
        $key = ['market_id' => $ctx->market_id, 'entitlement_id' => $e->id];
        DB::table('pc_skill_suspensions')->insertOrIgnore($key + ['ref' => (string) Str::uuid(), 'order_item_id' => $line,
            'reason' => $reason, 'created_at' => now('UTC')]);
        DB::table('pc_skill_deliveries')->where($key + ['status' => 'issued'])->update(['status' => 'voided']);
        app(AppChannel::class)->revoke($e);
    }

    public static function history(object $market, SkillEntitlement $e): array
    {
        $scope = ['market_id' => $market->id, 'entitlement_id' => $e->id];
        $events = DB::table('pc_skill_deliveries')->where($scope)->orderByDesc('id')->limit(20)->get();
        $history = [];
        foreach ($events as $entry) {
            $history[] = ['issued_at' => PartnerRules::iso($entry->created_at), 'served_at' => PartnerRules::iso($entry->served_at),
                'status' => $entry->status === 'issued' && $entry->expires_at <= PartnerRules::now() ? 'expired' : $entry->status,
                'customer_report' => DB::table('pc_installation_reports')->where('delivery_id', $entry->id)->value('result')];
        }
        $blocked = app(KillSwitchService::class)->isBlockedFor($e->product_id, 'download', true);
        $reason = RegionalModules::installed('pc.skill_safety')
            ? DB::table('pc_skill_suspensions')->where($scope)->value('reason') : null;
        $order = $e->order_id ? CustomerRecords::owned($market, $e->customer_id, 'orders')
            ->where(['id' => $e->order_id, 'channel_id' => $market->channel_id])->first() : null;
        $after = $order ? DB::table('after_sale')->where(['customer_id' => $e->customer_id,
            'order_id' => $order->id, 'order_item_id' => $e->order_item_id])->orderByDesc('id')->first() : null;
        $project = $order && RegionalModules::installed('pc.projects')
            ? DB::table('scene_order_parts as p')->join('project_market_terms as t', 't.quote_id', '=', 'p.quote_id')
                ->where(['p.order_id' => $order->id, 't.market_id' => $market->id])->value('t.ref') : null;

        return ['history' => $history, 'order_ref' => $order ? CustomerRecords::ref($market, 'orders', $order->id) : null,
            'project_ref' => $project, 'order_status' => $order?->status, 'after_sale_status' => $after?->status,
            'suspension' => $reason ?? ($e->revoked_at ? 'revoked' : ($blocked ? 'disabled' : null)),
            'granted_at' => $e->granted_at?->toIso8601String(), 'transfer_allowed' => false, 'remote_actions' => []];
    }
}
