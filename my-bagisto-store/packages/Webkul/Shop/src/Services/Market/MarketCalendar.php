<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\SceneAssetGuard;
use Webkul\Shop\Services\Scenes\SceneResourceService;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

/** 本区已批准的资源组合。原场景表继续持有每项资源、班次、返还和预约事实。 */
final class MarketCalendar
{
    public static function register(AdminAccess $actor, object $market, array $data): array
    {
        Guard::check(RegionalModules::installed('market.calendars'), 503, 'FEATURE_DISABLED');
        Shape::fields($data, ['source_ref', 'approval_ref', 'version', 'valid_until', 'before_minutes', 'after_minutes', 'members']);
        Shape::valid(Shape::uuid($data['source_ref']) && Shape::uuid($data['approval_ref'])
            && is_int($data['version']) && $data['version'] >= 0 && is_array($data['members'])
            && array_is_list($data['members']) && count($data['members']) > 0 && count($data['members']) <= 128);
        foreach (['before_minutes', 'after_minutes'] as $key) {
            Shape::valid(is_int($data[$key]) && $data[$key] >= 0 && $data[$key] <= 10080);
        }
        $now = PartnerRules::now();
        $until = PartnerRules::date($data['valid_until']);
        $source = DB::table('market_supply_sources')->where(['market_id' => $market->id, 'ref' => $data['source_ref']])
            ->lockForUpdate()->first();
        Guard::check($source && $source->status === 'approved' && $source->ref === $data['source_ref']
            && $until > $now && $source->valid_until >= $until, 409, 'SOURCE_INELIGIBLE');
        $previous = self::latest($market, $source);
        Guard::check(($previous->version ?? 0) === $data['version'], 409, 'VERSION_CONFLICT');
        $cap = DB::table('partner_capabilities')->where(['market_id' => $market->id, 'id' => $source->capability_id])
            ->sharedLock()->first();
        Guard::check($cap && $cap->status === 'approved' && $cap->valid_to >= $until, 409, 'CAPABILITY_INACTIVE');
        $area = DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $cap->area_id])->sharedLock()->first();
        Guard::check($area && $area->status === 'published', 409, 'AREA_INACTIVE');
        $limits = json_decode($cap->limits, true, 6, JSON_THROW_ON_ERROR);
        $product = DB::table('local_catalog_links')->where('id', $source->link_id)->value('local_id');
        $entries = [];
        $verified = ['operator' => [], 'accessory' => []];
        foreach ($data['members'] as $input) {
            Shape::fields($input, ['resource_no', 'version', 'identity_hash', 'role_ref']);
            Shape::valid(is_string($input['resource_no']) && preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $input['resource_no'])
                && is_string($input['identity_hash']) && preg_match('/^[a-f0-9]{64}$/D', $input['identity_hash'])
                && is_int($input['version']) && $input['version'] > 0);
        }
        $members = $data['members'];
        usort($members, static fn ($a, $b) => strcmp($a['resource_no'], $b['resource_no']));
        foreach ($members as $input) {
            $r = DB::table('scene_resources')->where('resource_no', $input['resource_no'])->lockForUpdate()->first();
            Guard::check($r && ! isset($entries[$r->id]) && $r->resource_no === $input['resource_no']
                && $r->identity_hash === $input['identity_hash'] && $r->row_version === $input['version']
                && $r->state === 'ready' && $r->city === $area->city_code && $r->timezone === $area->timezone
                && $r->verified_at && $r->verified_at <= $now && $r->verified_by && $r->created_by
                && $r->verified_by !== $r->created_by && $r->verification_reference && $r->verification_expires_at > $now,
                409, 'RESOURCE_UNVERIFIED');
            if ($r->kind === 'robot') {
                Guard::check($r->product_id === $product && $r->binding_id && $input['role_ref'] === null,
                    409, 'RESOURCE_UNVERIFIED');
            } else {
                Guard::check(isset($verified[$r->kind]) && Shape::uuid($input['role_ref']), 409, 'RESOURCE_UNVERIFIED');
                $verified[$r->kind][] = $input['role_ref'];
            }
            $table = DB::table('market_resource_links')->where('resource_id', $r->id);
            $link = (clone $table)->lockForUpdate()->first();
            if (! $link) {
                Guard::check(! DB::table('scene_reservations')->where('resource_id', $r->id)
                    ->whereIn('state', ['confirmed', 'held'])->lockForUpdate()->first(), 409, 'RESOURCE_UNASSIGNED');
                $table->insert(['market_id' => $market->id, 'resource_id' => $r->id, 'source_id' => $source->id, 'kind' => $r->kind,
                    'ref' => (string) Str::uuid(), 'identity_hash' => $r->identity_hash, 'created_at' => $now]);
                $link = $table->first();
            }
            Guard::check($link && $link->market_id === $market->id && $link->kind === $r->kind
                && hash_equals($link->identity_hash, $r->identity_hash), 409, 'RESOURCE_UNASSIGNED');
            $entries[$r->id] = ['ref' => $link->ref, 'revision' => $r->row_version, 'kind' => $r->kind,
                'role_ref' => $input['role_ref']];
        }
        foreach (['operator' => 'staff_refs', 'accessory' => 'parts_refs'] as $kind => $key) {
            sort($verified[$kind]);
            sort($limits[$key]);
            Guard::check($verified[$kind] === $limits[$key], 409, 'RESOURCE_INCOMPLETE');
        }
        ksort($entries, SORT_NUMERIC);
        $version = $data['version'] + 1;
        $ref = (string) Str::uuid();
        $manifest = ['members' => array_values($entries), 'before' => $data['before_minutes'], 'after' => $data['after_minutes'],
            'source_ref' => $source->ref, 'capability_ref' => $cap->ref, 'area_ref' => $area->ref,
            'valid_until' => $until, 'version' => $version, 'market' => $market->code];
        DB::table('market_calendars')->insert(['market_id' => $market->id, 'source_id' => $source->id,
            'ref' => $ref, 'approval_ref' => $data['approval_ref'], 'version' => $version, 'manifest' => Shape::encode($manifest),
            'digest' => Shape::digest($manifest), 'entered_by' => $actor->subject, 'valid_until' => $until, 'created_at' => $now]);

        return ['ref' => $ref, 'version' => $version, 'status' => 'recorded'];
    }

    private static function latest(object $market, object $source): ?object
    {
        return DB::table('market_calendars')->where(['market_id' => $market->id, 'source_id' => $source->id])
            ->orderByDesc('version')->sharedLock()->first();
    }

    public static function members(object $market, object $source): array
    {
        $record = self::latest($market, $source);
        Guard::check($record !== null, 409, 'SCHEDULE_MISSING');
        $manifest = json_decode($record->manifest, true, 8, JSON_THROW_ON_ERROR);
        $expiry = $manifest['valid_until'];
        // The approved manifest uses whole seconds. MySQL DATETIME(6) returns six fractional digits.
        $sameExpiry = $record->valid_until === $expiry || $record->valid_until === $expiry.'.000000';
        Guard::check(hash_equals($record->digest, Shape::digest($manifest)) && $manifest['market'] === $market->code
            && $manifest['source_ref'] === $source->ref && $sameExpiry
            && $manifest['version'] === $record->version, 409, 'RESOURCE_UNVERIFIED');
        $expected = array_column($manifest['members'], null, 'ref');
        $links = DB::table('market_resource_links')->where('market_id', $market->id)->whereIn('ref', array_keys($expected))
            ->orderBy('resource_id')->sharedLock()->get();
        Guard::check($links->count() === count($manifest['members']), 409, 'RESOURCE_UNASSIGNED');

        return [$manifest, $links, $expected];
    }

    public static function key(object $source, object $member): object
    {
        return (object) ['market_id' => $source->market_id, 'sku_kind' => 'scene_resource',
            'sku_id' => $member->resource_id, 'ref' => $member->ref];
    }

    public static function linked(object $market, object $source): array
    {
        if (! self::latest($market, $source)) {
            return [];
        }
        [, $links] = self::members($market, $source);
        $items = [];
        foreach ($links as $link) {
            $items[] = StockSource::policy($market, self::key($source, $link))
                + ['kind' => $link->kind, 'review_count' => self::reviewCount($link->resource_id)];
        }

        return $items;
    }

    public static function reviewCount(int $resourceId): int
    {
        return \Webkul\Shop\Services\Pc\Orders\RentalAllocations::count($resourceId)
            + DB::table('scene_reservations')->where('resource_id', $resourceId)->whereNull('returned_at')
            ->where(fn ($q) => $q->where('state', 'confirmed')->orWhere(fn ($h) => $h->where('state', 'held')
                ->where('hold_expires_at', '>', PartnerRules::now())))->count();
    }

    /** 仅在调用方本区事务内核算。申请占用时须在写预约之前在同一事务再次调用。 */
    public static function inspect(object $market, array $facts, string $start, int $days, int $quantity): array
    {
        Guard::check(DB::transactionLevel() > 0 && $quantity > 0 && $quantity <= $facts['authority']['max_units']
            && in_array($market->code, explode(',', (string) getenv('PC_CALENDAR_MARKETS', true)), true)
            && RegionalModules::installed('market.calendars') && config('scenes.workflow_enabled', true)
            && config('scenes.reservations_enabled', false), 503, 'SCHEDULE_DISABLED');
        $source = $facts['source'];
        Guard::check($market->id === $source->market_id && ! StockSource::policy($market, $source)['paused'],
            409, 'RESOURCE_PAUSED');
        [$manifest, $links, $expected] = self::members($market, $source);
        $area = $facts['area'];
        Guard::check($manifest['capability_ref'] === $facts['cap']->ref && $manifest['area_ref'] === $area->ref,
            409, 'RESOURCE_UNVERIFIED');
        $schedule = RentalWindow::days($area->timezone, $start, $days, $manifest['before'], $manifest['after']);
        $now = PartnerRules::now();
        $deadline = min($manifest['valid_until'], $source->valid_until, PartnerRules::date($facts['authority']['valid_to']));
        Guard::check($schedule['occupies_from'] > $now && $deadline >= $schedule['occupies_until'], 409, 'SCHEDULE_OUTSIDE');

        // 与旧场景锁序一致。按绑定编号锁定实物，再锁升序资源父行，最后读取占用。
        $bindings = DB::table('scene_resources')->whereIn('id', $links->pluck('resource_id'))->where('kind', 'robot')
            ->orderBy('binding_id')->pluck('binding_id', 'id');
        $clear = [];
        foreach ($bindings as $id => $binding) {
            try {
                app(SceneAssetGuard::class)->forScene((int) $binding);
                $clear[$id] = $binding;
            } catch (SceneWorkflowException $e) {
                $clear[$id] = null;
            }
        }
        $parents = [];
        foreach ($links as $link) {
            $parents[$link->resource_id] = DB::table('scene_resources')->where('id', $link->resource_id)->lockForUpdate()->first();
        }
        $robots = 0;
        $selection = [];
        $resources = app(SceneResourceService::class);
        foreach ($links as $link) {
            $r = $parents[$link->resource_id];
            $member = $expected[$link->ref];
            $policy = StockSource::policy($market, self::key($source, $link));
            $robot = $link->kind === 'robot';
            $ready = $r && $r->identity_hash === $link->identity_hash && $r->row_version === $member['revision']
                && $r->kind === $link->kind && ! $policy['paused'] && $r->verified_at <= $now
                && (! $robot || ($r->binding_id && ($clear[$r->id] ?? null) === $r->binding_id));
            if ($ready) {
                try {
                    $interval = $resources->interval($r, $schedule, $area->city_code);
                    $ready = $interval['occupies_from'] > $now && $interval['occupies_until'] <= $deadline
                        && ! self::unavailable($r, $interval, $now);
                } catch (SceneWorkflowException $e) {
                    $ready = false;
                }
            }
            if ($robot && (! $ready || $robots >= $quantity)) {
                continue;
            }
            Guard::check($ready, 409, 'SCHEDULE_CONFLICT');
            if ($robot) {
                $robots++;
            }
            $selection[] = ['id' => $r->id, 'ref' => $link->ref, 'revision' => $r->row_version, 'pause_version' => $policy['version'],
                'kind' => $r->kind, 'interval' => $interval];
        }
        Guard::check($robots === $quantity && count($selection) > $robots, 409, 'SCHEDULE_INCOMPLETE');

        return ['schedule' => $schedule, 'members' => $selection, 'version' => $manifest['version'],
            'evidence' => Shape::digest([$selection, $schedule, $manifest['version']])];
    }

    private static function unavailable(object $resource, array $interval, string $now): bool
    {
        if (\Webkul\Shop\Services\Pc\Orders\RentalAllocations::blocked($resource, $interval)) {
            return true;
        }
        $reservations = DB::table('scene_reservations')->where('resource_id', $resource->id);
        if (in_array($resource->kind, ['robot', 'accessory'], true) && (clone $reservations)
            ->where('state', 'confirmed')->where('occupies_until', '<=', $now)->whereNull('returned_at')
            ->lockForUpdate()->first(['id'])) {
            return true;
        }

        return (bool) $reservations->where('occupies_from', '<', $interval['occupies_until'])
            ->where('occupies_until', '>', $interval['occupies_from'])
            ->where(fn ($q) => $q->where('state', 'confirmed')->orWhere(fn ($h) => $h->where('state', 'held')
                ->where('hold_expires_at', '>', $now)))->lockForUpdate()->first(['id']);
    }
}
