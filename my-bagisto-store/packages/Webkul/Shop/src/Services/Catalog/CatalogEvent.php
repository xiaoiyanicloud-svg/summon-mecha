<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class CatalogEvent
{
    public static function validate(array $event, string $consumer): array
    {
        MasterPayload::fields($event, ['event_id', 'master_uuid', 'version', 'stream_seq', 'schema_version',
            'event_type', 'action', 'approved_actor_ref', 'digest', 'approved_payload', 'published_at']);
        $action = $event['action'];
        $payload = $event['approved_payload'];
        MasterPayload::valid($event['schema_version'] === 1 && MasterPayload::uuid($event['event_id'])
            && MasterPayload::uuid($event['master_uuid']) && MasterPayload::uuid($event['approved_actor_ref'])
            && is_int($event['version']) && $event['version'] > 0 && is_int($event['stream_seq']) && $event['stream_seq'] > 0
            && in_array($action, ['publish', 'withdraw'], true) && is_array($payload)
            && is_string($event['published_at']) && preg_match('/^20\d\d-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$/D', $event['published_at'])
            && in_array($event['event_type'], ['catalog.'.$action, 'skill.release.'.$action], true));
        if ($action === 'publish') {
            $payload = MasterPayload::normalize($payload);
            MasterPayload::valid(! MasterPayload::missing($payload)
                && ($payload['kind'] === 'skill') === ($event['event_type'] === 'skill.release.publish'));
        } else {
            MasterPayload::fields($payload, ['schema', 'action', 'master_uuid', 'version', 'scope', 'reason']);
            MasterPayload::valid($payload['action'] === 'withdraw' && in_array($payload['reason'], MasterPublication::REASONS, true));
            $payload['scope'] = MasterPayload::scope($payload['scope']);
        }
        Guard::check(isset($payload['scope'][$consumer]));
        Guard::check($payload['schema'] === 1 && $payload['master_uuid'] === $event['master_uuid']
            && $payload['version'] === $event['version'] && $event['digest'] === MasterPayload::digest($payload),
            409, 'VERSION_CONFLICT');

        return $payload;
    }

    public static function lock(string $consumer): object
    {
        $key = ['stream' => MasterPublication::STREAM, 'consumer' => $consumer];
        $query = DB::table('catalog_sync_cursors')->where($key);
        $stamp = now('UTC')->format('Y-m-d H:i:s.u');
        $query->insertOrIgnore($key + ['created_at' => $stamp, 'updated_at' => $stamp]);

        return $query->lockForUpdate()->sole();
    }

    private static function identical(object $row, array $event): void
    {
        foreach (['master_uuid', 'version', 'stream_seq', 'event_id', 'schema_version', 'digest', 'action',
            'approved_actor_ref', 'published_at'] as $key) {
            Guard::check($row->$key === $event[$key], 409, 'VERSION_CONFLICT');
        }
        Guard::check(MasterPayload::digest(json_decode($row->payload, true, 12, JSON_THROW_ON_ERROR)) === $event['digest'],
            409, 'VERSION_CONFLICT');
    }

    public static function verifyStored(array $event, CatalogChannel $channel): void
    {
        self::validate($event, $channel->consumer);
        $row = DB::table('master_releases')->where('event_id', $event['event_id'])->sharedLock()->first();
        Guard::check($row && DB::table('business_event_receipts')->where(['event_id' => $event['event_id'],
            'consumer' => 'catalog.received.'.$channel->consumer])->exists(), 409, 'VERSION_CONFLICT');
        self::identical($row, $event);
    }

    /** 发布方兼任本区消费者时只核对原件。目标区只写接收副本，永不回写发布方。 */
    public static function project(array $event, CatalogChannel $channel, string $stamp): void
    {
        $body = self::validate($event, $channel->consumer);
        $uuid = $event['master_uuid'];
        $version = $event['version'];
        $existing = DB::table('master_releases')->where('event_id', $event['event_id'])
            ->orWhere('stream_seq', $event['stream_seq'])->orWhere(static fn ($query) =>
                $query->where('master_uuid', $uuid)->where('version', $version))->sharedLock()->get();
        if ($existing->isNotEmpty()) {
            Guard::check($existing->count() === 1, 409, 'VERSION_CONFLICT');
            $row = $existing->first();
            self::identical($row, $event);
        } else {
            Guard::check($channel->consumer !== $channel->publisher, 409, 'VERSION_CONFLICT');
            $release = $event;
            unset($release['approved_payload'], $release['event_type']);
            DB::table('master_releases')->insert($release + ['created_at' => $stamp,
                'payload' => MasterPayload::encode($body), 'reason' => $body['reason'] ?? null,
                'valid_until' => isset($body['valid_until']) ? str_replace('T', ' ', substr($body['valid_until'], 0, -1)) : null]);
        }
        if ($event['action'] === 'withdraw') {
            DB::table('local_catalog_links')->where('master_uuid', $uuid)->where('accepted_version', '<=', $version)
                ->where(static fn ($q) => $q->whereNull('withdrawn_version')->orWhere('withdrawn_version', '<', $version))
                ->update(['state' => 'withdrawn', 'withdrawn_version' => $version,
                    'row_version' => DB::raw('row_version + 1'), 'updated_at' => $stamp]);
            DB::table('catalog_asset_receipts')->where('master_uuid', $uuid)->where('version', '<=', $version)
                ->where('state', 'accepted')->update(['state' => 'frozen', 'frozen_at' => $stamp]);
        }
        DB::table('business_event_receipts')->insert(['event_id' => $event['event_id'],
            'consumer' => 'catalog.received.'.$channel->consumer, 'created_at' => $stamp]);
    }
}
