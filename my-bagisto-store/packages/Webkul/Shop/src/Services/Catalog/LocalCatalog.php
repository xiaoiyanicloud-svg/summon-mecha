<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\User\Models\Admin;

/** 本区映射只建未上架关系。原商品、平铺索引、价格和库存始终只读。 */
final class LocalCatalog
{
    public static function apply(Deployment $pin, string $json): array
    {
        Guard::check(getenv('PC_CATALOG_IMPORT', true) === 'true' && strlen($json) <= 16384
            && hash_equals((string) getenv('PC_CATALOG_INPUT_SHA256', true), hash('sha256', $json)));
        $here = AdminInstallation::forIntake($pin, true);
        $market = $here->markets[$here->region][0];
        $input = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        $mode = $input['mode'] ?? null;
        Guard::check(in_array($mode, ['submit', 'approve'], true) && ($input['market'] ?? null) === $market
            && ($input['region'] ?? null) === $here->region && MasterPayload::uuid($input['subject'] ?? null)
            && MasterPayload::uuid($input['ref'] ?? null));
        MasterPayload::fields($input, ['mode', 'market', 'region', 'subject', 'ref', $mode === 'submit' ? 'item' : 'digest']);

        return DB::transaction(static function () use ($here, $market, $input, $mode) {
            $link = DB::table('admin_identity_links')->where('subject', $input['subject'])->lockForUpdate()->first();
            $admin = $link ? Admin::query()->whereKey($link->admin_id)->lockForUpdate()->first() : null;
            if ($admin) {
                $admin->setRelation('role', $admin->role()->lockForUpdate()->first());
            }
            $actor = $admin ? AdminAccess::resolve($here, $admin) : null;
            $action = 'catalog.local.'.$mode;
            Guard::check($actor && $actor->subject === $input['subject'] && $actor->allows($here->region, $market, $action));
            $reviews = DB::table('local_catalog_reviews')->where('ref', $input['ref']);
            $row = (clone $reviews)->lockForUpdate()->first();
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            if ($mode === 'submit') {
                MasterPayload::valid(is_array($input['item']));
                $item = $input['item'];
                LocalProduct::validate($item);
                $data = ['schema' => 1, 'market' => $market, 'item' => $item];
                $hash = MasterPayload::digest($data);
                if ($row) {
                    Guard::check($row->applicant_ref === $actor->subject && $row->market_key === $market
                        && hash_equals($row->digest, $hash), 409, 'IDEMPOTENCY_CONFLICT');

                    return ['ref' => $row->ref, 'digest' => $hash, 'status' => $row->state, 'replayed' => true];
                }
                $reviews->insert(['ref' => $input['ref'], 'market_key' => $market, 'applicant_ref' => $actor->subject,
                    'proposal' => MasterPayload::encode($data), 'digest' => $hash, 'state' => 'pending',
                    'created_at' => $now, 'updated_at' => $now]);
                AdminAudit::append($actor->subject, $market, $action, 'mapping', $input['ref'], 'pending', null, (string) Str::uuid());

                return ['ref' => $input['ref'], 'digest' => $hash, 'status' => 'pending', 'replayed' => false];
            }

            Guard::check($row && $row->market_key === $market && $row->applicant_ref !== $actor->subject);
            $data = json_decode($row->proposal, true, 8, JSON_THROW_ON_ERROR);
            Guard::check($data['schema'] === 1 && $data['market'] === $market
                && hash_equals($row->digest, MasterPayload::digest($data)) && $input['digest'] === $row->digest,
                409, 'VERSION_CONFLICT');
            if ($row->state !== 'pending') {
                Guard::check($row->reviewer_ref === $actor->subject);
                $public = $row->link_id ? DB::table('local_catalog_links')->where('id', $row->link_id)->value('public_ref') : null;

                return ['ref' => $row->ref, 'public_ref' => $public, 'status' => $row->state, 'replayed' => true];
            }
            $item = $data['item'];
            $location = DB::table('local_catalog_links')->where(['local_kind' => 'product', 'local_id' => $item['local_id']]);
            $current = (clone $location)->lockForUpdate()->first();
            $why = null;
            try {
                Guard::check($item['version'] === (int) ($current->row_version ?? 0), 409, 'VERSION_CONFLICT');
                if ($current) {
                    Guard::check($current->origin === $item['origin'] && $current->master_uuid === $item['master_uuid']
                        && $current->source_sku_id === $item['source_sku_id']
                        && ($item['origin'] !== 'linked' || ($item['release_version'] >= $current->accepted_version
                            && $item['release_version'] > (int) $current->withdrawn_version)), 409, 'STATE_CONFLICT');
                }
                if ($item['master_uuid']) {
                    DB::table('master_releases')->where('master_uuid', $item['master_uuid'])
                        ->orderByDesc('version')->lockForUpdate()->first();
                }
                LocalProduct::verify($item, $market, $here->region);
            } catch (Guard $problem) {
                // 对单条不合格的资料隔离审批，不改动前版映射或其他商品。
                $why = $problem->reason;
            }
            $saved = null;
            if (! $why) {
                $attributes = ['origin' => $item['origin'], 'master_uuid' => $item['master_uuid'],
                    'accepted_version' => $item['release_version'], 'digest' => $item['digest'],
                    'source_sku_id' => $item['source_sku_id'], 'state' => 'unlisted', 'updated_at' => $now];
                if ($current) {
                    if ($item['release_version'] !== $current->accepted_version) {
                        $location->update($attributes + ['row_version' => $current->row_version + 1]);
                    }
                } else {
                    $location->insert($attributes + ['local_kind' => 'product', 'local_id' => $item['local_id'],
                        'public_ref' => (string) Str::uuid(), 'created_at' => $now]);
                }
                $saved = $location->sole();
            }
            $state = $why ? 'quarantined' : 'approved';
            $reviews->update(['state' => $state, 'reviewer_ref' => $actor->subject, 'link_id' => $saved?->id,
                'row_version' => $row->row_version + 1, 'updated_at' => $now]);
            AdminAudit::append($actor->subject, $market, $action, 'mapping', $row->ref, $state, $why, (string) Str::uuid());

            return ['ref' => $row->ref, 'public_ref' => $saved?->public_ref, 'status' => $state,
                'reason' => $why, 'replayed' => false];
        }, 3);
    }

