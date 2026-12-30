<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** 审核中的本地商品与客户交易仍须另验市场资格。这里只确认技术资料能否按指定用途使用。 */
final class CatalogAuthority
{
    public static function authorize(string $uuid, int $version, string $digest, string $purpose, bool $prior = false): array
    {
        Guard::check(MasterPayload::uuid($uuid) && $version > 0 && in_array($purpose, MasterPayload::USES, true)
            && RegionalModules::installed('catalog.consumer'), 503, 'CATALOG_UNAVAILABLE');
        $region = app()->bound(RegionRuntime::class) ? app(RegionRuntime::class)->region
            : request()->attributes->get(\Webkul\Admin\Services\Regional\AdminAccess::class)?->installation->region;
        Guard::check(in_array($region, ['CN', 'INTL'], true), 503, 'REGION_UNAVAILABLE');
        $age = filter_var(getenv('PC_CATALOG_MAX_AGE_SECONDS', true), FILTER_VALIDATE_INT);
        Guard::check($age && $age > 0 && $age <= 86400, 503, 'CATALOG_UNAVAILABLE');

        return DB::transaction(static function () use ($uuid, $version, $digest, $purpose, $prior, $age, $region) {
            $cursors = DB::table('catalog_sync_cursors')->where('stream', MasterPublication::STREAM)
                ->whereIn('consumer', ['receiver', 'withdrawals'])->sharedLock()->get()->keyBy('consumer');
            $current = $cursors->get('receiver');
            $safety = $cursors->get('withdrawals');
            $now = now('UTC');
            $stamp = $now->format('Y-m-d H:i:s.u');
            Guard::check($current && $safety && $current->contiguous_seq >= $safety->contiguous_seq
                && $current->gap_from === null && $current->last_error === null && $current->last_ok_at
                && $current->last_ok_at <= $stamp && $current->last_ok_at > $now->copy()->subSeconds($age)->format('Y-m-d H:i:s.u'),
                503, 'CATALOG_STALE');
            $records = DB::table('master_releases')->where('master_uuid', $uuid);
            $latest = (clone $records)->orderByDesc('version')->sharedLock()->first();
            Guard::check($latest && $latest->action === 'publish' && $latest->version >= $version
                && ($latest->version === $version || $prior), 409, 'RELEASE_INACTIVE');
            $active = self::checked($latest, $current->contiguous_seq, $region, $purpose);
            if ($latest->version !== $version) {
                // 只能显式选择一个已领取的旧版本，且其后从未撤回。不得跟随网络错误自动降级。
                Guard::check(! (clone $records)->where('version', '>', $version)->where('action', 'withdraw')
                    ->sharedLock()->first(['id']), 409, 'RELEASE_INACTIVE');
                $requested = $records->where('version', $version)->sharedLock()->first();
                Guard::check($requested && $requested->action === 'publish', 409, 'RELEASE_INACTIVE');
                $candidate = self::checked($requested, $current->contiguous_seq, $region, $purpose);
                Guard::check($candidate['kind'] === $active['kind']
                    && ($candidate['technical']['license_ref'] ?? null) === ($active['technical']['license_ref'] ?? null),
                    409, 'RELEASE_INACTIVE');
                $active = $candidate;
            }
            Guard::check(hash_equals(MasterPayload::digest($active), $digest), 409, 'VERSION_CONFLICT');

            return $active;
        });
    }

    private static function checked(object $release, int $ceiling, string $region, string $purpose): array
    {
        Guard::check($release->stream_seq <= $ceiling && $release->schema_version === 1, 409, 'RELEASE_INACTIVE');
        $accepted = DB::table('catalog_inbox as i')->join('business_event_receipts as b', 'b.event_id', '=', 'i.event_id')
            ->where(['i.event_id' => $release->event_id, 'i.stream_seq' => $release->stream_seq,
                'i.master_uuid' => $release->master_uuid, 'i.version' => $release->version, 'i.digest' => $release->digest,
                'i.result' => 'publish', 'b.consumer' => 'catalog.received.'.$region])->sharedLock()->first(['i.id']);
        Guard::check($accepted !== null, 409, 'RELEASE_INACTIVE');
        $body = MasterPayload::normalize(json_decode($release->payload, true, 12, JSON_THROW_ON_ERROR));
        Guard::check($body['master_uuid'] === $release->master_uuid && $body['version'] === $release->version
            && ! MasterPayload::missing($body) && hash_equals(MasterPayload::digest($body), $release->digest)
            && MasterPayload::permits($body, $region, $purpose, gmdate('Y-m-d\TH:i:s\Z')), 403, 'LICENSE_DENIED');

        return $body;
    }
}
