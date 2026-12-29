<?php

declare(strict_types=1);

namespace Webkul\Admin\Services\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 只修改本区 PC 入口上限，不能在此写入库存、主体、价格、发布状态或交付资格。 */
final class AdminMarketFeatures
{
    private const FLAGS = ['display', 'consult', 'quote', 'order', 'fulfill'];

    private static function live(array $ids, bool $lock = false): array
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $areas = DB::table('service_areas')->whereIn('market_id', $ids)
            ->where('status', 'published')->where('valid_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $now));
        $base = DB::table('market_features')->whereIn('market_id', $ids)
            ->where(['area_key' => '*', 'entry' => 'pc', 'enabled' => 1])->where('effective_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
        if ($lock) {
            $areas->sharedLock();
            $base->sharedLock();
        }
        $valid = $wide = [];
        foreach ($areas->get(['market_id', 'area_code']) as $area) {
            $valid[$area->market_id][$area->area_code] = true;
        }
        foreach ($base->get(['market_id', 'entry', 'flow', 'feature']) as $row) {
            if ($row->entry === 'pc') {
                $wide[$row->market_id][$row->flow][$row->feature] = true;
            }
        }

        return [$valid, $wide, $now];
    }

    private static function block(AdminInstallation $installation, object $row, array $live): ?string
    {
        [$areas, $wide, $now] = $live;
        if ($row->entry !== 'pc' || ! in_array($row->flow, MarketDirectory::FLOWS, true)
            || ! in_array($row->feature, self::FLAGS, true)
            || json_decode((string) $row->value, true) !== ['schema' => 1]) {
            return 'unsupported';
        }
        if (! $installation->includesFeature($row->flow, $row->feature)) {
            return 'cap';
        }
        if ($row->status !== 'published') {
            return 'paused';
        }
        if ($row->effective_at > $now || ($row->expires_at && $row->expires_at <= $now)) {
            return 'outside_window';
        }
        if ($row->area_key !== '*') {
            if (empty($areas[$row->market_id][$row->area_key])) {
                return 'area_inactive';
            }
            if (empty($wide[$row->market_id][$row->flow][$row->feature])) {
                return 'market_off';
            }
        }
        if (! $row->seller_org_ref && in_array($row->feature, ['order', 'fulfill'], true)) {
            return 'missing_seller';
        }

        return null;
    }

    public static function annotate(AdminAccess $access, array $rows): array
    {
        $here = $access->installation;
        $edit = $here->canConfigure() && AdminAccess::registered('markets.update', 'market.configure');
        $live = self::live(array_unique(array_column($rows, 'market_id')));
        $items = [];
        foreach ($rows as $row) {
            Guard::check($access->allows($here->region, $row->code, 'market.read'));
            $reason = self::block($here, $row, $live);
            $data = (array) $row;
            unset($data['market_id'], $data['seller_org_ref'], $data['value']);
            $data['enabled'] = $row->enabled === null ? null : (bool) $row->enabled;
            $data['blocked'] = $reason;
            $data['can_enable'] = $reason === null;
            $data['editable'] = $edit && $reason !== 'unsupported'
                && $access->allows($here->region, $row->code, 'market.configure');
            $items[] = $data;
        }

        return $items;
    }

    public static function update(AdminAccess $actor, Request $request, string $ref, array $input): array
    {
        $here = $actor->installation;
        $code = $request->headers->get('X-Admin-Market', '');
        Guard::check($here->canConfigure(), 503, 'FEATURE_DISABLED');
        Guard::check(AdminAccess::registered('markets', 'market.read'));
        Guard::check($actor->allows($here->region, $code, 'market.read') && $actor->allows($here->region, $code, 'market.configure'));
        Guard::check(hash_equals($actor->fingerprint(), $request->headers->get('X-Admin-Scope', '')), 409, 'VERSION_CONFLICT');
        $area = $input['area_key'] ?? null;
        $flow = $input['flow'] ?? null;
        $flag = $input['feature'] ?? null;
        $version = $input['version'] ?? null;
        $enabled = $input['enabled'] ?? null;
        $reason = $input['reason'] ?? null;
        Guard::check(Str::isUuid($ref) && is_string($area) && preg_match('/^(?:\*|[A-Za-z0-9._-]{1,80})$/D', $area)
            && in_array($flow, MarketDirectory::FLOWS, true) && in_array($flag, self::FLAGS, true)
            && is_bool($enabled) && ($input['value'] ?? []) === ['schema' => 1]
            && (! array_key_exists('version', $input) || (is_int($version) && $version > 0))
            && count($input) === ($version ? 7 : 6)
            && in_array($reason, ['approval', 'suspension', 'supply_change', 'rollback'], true), 422, 'VALIDATION_FAILED');
        $market = DB::table('business_markets')->where(['code' => $code, 'ref' => $ref])->lockForUpdate()->first();
        Guard::check($market && $market->code === $code && $market->ref === $ref, 404, 'NOT_VISIBLE');
        $key = ['market_id' => $market->id, 'area_key' => $area, 'entry' => 'pc', 'flow' => $flow, 'feature' => $flag];
        $row = DB::table('market_features')->where($key)->lockForUpdate()->first();
        Guard::check(! $row || ($row->area_key === $area && $row->entry === 'pc' && $row->flow === $flow
            && $row->feature === $flag && json_decode($row->value, true) === ['schema' => 1]), 409, 'STATE_CONFLICT');

        return RegionalCommand::once($request, [$here->region, $code, $actor->subject], 'market.configure',
            [$ref, $area, $flow, $flag, $enabled, $version, $reason], static function () use (
                $request, $actor, $here, $market, $row, $key, $code, $area, $ref, $version, $enabled, $reason
            ) {
                Guard::check(($row ? (int) $row->row_version : null) === $version, 409, 'VERSION_CONFLICT');
                Guard::check(! $row || (bool) $row->enabled !== $enabled, 409, 'STATE_CONFLICT');
                $live = self::live([$market->id], true);
                $now = $live[2];
                $candidate = (object) ($key + [
                    'status' => $market->status, 'seller_org_ref' => $market->seller_org_ref,
                    'value' => json_encode(['schema' => 1]), 'effective_at' => $row->effective_at ?? $now,
                    'expires_at' => $row->expires_at ?? null,
                ]);
                Guard::check($row || $area === '*' || isset($live[0][$market->id][$area]), 404, 'NOT_VISIBLE');
                Guard::check(! $enabled || self::block($here, $candidate, $live) === null, 403, 'ACTION_DENIED');
                $next = ($version ?? 0) + 1;
                $values = ['enabled' => $enabled, 'changed_by' => $actor->adminId, 'updated_at' => $now, 'row_version' => $next];
                if ($row) {
                    Guard::check(DB::table('market_features')->where('id', $row->id)->where('row_version', $version)
                        ->update($values) === 1, 409, 'VERSION_CONFLICT');
                } else {
                    DB::table('market_features')->insert($key + $values + [
                        'value' => $candidate->value, 'effective_at' => $now, 'created_at' => $now,
                    ]);
                }
                $revision = (int) $market->policy_rev + 1;
                Guard::check(DB::table('business_markets')->where('id', $market->id)->where('policy_rev', $market->policy_rev)
                    ->update(['policy_rev' => $revision, 'updated_at' => $now]) === 1, 409, 'VERSION_CONFLICT');
                AdminAudit::append($actor->subject, $code, 'market.configure', 'market_feature', $ref,
                    $row ? 'changed' : 'created', $reason, $request->attributes->get('pc.request_id'), [
                        'flow' => $key['flow'], 'feature' => $key['feature'], 'area_key' => $area,
                        'region' => $here->region, 'previous_enabled' => $row && (bool) $row->enabled, 'enabled' => $enabled,
                        'before' => $version ?? 0, 'after' => $next, 'version' => $revision,
                    ]);

                return ['ref' => $ref, 'version' => $next, 'policy_rev' => $revision, 'enabled' => $enabled];
            });
    }
}
