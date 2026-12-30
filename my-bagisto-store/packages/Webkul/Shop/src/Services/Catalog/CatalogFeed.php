<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** RL03 与 RL04 的发布侧。保留公共流顺序，非目标序号没有任何技术或本地对象字段。 */
final class CatalogFeed
{
    private static function releases()
    {
        return DB::table('master_releases as r')->join('business_outbox as o', 'o.event_id', '=', 'r.event_id')
            ->where('o.aggregate_type', 'catalog_master')
            ->whereIn('o.event_type', ['catalog.publish', 'catalog.withdraw', 'skill.release.publish', 'skill.release.withdraw']);
    }

    public static function serve(CatalogChannel $service, string $path, array $input): array
    {
        Guard::check(RegionalModules::installed('catalog.approval') && RegionalModules::installed('catalog.stream')
            && $input['consumer'] === $service->consumer);
        if ($path === CatalogChannel::RECEIPTS) {
            return self::confirm($service, $input);
        }
        $safety = ($input['withdrawals'] ?? '0') === '1';
        $start = $input['cursor'] ?? '0';
        $limit = $input['limit'] ?? '24';
        Guard::check(! array_diff(array_keys($input), ['consumer', 'cursor', 'limit', 'withdrawals'])
            && in_array($input['withdrawals'] ?? '0', ['0', '1'], true)
            && is_string($start) && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $start)
            && is_string($limit) && preg_match('/^([1-9]|[1-3][0-9]|4[0-8])$/D', $limit), 400, 'INVALID_REQUEST');
        Guard::check($safety || getenv('PC_CATALOG_FEED', true) === 'true', 503, 'FEATURE_DISABLED');
        $end = (int) DB::table('catalog_sync_cursors')->where([
            'stream' => MasterPublication::STREAM, 'consumer' => 'publisher',
        ])->value('contiguous_seq');
        $next = (int) $start;
        Guard::check($next <= $end, 409, 'CURSOR_STALE');
        $rows = self::releases()->where('r.stream_seq', '>', $next)->where('r.stream_seq', '<=', $end)
            ->when($safety, static fn ($query) => $query->where('r.action', 'withdraw'))
            ->orderBy('r.stream_seq')->limit((int) $limit + 1)
            ->get(['r.*', 'o.payload as meta', 'o.aggregate_id', 'o.aggregate_seq', 'o.event_type']);
        $items = [];
        foreach ($rows->take((int) $limit) as $row) {
            $meta = json_decode($row->meta, true, 8, JSON_THROW_ON_ERROR);
            Guard::check(($safety || $row->stream_seq === $next + 1)
                && $meta['aggregate_id'] === $row->aggregate_id && $row->aggregate_id > 0
                && $row->aggregate_seq === $row->version && $meta['aggregate_seq'] === $row->version
                && $meta['event_type'] === $row->event_type && $meta['event_id'] === $row->event_id
                && $meta['stream_seq'] === $row->stream_seq && $meta['master_uuid'] === $row->master_uuid
                && $meta['origin_region'] === $service->publisher && $meta['digest'] === $row->digest
                && $meta['schema_version'] === 1 && $row->schema_version === 1, 409, 'VERSION_CONFLICT');
            $next = $row->stream_seq;
            $payload = json_decode($row->payload, true, 12, JSON_THROW_ON_ERROR);
            Guard::check($meta['target'] === array_keys(MasterPayload::scope($payload['scope'])), 409, 'VERSION_CONFLICT');
            if (! in_array($service->consumer, $meta['target'], true)) {
                if (! $safety) {
                    $items[] = ['stream_seq' => $next, 'omitted' => true];
                }
                continue;
            }
            $event = ['stream_seq' => $next, 'event_id' => $row->event_id, 'schema_version' => 1,
                'event_type' => $row->event_type, 'action' => $row->action, 'master_uuid' => $row->master_uuid,
                'version' => $row->version, 'digest' => $row->digest, 'approved_payload' => $payload,
                'approved_actor_ref' => $row->approved_actor_ref, 'published_at' => $row->published_at];
            // 不以发布表或 outbox 的整行内容充当技术协议。
            CatalogEvent::validate($event, $service->consumer);
            $items[] = $event;
        }
        $more = $rows->count() > (int) $limit;
        Guard::check($safety || $more || $next === $end, 409, 'STREAM_GAP');

