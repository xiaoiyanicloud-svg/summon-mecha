<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Shop\Services\Ops\OperationLogger;

/** 本区事务消息。唤醒可能丢失或重复，事实、业务变更和消费回执均受数据库约束。 */
final readonly class RegionalEvents
{
    private const MAX_ATTEMPTS = 3;

    private const LEASE = 120;

    public function __construct(
        private RegionRuntime $runtime,
        private Deployment $pin,
        private RegionalEventPolicy $policy,
        private MarketDirectory $markets,
        private RegionalResources $resources,
    ) {}

    private function rows(): Builder
    {
        return DB::table('business_outbox')->where('event_type', 'like', 'pc.%');
    }

    public function recordMarket(string $code, string $id): void
    {
        $this->record($code, $id, RegionalEventPolicy::MARKET_AUDIT);
    }

    public function recordOrder(string $code, object $context): void
    {
        $this->record($code, (string) Str::uuid(), RegionalEventPolicy::ORDER_CREATED, $context);
    }

    public function recordInquiry(string $code, object $inquiry): void
    {
        Deployment::require(! $inquiry->spam && ! $inquiry->deleted_at);
        $this->record($code, (string) Str::uuid(), RegionalEventPolicy::INQUIRY_RECEIVED, $inquiry);
    }

    private function record(string $code, string $id, string $purpose, ?object $aggregate = null): void
    {
        Deployment::require(config('pc.events_enabled') === true && config('pc.events_accept') === true
            && DB::transactionLevel() > 0 && Str::isUuid($id) && strtolower($id) === $id
            && $this->pin->eventAllowed('publish', $code, $purpose));
        $market = $this->markets->find($code);
        Deployment::require($market !== null && (int) $market->policy_rev <= 4294967295);
        $now = now('UTC');
        $payload = [
            'event_id' => $id, 'target' => $this->runtime->region, 'origin_region' => $this->runtime->region,
            'market' => $code, 'ref' => $market->ref, 'purpose' => $purpose, 'schema_version' => 1,
            'aggregate_type' => 'business_market', 'aggregate_id' => (int) $market->id,
            'aggregate_seq' => (int) $market->policy_rev, 'occurred_at' => $now->toIso8601String(),
        ];
        if ($aggregate) {
            Deployment::require($market->id === $aggregate->market_id);
            $payload['aggregate_type'] = $purpose === RegionalEventPolicy::ORDER_CREATED ? 'pc_order' : 'pc_inquiry';
            $payload['aggregate_id'] = (int) $aggregate->id;
            $payload['aggregate_seq'] = 1;
            $payload['ref'] = $aggregate->ref;
        }
        $payload['digest'] = RegionalEventPolicy::digest($payload);
        try {
            DB::table('business_outbox')->insert([
                'event_id' => $id, 'event_type' => 'pc.'.$purpose, 'schema_version' => 1,
                'aggregate_type' => $payload['aggregate_type'], 'aggregate_id' => $payload['aggregate_id'],
                'aggregate_seq' => $payload['aggregate_seq'], 'available_at' => $now,
                'lease_until' => $now->copy()->addSeconds(self::LEASE),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->rows()->where('event_id', $id)->lockForUpdate()->first();
            Deployment::require($existing !== null);
            $fact = $this->fact($existing);
            Deployment::require($this->policy->invalid($existing, $fact, 'publish') === null
                && $fact['market'] === $code && $fact['purpose'] === $purpose && $fact['ref'] === $payload['ref']
                && $fact['aggregate_seq'] === $payload['aggregate_seq']);

            return;
        }
        $this->wakeAfterCommit($payload);
    }

    private function wakeAfterCommit(array $payload): void
    {
        DB::afterCommit(static function () use ($payload) {
            try {
                Queue::connection('database')->push(RegionalWake::from($payload));
            } catch (Throwable) {
                // 主事务已落库。保留原事件，由本区调度在租约失效后再次唤醒。
                Log::warning('regional', ['event' => 'job_failed']);
            }
        });
    }

    private function fact(object $row): array
    {
        $payload = json_decode($row->payload, true, 6);

        return is_array($payload) ? $payload : [];
    }

    private function block(object $row, string $reason): void
    {
        $this->policy->quarantine($reason, $row->event_id);
        $this->rows()->where('id', $row->id)->update([
            'last_error_code' => 'QUARANTINED_'.$reason, 'attempts' => self::MAX_ATTEMPTS,
            'lease_until' => null, 'updated_at' => now('UTC'),
        ]);
    }

    public function consume(array $signal): void
    {
        Deployment::require(config('pc.events_enabled') === true && $this->runtime->role === 'worker'
            && $this->runtime->principal() === 'worker:'.$this->runtime->region);
        if ($reason = $this->policy->validateSignal($signal)) {
            $this->policy->quarantine($reason, is_string($signal['event_id'] ?? null) ? $signal['event_id'] : null);

            return;
        }
        DB::transaction(function () use ($signal): void {
            $row = $this->rows()->where('event_id', $signal['event_id'])->lockForUpdate()->first();
            if (! $row) {
                $this->policy->quarantine('UNKNOWN', $signal['event_id']);

                return;
            }
            $payload = $this->fact($row);
            // 错误信号只隔离信号本身，不能借此将另一个合法事件置为已处理或暂停。
            $expected = RegionalWake::from($payload)->signal;
            ksort($expected);
            ksort($signal);
            if ($signal !== $expected) {
                $this->policy->quarantine('MISMATCH', $row->event_id);

                return;
            }
            if ($row->processed_at || $row->attempts >= self::MAX_ATTEMPTS || $row->available_at > now('UTC')->toDateTimeString()) {
                return;
            }
            if ($reason = $this->policy->invalid($row, $payload, 'consume')) {
                $this->block($row, $reason);

                return;
            }
            $receipt = ['event_id' => $row->event_id, 'consumer' => $this->resources->namespace.'.'.$payload['purpose']];
            $attempt = (int) $row->attempts + 1;
            $now = now('UTC');
            try {
                DB::transaction(function () use ($receipt, $payload, $now): void {
                    if (! DB::table('business_event_receipts')->where($receipt)->exists()) {
                        $this->policy->apply($payload);
                        DB::table('business_event_receipts')->insert($receipt + ['created_at' => $now]);
                    }
                });
                $result = ['processed_at' => $now, 'last_error_code' => null];
            } catch (Throwable $error) {
                // MySQL 死锁等场景可能撤回整个事务，交由 Worker 重新获取，禁止无锁写回。
                if (! DB::connection()->getPdo()->inTransaction()) {
                    throw $error;
                }
                $result = ['last_error_code' => $attempt >= self::MAX_ATTEMPTS ? 'REVIEW_REQUIRED' : 'RETRY',
                    'available_at' => $now->copy()->addSeconds(2 ** $attempt)];
            }
            $this->rows()->where('id', $row->id)->update($result + [
                'attempts' => $attempt, 'lease_until' => null, 'updated_at' => $now,
            ]);
        });
    }

    /** 消费者未启动、唤醒丢失和事务失败均由本区调度补偿。 */
    public function sweep(int $limit = 50): int
    {
        Deployment::require($this->runtime->role === 'schedule' && config('pc.events_enabled') === true
            && $limit > 0 && $limit <= 100);
        $lock = Cache::store('schedule')->lock($this->resources->namespace.':outbox', 60);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $count = 0;
            $ids = $this->due()->orderBy('id')->limit($limit)->pluck('id');
            foreach ($ids as $id) {
                $count += DB::transaction(function () use ($id) {
                    $row = $this->due()->where('id', $id)->lockForUpdate()->first();
                    if (! $row) {
                        return 0;
                    }
                    $payload = $this->fact($row);
                    if ($reason = $this->policy->invalid($row, $payload, 'consume')) {
                        $this->block($row, $reason);

                        return 0;
                    }
                    $this->lease($row, $payload);

                    return 1;
                });
            }

            return $count;
        } finally {
            $lock->release();
        }
    }

    private function due(): Builder
    {
        $now = now('UTC');

        return $this->rows()->whereNull('processed_at')->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('available_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', $now));
    }

    private function lease(object $row, array $payload, bool $replay = false): void
    {
        $now = now('UTC');
        $this->rows()->where('id', $row->id)->update([
            'lease_until' => $now->copy()->addSeconds(self::LEASE), 'updated_at' => $now,
        ] + ($replay ? ['attempts' => 0, 'last_error_code' => null, 'available_at' => $now] : []));
        $this->wakeAfterCommit($payload);
    }

    public function replay(string $eventId): void
    {
        Deployment::require(config('pc.events_enabled') === true && Str::isUuid($eventId));
        $actor = $this->pin->replayActor();
        DB::transaction(function () use ($eventId, $actor): void {
            $row = $this->rows()->where('event_id', $eventId)->lockForUpdate()->first();
            Deployment::require($row && $row->processed_at === null && $row->last_error_code === 'REVIEW_REQUIRED'
                && $row->lease_until === null && (int) $row->attempts >= self::MAX_ATTEMPTS);
            $payload = $this->fact($row);
            Deployment::require($this->policy->invalid($row, $payload, 'replay') === null
                && $this->policy->invalid($row, $payload, 'consume') === null
                && DB::table('admins')->where('id', $actor)->where('status', 1)->sharedLock()->first() !== null);
            app(OperationLogger::class)->logOrFail('admin', $actor, 'pc.event.replayed', 'business_outbox', null,
                ['event_id' => $eventId, 'market' => $payload['market'], 'purpose' => $payload['purpose']]);
            $this->lease($row, $payload, true);
        });
    }
}
