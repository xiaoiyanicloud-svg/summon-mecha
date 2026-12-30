<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Throwable;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/** 一次调度只处理有界页。网络请求与本地事务分离，崩溃后从已提交的位置继续。 */
final class CatalogConsumer
{
    private int $lease;

    public function __construct(private readonly CatalogChannel $channel) {}

    public function tick(): array
    {
        Guard::check(RegionalModules::installed('catalog.consumer'), 503, 'FEATURE_DISABLED');
        $this->lease = DB::transaction(static function () {
            $row = CatalogEvent::lock('receiver');
            Guard::check(! $row->lease_until || $row->lease_until <= self::now(), 409, 'BUSY');
            DB::table('catalog_sync_cursors')->where('id', $row->id)->update([
                'row_version' => $row->row_version + 1, 'lease_until' => now('UTC')->addSeconds(90)->format('Y-m-d H:i:s.u'),
                'updated_at' => self::now(),
            ]);

            return $row->row_version + 1;
        }, 3);
        $error = null;
        try {
            $safety = $this->take(true);
            $changes = null;
            if ($safety['complete'] && getenv('PC_CATALOG_CONSUME', true) === 'true') {
                try {
                    $changes = $this->take(false);
                } catch (Guard $problem) {
                    if ($problem->reason === 'VERSION_CONFLICT') {
                        // 普通流停在异常位置，已经安全落地的撤回仍可单独确认。
                        try {
                            $this->confirm();
                        } catch (Throwable) {
                            // 未确认项继续留在收件表，保留首次版本冲突供人工核查。
                        }
                    }
                    throw $problem;
                }
            }
            $confirmed = $this->confirm();

            $scan = getenv('PC_CATALOG_RESCAN', true);
            $result = ['safety' => $safety, 'changes' => $changes, 'confirmed' => $confirmed];
            if (is_string($scan) && $scan !== '' && ($changes['complete'] ?? false)) {
                Guard::check(MasterPayload::uuid($scan), 422, 'VALIDATION_FAILED');
                $result['rescan'] = $this->take(false, 'verify.'.$scan);
            }

            return $result;
        } catch (Throwable $problem) {
            $error = $problem instanceof Guard ? $problem->reason : 'DEPENDENCY_UNAVAILABLE';
            throw $problem;
        } finally {
            DB::transaction(function () use ($error) {
                $row = CatalogEvent::lock('receiver');
                if ($row->row_version === $this->lease) {
                    $failure = $row->last_error === 'VERSION_CONFLICT' ? $row->last_error : $error;
                    DB::table('catalog_sync_cursors')->where('id', $row->id)
                        ->update(['lease_until' => null, 'last_error' => $failure, 'updated_at' => self::now()]);
                }
            }, 3);
        }
    }

