<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Ops\OperationLogger;

/** 只注册已有明确处理器的事件。区内执行和获准的跨区发布分开登记。 */
final readonly class RegionalEventPolicy
{
    public const ORDER_CREATED = 'order.created';

    public const INQUIRY_RECEIVED = 'inquiry.received';

    public const MARKET_AUDIT = 'market.audit';

    public function __construct(
        private RegionRuntime $runtime,
        private Deployment $pin,
        private MarketDirectory $markets,
        private OperationLogger $audit,
    ) {}

    public static function digest(array $payload): string
    {
        unset($payload['digest']);
        ksort($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function validateSignal(array $signal): ?string
    {
        if (($signal['target'] ?? '') !== $this->runtime->region) {
            return 'TARGET';
        }
        if (($signal['schema_version'] ?? 0) !== 1) {
            return 'VERSION';
        }
        if (! in_array($signal['purpose'] ?? '', [self::MARKET_AUDIT, self::INQUIRY_RECEIVED, self::ORDER_CREATED], true)) {
            return 'PURPOSE';
        }
        if (count($signal) !== 6 || ! is_string($signal['event_id'] ?? null) || ! Str::isUuid($signal['event_id'])
            || ! is_string($signal['market'] ?? null) || ! is_string($signal['digest'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/D', $signal['digest'])) {
            return 'FORMAT';
        }

        return $this->pin->eventAllowed('consume', $signal['market'], $signal['purpose']) ? null : 'SCOPE';
    }

    public function invalid(object $row, array $payload, string $action): ?string
    {
        if (($payload['target'] ?? '') !== $this->runtime->region || ($payload['origin_region'] ?? '') !== $this->runtime->region) {
            return 'TARGET';
        }
        if (($payload['schema_version'] ?? 0) !== 1 || (int) $row->schema_version !== 1) {
            return 'VERSION';
        }
        $purpose = $payload['purpose'] ?? '';
        $inquiry = $purpose === self::INQUIRY_RECEIVED;
        $order = $purpose === self::ORDER_CREATED;
        $type = $order ? 'pc_order' : ($inquiry ? 'pc_inquiry' : 'business_market');
        if ((! $inquiry && ! $order && $purpose !== self::MARKET_AUDIT) || $row->event_type !== 'pc.'.$purpose) {
            return 'PURPOSE';
        }
        if (count($payload) !== 12 || ($payload['event_id'] ?? null) !== $row->event_id || ! Str::isUuid($row->event_id)
            || ($payload['aggregate_type'] ?? null) !== $type || $row->aggregate_type !== $type
            || ($payload['aggregate_id'] ?? null) !== (int) $row->aggregate_id
            || ($payload['aggregate_seq'] ?? null) !== (int) $row->aggregate_seq
            || ! is_string($payload['occurred_at'] ?? null) || ! is_string($payload['market'] ?? null)
            || ! is_string($payload['digest'] ?? null) || ! hash_equals(self::digest($payload), $payload['digest'])) {
            return 'FACT';
        }
        $market = $this->markets->find($payload['market']);
        if ($order) {
            if (! $market || ! RegionalModules::installed('pc.orders') || $payload['aggregate_seq'] !== 1
                || ! DB::table('pc_order_contexts')->where(['id' => $row->aggregate_id, 'market_id' => $market->id,
                    'ref' => $payload['ref'] ?? null])->exists()) {
                return 'FACT';
            }

            return $this->pin->eventAllowed($action, $market->code, $purpose) ? null : 'SCOPE';
        }
        if ($inquiry) {
            if (! $market || ! RegionalModules::installed('pc.inquiries') || $payload['aggregate_seq'] !== 1
                || ! DB::table('pc_inquiries')->where(['id' => $row->aggregate_id, 'market_id' => $market->id,
                    'ref' => $payload['ref'] ?? null, 'spam' => false])->exists()) {
                return 'FACT';
            }

            return $this->pin->eventAllowed($action, $market->code, $purpose) ? null : 'SCOPE';
        }
        if (! $market || (int) $market->id !== $payload['aggregate_id'] || $market->ref !== ($payload['ref'] ?? '')
            || $payload['aggregate_seq'] < 1 || (int) $market->policy_rev < $payload['aggregate_seq']) {
            return 'MARKET';
        }

        return $this->pin->eventAllowed($action, $market->code, $payload['purpose']) ? null : 'SCOPE';
    }

    public function apply(array $event): void
    {
        if ($event['purpose'] === self::ORDER_CREATED) {
            $this->audit->logOrFail('system', null, 'pc.order.created', 'pc_order', null, [
                'region' => $this->runtime->region, 'market' => $event['market'], 'ref' => $event['ref'],
                'event_id' => $event['event_id'], 'digest' => $event['digest'],
            ]);

            return;
        }
        if ($event['purpose'] === self::INQUIRY_RECEIVED) {
            $row = DB::table('pc_inquiries')->where(['id' => $event['aggregate_id'], 'ref' => $event['ref']])
                ->lockForUpdate()->first();
            Deployment::require($row !== null);
            if (! $row->deleted_at && ! $row->spam) {
                DB::table('pc_inquiry_notices')->insert(['inquiry_id' => $row->id, 'event_id' => $event['event_id'],
                    'created_at' => now('UTC')]);
            }

            return;
        }
        Deployment::require($event['purpose'] === self::MARKET_AUDIT);
        $this->audit->logOrFail('system', null, 'pc.market.policy_recorded', 'business_market', null, [
            'region' => $this->runtime->region, 'market' => $event['market'], 'ref' => $event['ref'],
            'policy_rev' => $event['aggregate_seq'], 'occurred_at' => $event['occurred_at'],
            'event_id' => $event['event_id'], 'digest' => $event['digest'],
        ]);
    }

    public function quarantine(string $reason, ?string $ref): void
    {
        $this->audit->logOrFail('system', null, 'pc.event.quarantined', 'business_outbox', null, [
            'region' => $this->runtime->region, 'reason' => $reason,
            'event_id' => $ref && Str::isUuid($ref) ? $ref : null,
        ]);
    }
}
