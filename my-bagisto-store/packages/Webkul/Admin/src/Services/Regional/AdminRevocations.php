<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\StaffChannel;

/** 已撤销的签发记录本身是送达依据。原退出事务不连异区，未确认时保留原事件 UUID。 */
final class AdminRevocations
{
    public static function deliver(Deployment $pin): array
    {
        Deployment::require(PHP_SAPI === 'cli' && app(RegionRuntime::class)->role === 'worker'
            && getenv('PC_ADMIN_REVOKE', true) === 'true' && RegionalModules::installed('admin.sessions'));
        $channel = StaffChannel::load($pin);
        $rows = DB::table('admin_switch_sessions')->where('direction', 'issued')
            ->whereNotNull('activated_at')->whereNotNull('revoked_at')->whereNull('notified_at')
            ->where('expires_at', '>', now('UTC'))->orderBy('revoked_at')->limit(50)->get();
        $sent = $failed = $replayed = 0;
        foreach ($rows as $row) {
            try {
                Deployment::require(Str::isUuid($row->revoke_event) && in_array($row->revoke_reason, ['permission_changed', 'logout'], true));
                $event = ['event_id' => $row->revoke_event, 'subject' => $row->subject,
                    'auth_version' => (int) $row->source_version, 'reason' => $row->revoke_reason];
                if ($row->revoke_reason === 'logout') {
                    $event['link'] = $row->ref;
                }
                $result = $channel->call(StaffChannel::REVOKE, $event);
                Deployment::require(is_bool($result['replayed'] ?? null));
                $replayed += (int) $result['replayed'];
                $sent += DB::table('admin_switch_sessions')->where(['id' => $row->id, 'revoke_event' => $row->revoke_event])
                    ->whereNotNull('revoked_at')->whereNull('notified_at')->update(['notified_at' => now('UTC')]);
            } catch (Throwable) {
                $failed++;
            }
        }

        return compact('sent', 'failed', 'replayed');
    }
}
