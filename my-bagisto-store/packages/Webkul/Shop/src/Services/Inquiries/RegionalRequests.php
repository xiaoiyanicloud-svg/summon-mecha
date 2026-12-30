<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Inquiries;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneRequestService;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

/** 正式申请只使用本区审批的场景版本。对外不暴露旧系统自增键。 */
final class RegionalRequests
{
    private static function routes(object $market): array
    {
        $policies = json_decode((string) getenv('PC_REQUEST_POLICY', true), true, 10);
        $p = $policies[$market->code] ?? null;
        if (! is_array($p) || ($p['region'] ?? '') !== app(RegionRuntime::class)->region || ! Shape::uuid($p['approval_ref'] ?? null)
            || ! is_array($p['flows'] ?? null) || ! config('scenes.workflow_enabled') || ! config('scenes.requests_enabled')
            || ! config('scenes.publication_v2') || $market->status !== 'published') {
            return [];
        }
        $items = [];
        foreach ($p['flows'] as $flow => $route) {
            if (in_array($flow, MarketDirectory::FLOWS, true) && ($route['enabled'] ?? false) === true
                && Shape::uuid($route['scene_ref'] ?? null) && Shape::uuid($route['scene_revision_ref'] ?? null)
                && is_int($route['scene_id'] ?? null) && $route['scene_id'] > 0 && is_int($route['revision_id'] ?? null)
                && $route['revision_id'] > 0) {
                $items[$flow] = $route;
            }
        }

        return $items;
    }

    public static function choices(object $market, ?string $flow): array
    {
        $choices = [];
        foreach (self::routes($market) as $code => $route) {
            if ($flow === null || $flow === $code) {
                $choices[] = ['flow' => $code, 'scene_ref' => $route['scene_ref'],
                    'scene_revision_ref' => $route['scene_revision_ref'], 'consent_version' => 'scene-contact-v1'];
            }
        }

        return $choices;
    }

    public static function link(object $row, object $user, string $target, int $id, string $ref, string $consent, string $hash): void
    {
        DB::table('inquiry_links')->insert(['ref' => (string) Str::uuid(), 'inquiry_id' => $row->id, 'target_kind' => $target,
            'target_id' => $id, 'target_ref' => $ref, 'linked_by' => $user->pc_ref, 'linked_at' => now('UTC'),
            'consent_rev' => $consent, 'intent_hash' => $hash]);
        Guard::check(DB::table('pc_inquiries')->where(['id' => $row->id, 'version' => $row->version, 'customer_id' => $user->id])
            ->update(['version' => $row->version + 1, 'updated_at' => now('UTC')]) === 1, 409, 'VERSION_CONFLICT');
    }

    public static function existing(object $row, object $user, string $target, string $hash): ?object
    {
        $link = DB::table('inquiry_links')->where(['inquiry_id' => $row->id, 'target_kind' => $target])->lockForUpdate()->first();
        if ($link) {
            Guard::check($link->linked_by === $user->pc_ref && hash_equals($link->intent_hash, $hash), 409, 'ALREADY_CONVERTED');
        }

        return $link;
    }

