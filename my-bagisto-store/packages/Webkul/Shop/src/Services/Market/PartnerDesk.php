<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalCommand;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class PartnerDesk
{
    private static function context(AdminAccess $actor, Request $request): array
    {
        $code = (string) $request->headers->get('X-Admin-Market');
        Guard::check($actor->allows($actor->installation->region, $code, 'partner.read')
            && hash_equals($actor->fingerprint(), (string) $request->headers->get('X-Admin-Scope')));
        $desk = $actor->partnerDesk($code)[0] ?? null;
        Guard::check($desk !== null, 503, 'FEATURE_DISABLED');
        $market = PartnerRules::market($actor->installation, $code);
        $request->attributes->set('pc.market', $market);
        $request->attributes->set('pc.locale', app()->getLocale());

        return [$market, $desk];
    }

    public static function write(AdminAccess $actor, Request $request, string $action, array $input, ?string $ref = null): array
    {
        [$market, $desk] = self::context($actor, $request);
        Guard::check($actor->allows($actor->installation->region, $market->code, 'partner.'.$action));
        $safety = $action === 'review' && in_array($input['decision'] ?? '', ['pause', 'reject'], true);
        Guard::check($desk[$action] && ($desk['register'] || $safety), 503, 'FEATURE_DISABLED');
        $scope = [$actor->installation->region, $market->code, $actor->subject];

        return RegionalCommand::once($request, $scope, 'partner.'.$action, [$ref, $input],
            static fn () => PartnerDecisions::apply($actor, $market, $action, $ref, $input, $request->attributes->get('pc.request_id')));
    }

    public static function read(AdminAccess $actor, Request $request, ?string $ref = null): array
    {
        return DB::transaction(static function () use ($actor, $request, $ref) {
            [$market, $desk] = self::context($actor, $request);
            $q = $request->query->all();
            $limit = $q['limit'] ?? '25';
            $search = $q['q'] ?? '';
            Guard::check(! array_diff(array_keys($q), $ref ? ['cursor', 'limit'] : ['cursor', 'limit', 'q', 'sort'])
                && is_string($limit) && preg_match('/^(?:[1-9]|[1-4][0-9]|50)$/D', $limit)
                && ($q['sort'] ?? 'oldest') === 'oldest' && is_string($q['cursor'] ?? '') && is_string($search)
                && mb_strlen($search) <= 100 && ! preg_match('/[\p{C}]/u', $search), 400, 'INVALID_REQUEST');
            $cursor = new PcCursor($request, $actor->fingerprint().'|'.$market->code, 'partner.v1', $actor->installation->region);
            $last = $cursor->read($q['cursor'] ?? null);
            Guard::check($last !== null, 409, 'CURSOR_STALE');
            $rows = DB::table(PartnerRules::table($actor->installation))->where('market_id', $market->id);
            if ($ref) {
                $row = $rows->where('ref', $ref)->sharedLock()->first();
                Guard::check($row && $row->ref === $ref, 404, 'NOT_FOUND');

                return self::detail($market, $desk, $row, $cursor, $last, (int) $limit);
            }
            $rows = $rows->where('id', '>', $last)
                ->when($search !== '', fn ($query) => $query->where(static function ($where) use ($search) {
                    $where->where('ref', $search)->orWhereRaw('LOCATE(?, display_name) > 0', [$search]);
                }))->orderBy('id')->limit((int) $limit + 1)->get(['id', 'ref', 'display_name', 'status', 'row_version', 'expires_at']);
            $items = $rows->take((int) $limit);

            return ['items' => $items->map([self::class, 'summary'])->values()->all(),
                'next_cursor' => count($rows) > (int) $limit ? $cursor->issue($items->last()->id) : null];
        }, 3);
    }

    public static function summary(object $row): array
    {
        return ['ref' => $row->ref, 'display_name' => $row->display_name, 'status' => $row->status,
            'version' => $row->row_version, 'expires_at' => PartnerRules::iso($row->expires_at)];
    }

    private static function detail(object $market, array $desk, object $row, PcCursor $cursor, int $last, int $limit): array
    {
        $caps = DB::table('partner_capabilities')->where(PartnerCoverage::key($market, $row))->orderBy('id')->get();
        $coverage = [];
        foreach ($caps as $cap) {
            $area = DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $cap->area_id])->first();
            Guard::check($area !== null, 409, 'AREA_INACTIVE');
            $facts = PartnerCoverage::facts($cap, $area);
            $reason = null;
            try {
                PartnerCoverage::confirm($market, $row, $cap, $facts + ['units' => 1]);
            } catch (Guard $guard) {
                $reason = $guard->reason;
            }
            $coverage[] = ['ref' => $cap->ref, 'city' => $area->city_code, 'flow' => $cap->flow,
                'scope_key' => $cap->scope_key, 'mode' => $cap->mode, 'valid_from' => $facts['valid_from'],
                'valid_to' => $facts['valid_to'], 'eligible' => $reason === null, 'reason' => $reason,
                'max_units' => $facts['limits']['max_units'], 'staff' => count($facts['limits']['staff_refs']),
                'parts' => count($facts['limits']['parts_refs'])];
        }
        $identity = ['market_id' => $market->id, 'legal_ref' => $row->legal_ref];
        $open = DB::table('partner_obligations')->where($identity);
        $review = (clone $open)->whereNotNull('review_at')->count();
        $entries = $open->where('id', '>', $last)->orderBy('id')->limit($limit + 1)->get(['id', 'ref', 'review_at']);
        $items = $entries->take($limit);
        $result = self::summary($row) + ['coverage' => $coverage, 'review_count' => $review,
            'obligations' => $items->map(fn ($item) => ['ref' => $item->ref, 'review_at' => PartnerRules::iso($item->review_at)])->values()->all(),
            'next_cursor' => count($entries) > $limit ? $cursor->issue($items->last()->id) : null,
            'application_ref' => $row->application_ref, 'agreement_ref' => $row->agreement_ref];
        $options = [];
        if ($desk['register'] && $desk['capability'] && $row->status === 'approved') {
            $proposals = DB::table('partner_evidence')->where($identity + ['kind' => 'capacity'])
                ->whereNull('revoked_at')->where('valid_until', '>', PartnerRules::now())
                ->whereNotIn('ref', DB::table('partner_decisions')->where(['partner_ref' => $row->ref, 'action' => 'capability'])
                    ->select('evidence_ref'))->orderBy('id')->pluck('ref');
            foreach ($proposals as $ref) {
                try {
                    $claims = PartnerEvidence::proof($market, $row->legal_ref, 'capacity', $ref)['claims'];
                    if ($claims['agreement_ref'] !== $row->agreement_ref) {
                        continue;
                    }
                    $area = PartnerRules::area($market->id, $claims['area_ref'], $claims['mode']);
                    unset($claims['agreement_ref']);
                    $options[] = ['city' => $area->city_code, 'input' => $claims + ['evidence_ref' => $ref]];
                } catch (Guard) {
                    // 单个本地证明不合格时不提供批准选项。写入时重新验权并核对原件。
                }
            }
        }

        return $result + ['proposals' => $options];
    }
}