        return ['stream' => MasterPublication::STREAM, 'consumer' => $service->consumer, 'items' => $items,
            'cursor' => (int) $start, 'next_cursor' => $more ? $next : $end, 'high_water' => $end,
            'withdrawals' => $safety, 'complete' => ! $more];
    }

    private static function confirm(CatalogChannel $service, array $input): array
    {
        $fields = ['consumer', 'event_id', 'stream_seq', 'result', 'local_revision', 'digest'];
        if (array_key_exists('gap_from', $input)) {
            $fields[] = 'gap_from';
            MasterPayload::valid(is_int($input['gap_from']) && $input['gap_from'] > 0 && $input['gap_from'] < $input['stream_seq']);
        }
        MasterPayload::fields($input, $fields);
        MasterPayload::valid(MasterPayload::uuid($input['event_id']) && is_int($input['stream_seq'])
            && is_int($input['local_revision']) && is_string($input['digest']));
        return DB::transaction(static function () use ($service, $input) {
            $consumer = $service->consumer;
            $position = CatalogEvent::lock('confirmed.'.$consumer);
            $release = self::releases()->where('r.event_id', $input['event_id'])->lockForUpdate()
                ->first(['r.*', 'o.payload as meta', 'o.processed_at']);
            Guard::check($release && $input['event_id'] === $release->event_id);
            $targets = json_decode($release->meta, true, 8, JSON_THROW_ON_ERROR)['target'];
            Guard::check(in_array($consumer, $targets, true));
            Guard::check($input['stream_seq'] === $release->stream_seq && $input['local_revision'] === $release->version
                && $input['digest'] === $release->digest && $input['result'] === $release->action, 409, 'VERSION_CONFLICT');
            $stamp = now('UTC')->format('Y-m-d H:i:s.u');
            $names = array_map(static fn ($zone) => 'catalog.applied.'.$zone, $targets);
            $receipts = DB::table('business_event_receipts')->where('event_id', $release->event_id);
            $actor = 'catalog.applied.'.$consumer;
            if (! (clone $receipts)->where('consumer', $actor)->exists()) {
                $receipts->insert(['consumer' => $actor, 'event_id' => $release->event_id, 'created_at' => $stamp]);
            }
            if (! $release->processed_at && $receipts->whereIn('consumer', $names)->count() === count($names)) {
                DB::table('business_outbox')->where('event_id', $release->event_id)
                    ->update(['processed_at' => $stamp, 'updated_at' => $stamp]);
            }
            $end = (int) DB::table('catalog_sync_cursors')->where([
                'stream' => MasterPublication::STREAM, 'consumer' => 'publisher',
            ])->value('contiguous_seq');
            $first = self::releases()->leftJoin('business_event_receipts as b', static function ($join) use ($actor) {
                $join->on('b.event_id', '=', 'r.event_id')->where('b.consumer', $actor);
            })->where('r.stream_seq', '>', $position->contiguous_seq)->where('r.stream_seq', '<=', $end)
                ->whereJsonContains('o.payload->target', $consumer)->whereNull('b.id')->min('r.stream_seq');
            $seq = $first ? $first - 1 : $end;
            $id = DB::table('master_releases')->where('stream_seq', $seq)->value('event_id');
            DB::table('catalog_sync_cursors')->where('id', $position->id)->update(['contiguous_seq' => $seq,
                'last_event_id' => $id, 'gap_from' => $first, 'last_ok_at' => $stamp, 'updated_at' => $stamp]);

            return ['accepted' => true, 'contiguous_seq' => $seq];
        }, 3);
    }
}