    public static function submit(Request $request, object $market, object $user, array $input, ?string $ref): array
    {
        $row = null;
        if ($ref !== null) {
            $row = InquiryDesk::find($request, $market, $user, $ref, true);
            Guard::check($row->customer_id === $user->id && $row->origin_key === InquiryDesk::ORIGIN, 403, 'OWNERSHIP_REQUIRED');
        }
        $target = $input['target_kind'] ?? 'scene_request';
        if ($target === 'cooperation' && $row) {
            return CooperationIntake::submit($request, $market, $user, $row, $input);
        }
        Shape::valid($target === 'scene_request' && (! $row || $row->kind !== 'partner'));
        Shape::valid(! array_diff(array_keys($input), ['version', 'target_kind', 'contact', 'consent_rev', 'facts', 'confirmation',
            'original_text', 'scene_revision_ref', 'scene_ref', 'area_ref', 'flow']));
        $flow = $input['flow'] ?? $row?->flow;
        Shape::valid(in_array($flow, MarketDirectory::FLOWS, true) && (! $row?->flow || $flow === $row->flow));
        $area = InquiryDesk::area($market, $input['area_ref'] ?? null, $flow);
        Shape::valid(! $row || $row->area_id === $area->id);
        $contact = $row ? InquiryClaim::contact($row, $input['contact'] ?? null, $user) : InquiryDesk::contact($input['contact'] ?? null, true);
        $facts = InquiryDesk::validateFacts($input['facts'] ?? null);
        $original = InquiryDesk::plain($input['original_text'] ?? null, 20000);
        InquiryDesk::plain($facts['task_goal'] ?? null, 2000);
        Shape::valid(count($facts) <= 30 && ($input['confirmation'] ?? false) === true
            && ($input['consent_rev'] ?? '') === 'scene-contact-v1' && preg_match('/^\+?[0-9 -]{7,25}$/D', $contact['phone'])
            && Shape::uuid($input['scene_ref'] ?? null) && Shape::uuid($input['scene_revision_ref'] ?? null));
        foreach (['city' => $area->city_code, 'timezone' => $area->timezone] as $key => $value) {
            Shape::valid(! array_key_exists($key, $facts) || $facts[$key] === $value);
            $facts[$key] = $value;
        }
        Shape::valid(count($facts) <= 30);
        $hash = PcIdentity::fingerprint(Shape::encode([$ref, $flow, $input['scene_ref'], $input['scene_revision_ref'],
            $input['consent_rev'], $contact, $facts, $area->ref, $original]));
        $out = PcIdentity::once($request, $user, 'pc.scene.request', [$ref, $hash, $input['version'] ?? null],
            static function () use ($request, $row, $market, $user, $input, $contact, $facts, $area, $original, $flow, $hash) {
                if ($row && $old = self::existing($row, $user, 'scene_request', $hash)) {
                    return ['target_ref' => $old->target_ref, 'matched' => true];
                }
                $route = self::routes($market)[$flow] ?? null;
                Guard::check($route && (! $row || (InquiryDesk::options($market)['convert'] ?? false)), 403, 'FEATURE_DISABLED');
                Guard::check(! $row || (($input['version'] ?? null) === $row->version && ! in_array($row->status, ['closed', 'won'], true)),
                    409, 'VERSION_CONFLICT');
                Guard::check($route['scene_ref'] === $input['scene_ref'] && $route['scene_revision_ref'] === $input['scene_revision_ref'],
                    409, 'PROJECT_REVIEW_REQUIRED');
                $source = match ($row?->source) {
                    null => 'scene', 'site.contact', 'pc.inquiry' => 'home', 'pc.advisor' => 'ai',
                    default => throw new Guard(422, 'SOURCE_REQUIRED'),
                };
                $key = PcIdentity::fingerprint('pc.scene|'.$market->code.'|'.($row?->ref ?? $request->headers->get('Idempotency-Key')));
                try {
                    $result = app(SceneRequestService::class)->create(new ScenePrincipal((int) $user->id, null), $key,
                        ['scene_id' => $route['scene_id'], 'scene_revision_id' => $route['revision_id'], 'facts' => $facts,
                            'original_text' => $original, 'source' => $source, 'consent_version' => $input['consent_rev'],
                            'contact' => array_intersect_key($contact, array_flip(['name', 'phone', 'company']))]);
                } catch (SceneWorkflowException $e) {
                    throw new Guard($e->status, $e->errorCode);
                } catch (ValidationException) {
                    throw new Guard(422, 'VALIDATION_FAILED');
                }
                $id = $result['id'];
                $target = (string) Str::uuid();
                DB::table('pc_scene_scopes')->insert(['market_id' => $market->id, 'customer_id' => $user->id, 'flow' => $flow,
                    'area_id' => $area->id, 'ref' => $target, 'request_id' => $id, 'origin' => $source,
                    'scene_ref' => $input['scene_ref'], 'revision_ref' => $input['scene_revision_ref'], 'created_at' => now('UTC'),
                    'consent_rev' => $input['consent_rev'], 'intent_hash' => $hash]);
                if ($row) {
                    self::link($row, $user, 'scene_request', $id, $target, $input['consent_rev'], $hash);
                }

                return ['target_ref' => $target, 'matched' => false];
            });
        $scope = DB::table('pc_scene_scopes')->where(['market_id' => $market->id, 'customer_id' => $user->id, 'ref' => $out['target_ref']])->first();
        $saved = $scope ? DB::table('scene_requests')->where(['id' => $scope->request_id, 'customer_id' => $user->id])->first() : null;
        Guard::check($saved !== null, 404, 'NOT_FOUND');

        return ['target_kind' => 'scene_request', 'target_ref' => $out['target_ref'], 'request_ref' => $out['target_ref'],
            'version' => $saved->row_version, 'state' => $saved->state, 'replayed' => $out['replayed'] || $out['matched']];
    }
}
