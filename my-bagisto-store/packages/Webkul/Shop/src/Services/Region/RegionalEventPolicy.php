<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Support\Str;
use Webkul\Shop\Services\Ops\OperationLogger;

/** 只注册已有明确处理器的事件。区内执行和获准的跨区发布分开登记。 */
final readonly class RegionalEventPolicy
{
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
        if (($signal['purpose'] ?? '') !== self::MARKET_AUDIT) {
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
        if (($payload['purpose'] ?? '') !== self::MARKET_AUDIT || $row->event_type !== 'pc.'.self::MARKET_AUDIT) {
            return 'PURPOSE';
        }
        if (count($payload) !== 12 || ($payload['event_id'] ?? null) !== $row->event_id || ! Str::isUuid($row->event_id)
            || ($payload['aggregate_type'] ?? null) !== 'business_market' || $row->aggregate_type !== 'business_market'
            || ($payload['aggregate_id'] ?? null) !== (int) $row->aggregate_id
            || ($payload['aggregate_seq'] ?? null) !== (int) $row->aggregate_seq
            || ! is_string($payload['occurred_at'] ?? null) || ! is_string($payload['market'] ?? null)
            || ! is_string($payload['digest'] ?? null) || ! hash_equals(self::digest($payload), $payload['digest'])) {
            return 'FACT';
        }
        $market = $this->markets->find($payload['market']);
        if (! $market || (int) $market->id !== $payload['aggregate_id'] || $market->ref !== ($payload['ref'] ?? '')
            || $payload['aggregate_seq'] < 1 || (int) $market->policy_rev < $payload['aggregate_seq']) {
            return 'MARKET';
        }

        return $this->pin->eventAllowed($action, $market->code, $payload['purpose']) ? null : 'SCOPE';
    }

    public function apply(array $event): void
    {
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