    public static function listing(AdminAccess $actor, Request $request, ?string $ref): array
    {
        $market = $request->headers->get('X-Admin-Market', '');
        $here = $actor->installation;
        Guard::check($here->localCatalog(), 503, 'FEATURE_DISABLED');
        Guard::check($actor->allows($here->region, $market, 'catalog.master.read')
            && $actor->allows($here->region, $market, 'catalog.local.read')
            && hash_equals($actor->fingerprint(), (string) $request->headers->get('X-Admin-Scope')));
        $query = $request->query->all();
        $limit = $query['limit'] ?? '24';
        $q = $query['q'] ?? '';
        Guard::check(! array_diff(array_keys($query), ['source', 'q', 'limit', 'cursor', 'sort', 'state'])
            && in_array($query['source'] ?? null, ['linked', 'local_only'], true)
            && in_array($query['state'] ?? null, [null, 'unlisted', 'withdrawn'], true)
            && in_array($query['sort'] ?? 'newest', ['oldest', 'newest'], true)
            && is_string($limit) && preg_match('/^([1-9]|[1-3][0-9]|4[0-8])$/D', $limit)
            && is_string($q) && mb_strlen($q) <= 128 && is_string($query['cursor'] ?? '')
            && ($ref === null || count($query) === 1), 400, 'INVALID_REQUEST');
        $request->attributes->set('pc.market', (object) ['code' => $market]);
        $request->attributes->set('pc.locale', app()->getLocale());
        $approved = DB::table('local_catalog_reviews')->where(['market_key' => $market, 'state' => 'approved'])
            ->groupBy('link_id')->selectRaw('link_id, max(id) as review_id');
        $links = DB::table('local_catalog_links as l')->joinSub($approved, 'approved', 'approved.link_id', '=', 'l.id')
            ->join('local_catalog_reviews as r', 'r.id', '=', 'approved.review_id')
            ->join('products as p', 'l.local_id', '=', 'p.id')
            ->join('product_channels as pc', 'pc.product_id', '=', 'p.id')
            ->join('business_markets as m', 'm.channel_id', '=', 'pc.channel_id')
            ->where('m.code', $market)->where('l.origin', $query['source'])->where('l.local_kind', 'product');
        if ($ref) {
            $links->where('l.public_ref', $ref);
        }
        if (isset($query['state'])) {
            $links->where('l.state', $query['state']);
        }
        if ($q !== '') {
            $links->where(static fn ($s) => $s->where('p.sku', $q)->orWhere('l.source_sku_id', $q)
                ->orWhere('l.public_ref', $q)->orWhere('l.master_uuid', $q));
        }
        $revision = (clone $links)->selectRaw('sum(l.row_version) as rev, max(r.id) as stamp')->first();
        $cursor = new PcCursor($request, $actor->fingerprint(), 'local.v1.'.$revision->rev.'.'.$revision->stamp, $here->region);
        $last = $cursor->read($query['cursor'] ?? null);
        Guard::check($last !== null, 409, 'CURSOR_STALE');
        $asc = ($query['sort'] ?? 'newest') === 'oldest';
        if ($last) {
            $links->where('l.id', $asc ? '>' : '<', $last);
        }
        $rows = $links->orderBy('l.id', $asc ? 'asc' : 'desc')->limit((int) $limit + 1)
            ->get(['l.*', 'p.sku', 'r.proposal', 'r.digest as review_digest']);
        $items = [];
        foreach ($rows->take((int) $limit) as $row) {
            $data = json_decode($row->proposal, true, 8, JSON_THROW_ON_ERROR);
            $item = $data['item'];
            Guard::check($data['market'] === $market && $item['local_id'] === $row->local_id
                && hash_equals($row->review_digest, MasterPayload::digest($data)), 409, 'STATE_CONFLICT');
            $items[] = ['ref' => $row->public_ref, 'origin' => $row->origin, 'state' => $row->state,
                'sku' => $row->sku, 'source_sku_id' => $row->source_sku_id, 'version' => $row->row_version,
                'master_uuid' => $row->master_uuid, 'accepted_version' => $row->accepted_version,
                'withdrawn_version' => $row->withdrawn_version,
                'needs_review' => $row->sku !== $item['sku'] || $row->accepted_version !== $item['release_version']
                    || $row->digest !== $item['digest'] || $row->state === 'withdrawn'];
        }
        if ($ref) {
            Guard::check(count($items) === 1 && $items[0]['ref'] === $ref, 404, 'NOT_FOUND');

            return $items[0];
        }

        return ['items' => $items, 'next_cursor' => $rows->count() > (int) $limit
            ? $cursor->issue($rows[(int) $limit - 1]->id) : null];
    }
}
