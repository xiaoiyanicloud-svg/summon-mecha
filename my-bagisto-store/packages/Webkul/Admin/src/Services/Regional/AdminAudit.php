<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionRuntime;

final class AdminAudit
{
    public static function append(string $subject, string $market, string $action, string $type, ?string $ref,
        string $result, ?string $reason, string $requestId, array $detail = [], ?string $eventRef = null): string
    {
        Deployment::require(Str::isUuid($subject) && Str::isUuid($requestId)
            && ($ref === null || Str::isUuid($ref)) && preg_match('/^[a-z][a-z0-9-]{1,47}$/D', $market)
            && ($reason === null || preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $reason)));
        $detail['region'] ??= $detail['target'] ?? (app()->bound(RegionRuntime::class) ? app(RegionRuntime::class)->region : 'CN');
        foreach ($detail as $key => $value) {
            if ($action === 'market.configure' && in_array($key, ['area_key', 'flow', 'feature'], true)) {
                Deployment::require(is_string($value) && match ($key) {
                    'area_key' => (bool) preg_match('/^(?:\*|[A-Za-z0-9._-]{1,80})$/D', $value),
                    'flow' => in_array($value, \Webkul\Shop\Services\Region\MarketDirectory::FLOWS, true),
                    'feature' => in_array($value, ['display', 'consult', 'quote', 'order', 'fulfill'], true),
                });
                continue;
            }
            Deployment::require(in_array($key, ['region', 'before', 'after', 'version', 'generation', 'removed',
                'previous_enabled', 'enabled', 'added', 'grant_version', 'auth_version', 'replayed', 'count', 'source', 'target'], true)
                && (is_int($value) || is_bool($value) || in_array($value, ['CN', 'INTL'], true)));
        }
        $event = $eventRef ?? (string) Str::uuid();
        Deployment::require(Str::isUuid($event));
        DB::table('admin_region_audits')->insert([
            'event_ref' => $event, 'subject' => $subject, 'market_key' => $market,
            'action' => $action, 'target_type' => $type, 'target_ref' => $ref, 'result' => $result,
            'reason' => $reason, 'request_id' => $requestId, 'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'detail' => json_encode(['schema' => 1] + $detail, JSON_THROW_ON_ERROR),
        ]);

        return $event;
    }

    /** 审计按动作归属区及市场双重过滤，过滤先于游标和投影。未登记归属的旧记录不推断。 */
    public static function listing(AdminAccess $actor, Request $request): array
    {
        $params = $request->query->all();
        $query = self::query($actor, $params);
        $limit = (int) ($params['limit'] ?? 25);
        $cursor = new PcCursor($request, $actor->fingerprint(), 'staff.audit.v1', $actor->installation->region);
        $last = $cursor->read($params['cursor'] ?? null);
        Guard::check($last !== null, 409, 'CURSOR_STALE');
        $rows = $query->where('id', '>', $last)->orderBy('id')->limit($limit + 1)->get();
        $items = [];
        foreach ($rows->take($limit) as $row) {
            $items[] = self::project($row);
            $last = (int) $row->id;
        }

        return ['items' => $items, 'next_cursor' => $rows->count() > (int) $limit ? $cursor->issue($last) : null];
    }

    public static function query(AdminAccess $actor, array $params): \Illuminate\Database\Query\Builder
    {
        Guard::check($actor->installation->grantsEnabled(), 503, 'FEATURE_DISABLED');
        $region = $params['target_region'] ?? $actor->installation->region;
        $market = $params['market'] ?? null;
        $limit = $params['limit'] ?? '25';
        $action = $params['action'] ?? '';
        $id = $params['request_id'] ?? '';
        $ref = $params['q'] ?? '';
        Guard::check(! array_diff(array_keys($params), ['market', 'target_region', 'limit', 'cursor', 'action', 'from',
            'to', 'request_id', 'sort', 'q']) && is_string($market) && is_string($region) && is_string($limit)
            && ($params['sort'] ?? 'oldest') === 'oldest' && is_string($params['cursor'] ?? '')
            && preg_match('/^(?:[1-9]|[1-4][0-9]|50)$/D', $limit) && ($id === '' || Str::isUuid($id))
            && ($ref === '' || Str::isUuid($ref))
            && is_string($action) && ($action === '' || preg_match('/^[a-z][a-z0-9_.-]{1,95}$/D', $action)),
            400, 'INVALID_REQUEST');
        Guard::check($actor->allows($region, $market, 'regional.audit'));
        $zone = new DateTimeZone('UTC');
        $times = [];
        foreach (['from', 'to'] as $name) {
            $date = $params[$name] ?? '';
            Guard::check(is_string($date) && strlen($date) === 10, 400, 'INVALID_REQUEST');
            $time = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
            Guard::check($time && $time->format('Y-m-d') === $date, 400, 'INVALID_REQUEST');
            $times[$name] = $time;
        }
        Guard::check($times['from'] <= $times['to'] && $times['to'] < $times['from']->modify('+31 days'), 400, 'INVALID_REQUEST');
        return DB::table('admin_region_audits')->where('detail->region', $region)->where('market_key', $market)
            ->where('occurred_at', '>=', $times['from'])->where('occurred_at', '<', $times['to']->modify('+1 day'))
            ->when($id !== '', fn ($q) => $q->where('request_id', $id))
            ->when($ref !== '', fn ($q) => $q->where('event_ref', $ref))
            ->when($action !== '', fn ($q) => $q->where('action', $action));
    }

    public static function project(object $row): array
    {
        $market = $row->market_key;
        $detail = json_decode($row->detail, true, 8, JSON_THROW_ON_ERROR);
        return [
            'ref' => $row->event_ref, 'action' => $row->action, 'target' => $row->target_type,
            'region' => $detail['region'], 'market' => $market, 'result' => $row->result, 'reason' => $row->reason,
            'version' => $detail['auth_version'] ?? $detail['version'] ?? null,
            'area_key' => $detail['area_key'] ?? null, 'flow' => $detail['flow'] ?? null, 'feature' => $detail['feature'] ?? null,
            'before' => $detail['before'] ?? null, 'after' => $detail['after'] ?? null,
            'previous_enabled' => $detail['previous_enabled'] ?? null, 'enabled' => $detail['enabled'] ?? null,
            'occurred_at' => str_replace(' ', 'T', $row->occurred_at).'Z', 'request_id' => $row->request_id,
        ];
    }
}
