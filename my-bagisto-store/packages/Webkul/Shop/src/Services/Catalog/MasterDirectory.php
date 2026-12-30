<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class MasterDirectory
{
    public static function authorize(AdminAccess $actor, Request $request, string $action = 'read'): string
    {
        $install = $actor->installation;
        $market = $install->masterMarket();
        Guard::check($market !== null, 503, 'FEATURE_DISABLED');
        Guard::check($actor->allows($install->region, $market, 'catalog.master.read')
            && $actor->allows($install->region, $market, 'catalog.master.'.$action)
            && $request->headers->get('X-Admin-Market') === $market
            && hash_equals($actor->fingerprint(), (string) $request->headers->get('X-Admin-Scope')));
        $request->attributes->set('pc.market', (object) ['code' => $market]);
        $request->attributes->set('pc.locale', app()->getLocale());

        return $market;
    }

    public static function listing(AdminAccess $actor, Request $request, ?string $ref = null): array
    {
        if (in_array($request->query->all()['source'] ?? null, ['linked', 'local_only'], true)) {
            return LocalCatalog::listing($actor, $request, $ref);
        }
        $market = self::authorize($actor, $request);
        $params = $request->query->all();
        $limit = $params['limit'] ?? '24';
        $search = $params['q'] ?? '';
        $source = $params['source'] ?? null;
        $state = $params['state'] ?? null;
        $sort = $params['sort'] ?? 'newest';
        Guard::check(! array_diff(array_keys($params), ['cursor', 'limit', 'q', 'source', 'state', 'sort'])
            && is_string($limit) && preg_match('/^([1-9]|[1-3][0-9]|4[0-8])$/D', $limit)
            && is_string($search) && mb_strlen($search) <= 120 && ! preg_match('/[\p{C}]/u', $search)
            && ($source === null || in_array($source, MasterDrafts::SOURCES, true))
            && in_array($state, [null, 'pending', 'frozen', 'published', 'withdrawn'], true)
            && is_string($params['cursor'] ?? '') && in_array($sort, ['oldest', 'newest'], true)
            && ($ref === null || ! $params), 400, 'INVALID_REQUEST');

        return DB::transaction(static function () use ($actor, $request, $market, $ref, $params, $source, $state, $search, $sort, $limit) {
            $base = DB::table('master_records')->where('market_key', $market);
            if ($ref !== null) {
                $record = $base->where('master_uuid', $ref)->first();
                Guard::check($record && $record->master_uuid === $ref, 404, 'NOT_FOUND');

                return self::views(collect([$record]), true, $actor)[0];
            }
            $rev = (string) (clone $base)->sum('row_version');
            $cursor = new PcCursor($request, $actor->fingerprint(), 'masters-v1.'.$rev, $actor->installation->region);
            $last = $cursor->read($params['cursor'] ?? null);
            Guard::check($last !== null, 409, 'CURSOR_STALE');
            if ($source) {
                $base->where('source_key', 'like', $source.':%');
            }
            if ($state) {
                $base->where('status', $state);
            }
            if ($search !== '') {
                $base->where(static function ($q) use ($search) {
                    if (preg_match('/^[a-zA-Z0-9:-]+$/D', $search)) {
                        $q->where('master_uuid', $search)->orWhere('source_key', $search)->orWhere('kind', $search);
                    }
                    $q->orWhereExists(static function ($sub) use ($search) {
                        $sub->selectRaw('1')->from('master_drafts as d')->whereColumn('d.record_id', 'master_records.id')
                            ->whereRaw('d.id = (select max(latest.id) from master_drafts latest where latest.record_id = d.record_id)')
                            ->where(static function ($names) use ($search) {
                                foreach (MasterPayload::LOCALES as $locale) {
                                    $names->orWhereRaw("locate(?, json_unquote(json_extract(d.payload, '$.titles.$locale'))) > 0", [$search]);
                                }
                            });
                    });
                });
            }
            if ($last) {
                $base->where('id', $sort === 'newest' ? '<' : '>', $last);
            }
            $rows = $base->orderBy('id', $sort === 'newest' ? 'desc' : 'asc')->limit((int) $limit + 1)->get();
            $batch = $rows->take((int) $limit);

            return ['items' => self::views($batch, false, $actor), 'next_cursor' => $rows->count() > (int) $limit
                ? $cursor->issue((int) $batch->last()->id) : null];
        });
    }

    public static function checked(object $draft, object $record): array
    {
        $data = MasterPayload::normalize(json_decode($draft->payload, true, 12, JSON_THROW_ON_ERROR));
        Guard::check($data['master_uuid'] === $record->master_uuid && $data['kind'] === $record->kind
            && $data['version'] === (int) $draft->base_version + 1 && hash_equals($draft->digest, MasterPayload::digest($data)),
            409, 'VERSION_CONFLICT');

        return $data;
    }

    private static function views($rows, bool $detail, AdminAccess $actor): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $last = DB::table('master_drafts')->whereIn('record_id', $rows->pluck('id'))
            ->groupBy('record_id')->selectRaw('max(id) as last_id');
        $drafts = DB::table('master_drafts')->whereIn('id', $last)->get()->keyBy('record_id');
        $releases = DB::table('master_releases')->whereIn('master_uuid', $rows->pluck('master_uuid'));
        if (! $detail) {
            $releases->whereIn('id', DB::table('master_releases')->whereIn('master_uuid', $rows->pluck('master_uuid'))
                ->groupBy('master_uuid')->selectRaw('max(id) as last_id'));
        }
        $releases = $releases->orderByDesc('version')->get();
        $receipts = $releases->isEmpty() ? collect() : DB::table('business_event_receipts')
            ->whereIn('event_id', $releases->pluck('event_id'))->whereIn('consumer', ['catalog.applied.CN', 'catalog.applied.INTL'])
            ->get(['event_id', 'consumer'])->groupBy('event_id');
        $notes = $detail && $releases->isNotEmpty() && RegionalModules::installed('catalog.approval')
            ? DB::table('catalog_release_decisions')->whereIn('event_id', $releases->pluck('event_id'))->pluck('release_note', 'event_id')
            : collect();
        $history = $releases->groupBy('master_uuid');
        $items = [];
        foreach ($rows as $record) {
            $draft = $drafts->get($record->id);
            Guard::check($draft !== null, 409, 'STATE_CONFLICT');
            $data = self::checked($draft, $record);
            $item = [
                'master_uuid' => $record->master_uuid, 'version' => $record->row_version, 'kind' => $record->kind,
                'source' => explode(':', $record->source_key, 2)[0], 'state' => $record->status,
                'current_version' => $record->current_version, 'titles' => $data['titles'],
                'draft_status' => $draft->status, 'digest' => $draft->digest, 'valid_until' => $data['valid_until'],
                'proposed_scope' => $data['scope'], 'missing_locales' => MasterPayload::missing($data),
                'approved_scope' => (object) [], 'receipts' => [],
            ];
            if ($detail) {
                $item['own_draft'] = $draft->author_ref === $actor->subject;
                $item += ['draft_ref' => $draft->ref, 'candidate' => $data, 'releases' => []];
            }
            $versions = $history->get($record->master_uuid, collect());
            Guard::check((int) ($versions->first()?->version ?? 0) === (int) $record->current_version, 409, 'VERSION_CONFLICT');
            foreach ($versions as $release) {
                $body = json_decode($release->payload, true, 12, JSON_THROW_ON_ERROR);
                Guard::check($body['master_uuid'] === $record->master_uuid && $body['version'] === $release->version
                    && $release->schema_version === 1 && hash_equals($release->digest, MasterPayload::digest($body)),
                    409, 'VERSION_CONFLICT');
                $scope = MasterPayload::scope($body['scope']);
                $published = $release->action === 'publish';
                if ($published) {
                    $body = MasterPayload::normalize($body);
                    Guard::check($body['kind'] === $record->kind, 409, 'VERSION_CONFLICT');
                } else {
                    Guard::check($release->action === 'withdraw', 409, 'VERSION_CONFLICT');
                }
                $seen = $receipts->get($release->event_id, collect())->pluck('consumer')->all();
                $progress = [];
                foreach (array_keys($scope) as $zone) {
                    $progress[$zone] = in_array('catalog.applied.'.$zone, $seen, true) ? 'applied' : 'pending';
                }
                if ($release->version === $record->current_version) {
                    $item['approved_scope'] = $published ? $scope : (object) [];
                    $item['receipts'] = $progress;
                }
                if ($detail) {
                    $item['releases'][] = [
                        'version' => $release->version, 'event_id' => $release->event_id,
                        'action' => $release->action, 'published_at' => str_replace(' ', 'T', $release->published_at).'Z',
                        'digest' => $release->digest, 'scope' => $scope, 'receipts' => $progress,
                        'release_note' => $notes->get($release->event_id),
                        'payload' => $published ? $body : null,
                    ];
                }
            }
            $items[] = $item;
        }

        return $items;
    }
}