    private static function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }

    private function owner(): object
    {
        $row = CatalogEvent::lock('receiver');
        Guard::check($row->row_version === $this->lease && $row->lease_until > self::now(), 409, 'LEASE_LOST');

        return $row;
    }

    private function take(bool $safety, ?string $scan = null): array
    {
        $start = DB::transaction(function () use ($safety, $scan) {
            $row = $this->owner();
            Guard::check($safety || $row->last_error !== 'VERSION_CONFLICT', 409, 'VERSION_CONFLICT');

            return $safety || $scan ? CatalogEvent::lock($scan ?? 'withdrawals')->contiguous_seq : $row->contiguous_seq;
        });
        $page = $this->channel->call(CatalogChannel::FEED,
            ['cursor' => (string) $start, 'limit' => '12', 'withdrawals' => $safety ? '1' : '0']);
        Guard::check($page['consumer'] === $this->channel->consumer && $page['stream'] === MasterPublication::STREAM
            && $page['cursor'] === $start && $page['withdrawals'] === $safety && is_bool($page['complete'])
            && is_array($page['items']) && array_is_list($page['items']) && count($page['items']) <= 12
            && is_int($page['next_cursor']) && $page['next_cursor'] >= $start && is_int($page['high_water'])
            && $page['next_cursor'] <= $page['high_water'] && ($page['complete'] === ($page['high_water'] === $page['next_cursor']))
            && ($page['complete'] || $page['next_cursor'] > $start), 409, 'STREAM_GAP');

        return DB::transaction(function () use ($page, $safety, $start, $scan) {
            $owner = $this->owner();
            $position = $safety || $scan ? CatalogEvent::lock($scan ?? 'withdrawals') : $owner;
            Guard::check($page['high_water'] >= $owner->contiguous_seq, 409, 'CURSOR_STALE');
            if (! $safety && $page['high_water'] === 0) {
                Guard::check(MasterPayload::uuid(getenv('PC_CATALOG_EMPTY_APPROVAL', true))
                    && ! DB::table('catalog_inbox')->exists() && ! DB::table('master_releases')->exists(),
                    409, 'EMPTY_UNAPPROVED');
            }
            if ($scan) {
                Guard::check($page['high_water'] === $owner->contiguous_seq, 409, 'CURSOR_STALE');
            }
            Guard::check($position->contiguous_seq === $start, 409, 'CURSOR_STALE');
            $last = $start;
            $eventId = $position->last_event_id;
            $added = 0;
            $stamp = self::now();
            foreach ($page['items'] as $item) {
                $seq = $item['stream_seq'] ?? null;
                Guard::check(is_int($seq) && $seq <= $page['next_cursor'] && ($safety
                    ? $seq > $last && ($item['action'] ?? null) === 'withdraw' : $seq === $last + 1), 409, 'STREAM_GAP');
                $last = $seq;
                $eventId = $item['event_id'] ?? null;
                $fingerprint = MasterPayload::digest($item);
                $previous = DB::table('catalog_inbox')->where('stream_seq', $seq)->lockForUpdate()->first();
                if ($scan) {
                    // 全量核对不能补写、覆盖或跳过已受理的本地事实。
                    Guard::check($previous && $previous->fingerprint === $fingerprint, 409, 'VERSION_CONFLICT');
                    if ($eventId) {
                        CatalogEvent::verifyStored($item, $this->channel);
                    } else {
                        Guard::check($previous->result === 'omitted', 409, 'VERSION_CONFLICT');
                    }
                    continue;
                }
                if ($previous) {
                    Guard::check($previous->fingerprint === $fingerprint, 409, 'VERSION_CONFLICT');
                    continue;
                }
                if (($item['omitted'] ?? false) === true) {
                    MasterPayload::fields($item, ['stream_seq', 'omitted']);
                } else {
                    CatalogEvent::project($item, $this->channel, $stamp);
                    $added++;
                }
                DB::table('catalog_inbox')->insert(['stream_seq' => $seq, 'event_id' => $eventId,
                    'master_uuid' => $item['master_uuid'] ?? null, 'version' => $item['version'] ?? null,
                    'digest' => $item['digest'] ?? null, 'fingerprint' => $fingerprint, 'result' => $item['action'] ?? 'omitted',
                    'confirmed_at' => $eventId ? null : $stamp, 'created_at' => $stamp]);
            }
            Guard::check($safety || $last === $page['next_cursor'], 409, 'STREAM_GAP');
            DB::table('catalog_sync_cursors')->where('id', $position->id)->update([
                'contiguous_seq' => $page['next_cursor'], 'last_event_id' => $eventId,
                'updated_at' => $stamp, 'last_ok_at' => $page['complete'] ? $stamp : null,
            ]);
            $head = $safety || $scan ? $owner->contiguous_seq : $page['next_cursor'];
            $gap = DB::table('catalog_inbox')->where('stream_seq', '>', $head)->exists() ? $head + 1 : null;
            DB::table('catalog_sync_cursors')->where('id', $owner->id)->update(['gap_from' => $gap]);

            return ['cursor' => $page['next_cursor'], 'complete' => $page['complete'], 'added' => $added, 'gap_from' => $gap];
        }, 3);
    }

    private function confirm(): int
    {
        $pending = DB::table('catalog_inbox')->whereNull('confirmed_at')->orderBy('stream_seq')->limit(12)->get();
        foreach ($pending as $row) {
            $head = DB::transaction(fn () => $this->owner()->contiguous_seq);
            $ack = ['event_id' => $row->event_id, 'stream_seq' => $row->stream_seq, 'local_revision' => $row->version,
                'result' => $row->result, 'digest' => $row->digest];
            if ($head + 1 < $row->stream_seq) {
                $ack['gap_from'] = $head + 1;
            }
            $response = $this->channel->call(CatalogChannel::RECEIPTS, $ack);
            Guard::check($response['accepted'] === true && is_int($response['contiguous_seq']), 503, 'REPLY_INVALID');
            DB::transaction(function () use ($row) {
                $this->owner();
                DB::table('catalog_inbox')->where('id', $row->id)->update(['confirmed_at' => self::now()]);
            });
        }

        return $pending->count();
    }
}
