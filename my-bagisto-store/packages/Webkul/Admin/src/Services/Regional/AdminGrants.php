<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class AdminGrants
{
    public const REASONS = ['role_change', 'market_change', 'leave', 'review', 'suspension'];

    public static function actions(array $actions): array
    {
        Guard::check(array_is_list($actions) && count($actions) <= 128, 422, 'VALIDATION_FAILED');
        foreach ($actions as $item) {
            Guard::check(is_string($item) && preg_match('/^[a-z][a-z0-9_.-]{1,95}$/D', $item), 422, 'VALIDATION_FAILED');
        }
        Guard::check(count(array_unique($actions)) === count($actions) && (! $actions || in_array('regional.enter', $actions, true)),
            422, 'VALIDATION_FAILED');
        sort($actions);

        return $actions;
    }

    public static function listing(AdminAccess $actor, Request $request): array
    {
        Guard::check($actor->installation->grantsEnabled(), 503, 'FEATURE_DISABLED');
        $query = $request->query->all();
        $region = $query['target_region'] ?? $actor->installation->region;
        $market = $query['market'] ?? null;
        $limit = $query['limit'] ?? '25';
        $search = $query['q'] ?? '';
        Guard::check(! array_diff(array_keys($query), ['market', 'target_region', 'limit', 'cursor', 'q', 'sort'])
            && ($query['sort'] ?? 'oldest') === 'oldest' && is_string($region) && is_string($market)
            && is_string($limit) && preg_match('/^(?:[1-9]|[1-4][0-9]|50)$/D', $limit)
            && is_string($query['cursor'] ?? '') && is_string($search)
            && ($search === '' || Str::isUuid($search)), 400, 'INVALID_REQUEST');
        Guard::check($actor->allows($region, $market, 'regional.grants.read'));
        $cursor = new PcCursor($request, $actor->fingerprint(), 'staff.v1', $actor->installation->region);
        $last = $cursor->read($query['cursor'] ?? null);
        Guard::check($last !== null, 409, 'CURSOR_STALE');
        $rows = DB::table('admin_region_grants')->where('market_key', $market)->where('target_region', $region)
            ->where('id', '>', $last)->when($search !== '', fn ($q) => $q->where('subject', $search))
            ->orderBy('id')->limit((int) $limit + 1)->get();
        $more = $rows->count() > (int) $limit;
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $items = [];
        $own = $actor->scopes[$region][$market]['actions'];
        foreach ($rows->take((int) $limit) as $row) {
            $actions = self::actions(json_decode($row->permissions, true, 8, JSON_THROW_ON_ERROR)['actions'] ?? []);
            $active = ! $row->revoked_at && $row->valid_from <= $now && (! $row->expires_at || $row->expires_at > $now);
            $items[] = [
                'ref' => $row->ref, 'subject' => $row->subject, 'target_region' => $region,
                'market_scope' => [$market], 'version' => (int) $row->grant_version, 'actions' => $actions,
                'valid_from' => $row->valid_from, 'expires_at' => $row->expires_at,
                'status' => $row->revoked_at ? 'revoked' : ($active ? 'active' : 'inactive'),
                'editable' => $active && $actor->subject !== $row->subject
                    && ! array_diff($actions, $own) && in_array('regional.grants.write', $own, true),
            ];
            $last = (int) $row->id;
        }

        return ['items' => $items, 'next_cursor' => $more ? $cursor->issue($last) : null, 'allowed_actions' => $own];
    }

    public static function update(AdminAccess $actor, Request $request, string $ref, array $input): array
    {
        Guard::check($actor->installation->grantsEnabled(), 503, 'FEATURE_DISABLED');
        $region = $input['target_region'] ?? null;
        $scope = $input['market_scope'] ?? null;
        $reason = $input['reason'] ?? null;
        $version = $input['version'] ?? null;
        Guard::check(Str::isUuid($ref) && count($input) === 5 && in_array($region, ['CN', 'INTL'], true)
            && is_array($scope) && array_is_list($scope) && count($scope) === 1 && is_string($scope[0])
            && is_array($input['actions'] ?? null) && is_int($version) && $version >= 1
            && in_array($reason, self::REASONS, true), 422, 'VALIDATION_FAILED');
        $market = $scope[0];
        Guard::check($actor->allows($region, $market, 'regional.grants.write') && $actor->allows($region, $market, 'regional.grants.read'));
        $actions = self::actions($input['actions']);
        $own = $actor->scopes[$region][$market]['actions'];
        Guard::check(! array_diff($actions, $own));
        $row = DB::table('admin_region_grants')->where([
            'ref' => $ref, 'target_region' => $region, 'market_key' => $market,
        ])->lockForUpdate()->first();
        Guard::check($row && $row->ref === $ref, 404, 'NOT_VISIBLE');
        Guard::check($actor->subject !== $row->subject);
        $old = self::actions(json_decode($row->permissions, true, 8, JSON_THROW_ON_ERROR)['actions'] ?? []);
        Guard::check(! array_diff($old, $own));
        $link = DB::table('admin_identity_links')->where('subject', $row->subject)->lockForUpdate()->first();
        Guard::check($link && (int) $link->admin_id !== $actor->adminId && $link->issuer === $actor->installation->issuer);
        $principal = [$actor->installation->region, $region, $market, $actor->subject];
        $intent = [$ref, $region, $market, $actions, $reason, $version];

        return RegionalCommand::once($request, $principal, 'regional.grants.write', $intent,
            static function () use ($row, $actor, $market, $region, $actions, $old, $reason, $version, $ref, $request, $link) {
                $now = now('UTC')->format('Y-m-d H:i:s.u');
                Guard::check((int) $row->grant_version === $version, 409, 'VERSION_CONFLICT');
                Guard::check(! $row->revoked_at && $row->valid_from <= $now && (! $row->expires_at || $row->expires_at > $now)
                    && $link->status === 'active' && ! $link->revoked_at && $actions !== $old, 409, 'STATE_CONFLICT');
                if (array_diff($actions, $old)) {
                    $until = DB::table('admin_region_grants')->where(['subject' => $actor->subject, 'market_key' => $market,
                        'target_region' => $region])->value('expires_at');
                    Guard::check(! $until || ($row->expires_at && $row->expires_at <= $until));
                }
                $values = ['approved_by' => $actor->adminId, 'grant_version' => $version + 1];
                if ($actions) {
                    $values['permissions'] = json_encode(['schema' => 1, 'actions' => $actions], JSON_THROW_ON_ERROR);
                } else {
                    $values['revoked_at'] = $now;
                }
                Guard::check(DB::table('admin_region_grants')->where('id', $row->id)->where('grant_version', $version)
                    ->whereNull('revoked_at')->update($values) === 1, 409, 'VERSION_CONFLICT');
                DB::table('admin_identity_links')->where('id', $link->id)->increment('auth_version');
                $revoked = AdminTickets::invalidate($link->subject);
                AdminAudit::append($actor->subject, $market, 'regional.grants.write', 'grant', $ref,
                    $actions ? 'changed' : 'revoked', $reason, $request->attributes->get('pc.request_id'), [
                        'region' => $region, 'before' => $version, 'after' => $version + 1,
                        'added' => count(array_diff($actions, $old)), 'removed' => count(array_diff($old, $actions)),
                        'auth_version' => (int) $link->auth_version + 1, 'count' => $revoked,
                    ]);

                return ['ref' => $ref, 'status' => $actions ? 'active' : 'revoked', 'version' => $version + 1];
            });
    }
}
