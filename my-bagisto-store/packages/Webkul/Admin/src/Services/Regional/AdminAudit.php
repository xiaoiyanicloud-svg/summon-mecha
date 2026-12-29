<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Region\Deployment;

final class AdminAudit
{
    public static function append(string $subject, string $market, string $action, string $type, ?string $ref,
        string $result, ?string $reason, string $requestId, array $detail = []): string
    {
        Deployment::require(Str::isUuid($subject) && Str::isUuid($requestId)
            && ($ref === null || Str::isUuid($ref)) && preg_match('/^[a-z][a-z0-9-]{1,47}$/D', $market)
            && ($reason === null || preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $reason)));
        foreach ($detail as $key => $value) {
            Deployment::require(in_array($key, ['region', 'before', 'after', 'version', 'generation', 'removed',
                'added', 'grant_version', 'auth_version', 'replayed', 'count', 'source', 'target'], true)
                && (is_int($value) || is_bool($value) || in_array($value, ['CN', 'INTL'], true)));
        }
        $event = (string) Str::uuid();
        DB::table('admin_region_audits')->insert([
            'event_ref' => $event, 'subject' => $subject, 'market_key' => $market,
            'action' => $action, 'target_type' => $type, 'target_ref' => $ref, 'result' => $result,
            'reason' => $reason, 'request_id' => $requestId, 'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'detail' => json_encode(['schema' => 1] + $detail, JSON_THROW_ON_ERROR),
        ]);

        return $event;
    }
}
