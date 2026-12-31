<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

final class RegionalAdvisor
{
    public static function policy(object $market): array
    {
        $all = json_decode((string) getenv('PC_ADVISOR_POLICY', true), true, 10);
        $p = $all[$market->code] ?? null;
        if ($market->status !== 'published' || ! is_array($p) || ($p['region'] ?? null) !== app(RegionRuntime::class)->region
            || ($p['region_core'] ?? null) !== true || ! Shape::uuid($p['approval_ref'] ?? null)
            || ! is_int($p['minutes'] ?? null) || $p['minutes'] < 1 || $p['minutes'] > 1440
            || ! is_int($p['max_turns'] ?? null) || $p['max_turns'] < 1 || $p['max_turns'] > 100
            || ! is_array($p['flows'] ?? null) || ! RegionalModules::installed('pc.advisor')) {
            return [];
        }

        return $p;
    }

    public static function capabilities(object $market): array
    {
        $policy = self::policy($market);
        $flows = array_values(array_filter(array_keys(AdvisorQuestions::ORDER),
            static fn ($key) => ($policy['flows'][$key] ?? false) === true));

        return ['model_consent_rev' => $policy ? AdvisorModel::consent($market) : null,
            'metrics' => ($policy['metrics'] ?? false) === true && RegionalModules::installed('pc.advisor.events'),
            'flows' => $flows, 'expires_minutes' => $policy['minutes'] ?? 0];
    }

    public static function subject(Request $request, object $market, ?object $user): string
    {
        return PcIdentity::fingerprint(Shape::encode(['advisor.v1', $market->code, PcIdentity::subject($request), $user?->pc_ref]));
    }

    public static function session(object $market, ?object $user, string $scope, string $ref): object
    {
        Shape::valid(Shape::uuid($ref));
        $row = DB::table('advisor_sessions')->where(['market_id' => $market->id, 'subject_hash' => $scope, 'ref' => $ref,
            'customer_id' => $user?->id])->whereNull('ended_at')->where('expires_at', '>', now('UTC'))->lockForUpdate()->first();
        Guard::check($row !== null, 404, 'SESSION_UNAVAILABLE');
        Guard::check((self::policy($market)['flows'][$row->flow] ?? false) === true, 403, 'FEATURE_DISABLED');

        return $row;
    }

    private static function area(object $market, mixed $ref, ?int $id = null): ?object
    {
        if (! $id && $ref === null) {
            return null;
        }
        // G02 的服务地可能来自数据库 UUID() 或应用。仅兼容目录使用的 v1 与 v4。
        Shape::valid($id || Shape::uuid($ref) || (is_string($ref)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-1[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $ref)));
        $directory = app(MarketDirectory::class);
        $area = $directory->areas($market)->where($id ? 'id' : 'ref', $id ?: $ref)->sharedLock()->first();
        Guard::check($area && ($id || $area->ref === $ref) && $directory->validArea($market, $area), 403, 'MARKET_DENIED');

        return $area;
    }

    public static function state(object $row): array
    {
        return json_decode(Crypt::decryptString($row->facts), true, 24, JSON_THROW_ON_ERROR);
    }

    private static function view(object $market, ?object $area, object $row, array $state, string $locale, bool $replayed): array
    {
        $questions = AdvisorQuestions::pick($state, $row->flow, $locale);
        $history = json_decode(Crypt::decryptString($row->history), true, 12, JSON_THROW_ON_ERROR);
        $reasons = $state['location_required'] ? ['ASK_LOCATION'] : ['MANUAL_REVIEW'];
        $result = ['session_ref' => $row->ref, 'version' => (int) $row->version, 'expires_at' => str_replace(' ', 'T', $row->expires_at).'Z',
            'mode' => 'local', 'locale' => $locale, 'flow' => $row->flow, 'area_ref' => $area?->ref, 'replayed' => $replayed,
            'confirmed' => (object) $state['confirmed'], 'proposed' => $state['proposed'], 'invalidated' => $state['invalidated'],
            'skipped' => $state['skipped'], 'conflicts' => $state['conflicts'], 'history' => $history,
            'draft' => ['original' => $state['original'], 'facts' => (object) $state['confirmed'], 'customer_confirmed' => false],
            'verification' => ['status' => 'unverified', 'cards' => []], 'reason_codes' => $reasons,
            'catalog_version' => null, 'knowledge_version' => null] + $questions;

        $policy = self::policy($market);
        $grants = AdvisorTools::grants($market, $row->customer_id ? 'customer' : 'guest', $row->flow);
        $domains = array_filter(AdvisorKnowledge::DOMAINS, static fn ($k) => isset($grants[$k.'.read']));
        if (isset($grants['model.extract']) && $row->consent_rev && $row->consent_rev === AdvisorModel::consent($market)
            && $grants['model.extract'] === ($state['model_policy'] ?? 0)) {
            $result['mode'] = $state['mode'] ?? 'local';
        } elseif (($state['mode'] ?? null) === 'assisted') {
            $result['proposed'] = [];
            $result['conflicts'] = array_values(array_filter($result['conflicts'], static fn ($v) => ! isset($v['evidence'])));
            $result['invalidated'][] = 'model';
        }
        if (isset($state['order_query']) && isset($grants['order.status'])) {
            try {
                $result['order'] = AdvisorTools::order(request(), $row, $grants, $state['order_query']);
            } catch (Guard) {
                $result['reason_codes'][] = 'TOOL_DENIED';
            }
        }
        $result['knowledge'] = AdvisorKnowledge::search($market, $row->flow, $locale, $state, $domains);
        $result['knowledge_version'] = $result['knowledge'] ? max(array_column($result['knowledge'], 'knowledge_version')) : null;

        $result['verification'] = app(AdvisorSupply::class)->lookup($market, $area, $row->flow, $state, $grants);
        $result['reason_codes'] = $result['verification']['reason_codes'];
        $card = $result['verification']['cards'][0] ?? null;
        if ($card) {
            $result['catalog_version'] = $card['catalog_version'];
        }
        if ($replayed && ($state['supply_rev'] ?? null) !== ($card['evidence_rev'] ?? null)) {
            $result['invalidated'][] = 'candidateOptions';
            $result['reason_codes'][] = 'RECONFIRM_REQUIRED';
        }

        $result['handoff'] = AdvisorHandoff::offer($market, $row, $result, $state);

        return $result;
    }

    public static function read(Request $request, object $market, string $ref, array $query): array
    {
        Shape::valid(! array_diff(array_keys($query), ['area_ref']));
        Guard::check(! empty(self::policy($market)), 403, 'FEATURE_DISABLED');
        $user = PcIdentity::current($request, false, true);
        $session = self::session($market, $user, self::subject($request, $market, $user), $ref);
        $area = self::area($market, null, $session->area_id);
        Guard::check(! isset($query['area_ref']) || $query['area_ref'] === $area?->ref, 409, 'LOCATION_CHANGED');

        return self::view($market, $area, $session, self::state($session), $request->attributes->get('pc.locale'), true);
    }

    public static function turn(Request $request, object $market, array $input): array
    {
        $start = hrtime(true);
        $policy = self::policy($market);
        $flow = $input['flow'] ?? null;
        $locale = $input['locale'] ?? null;
        $turn = $input['turn_ref'] ?? null;
        $ref = $input['session_ref'] ?? null;
        Shape::valid(! array_diff(array_keys($input), ['turn_ref', 'session_ref', 'version', 'locale', 'flow', 'utterance',
            'answer', 'skipped', 'area_ref', 'model_consent', 'tool', 'selection']) && Shape::uuid($turn)
            && ($ref === null ? ! isset($input['version']) : (Shape::uuid($ref) && is_int($input['version'] ?? null)))
            && is_string($flow) && isset(AdvisorQuestions::ORDER[$flow]) && in_array($locale, Shape::LOCALES, true)
            && is_array($input['skipped'] ?? []) && array_is_list($input['skipped'] ?? []) && count($input['skipped'] ?? []) <= 24
            && is_string($input['utterance'] ?? '') && (trim($input['utterance'] ?? '') !== '' || isset($input['answer']) || ! empty($input['skipped']) || isset($input['tool'])));
        Guard::check(($policy['flows'][$flow] ?? false) === true, 403, 'FEATURE_DISABLED');
        $user = PcIdentity::current($request, false, true);
        $scope = self::subject($request, $market, $user);
        $where = ['scope_hash' => $scope, 'turn_ref' => $turn];
        $digest = PcIdentity::fingerprint(Shape::encode($input));
        $now = now('UTC');
        DB::table('advisor_turn_keys')->insertOrIgnore($where + ['intent_hash' => $digest, 'created_at' => $now]);
        $claim = DB::table('advisor_turn_keys')->where($where)->lockForUpdate()->first();
        Guard::check($claim && hash_equals($claim->intent_hash, $digest), 409, 'IDEMPOTENCY_CONFLICT');
        if ($claim->session_ref) {
            $row = self::session($market, $user, $scope, $claim->session_ref);
            Guard::check($row->version === $claim->version, 409, 'VERSION_CONFLICT');

            return self::view($market, self::area($market, null, $row->area_id), $row, self::state($row), $locale, true);
        }
        $row = $ref ? self::session($market, $user, $scope, $ref) : null;
        Guard::check(! $row || ($row->version === $input['version'] && $row->flow === $flow), 409, 'VERSION_CONFLICT');
        $version = ($row?->version ?? 0) + 1;
        Guard::check($version <= $policy['max_turns'], 409, 'SESSION_LIMIT');
        $area = self::area($market, $input['area_ref'] ?? null, isset($input['area_ref']) ? null : $row?->area_id);
        $moved = $row && $row->area_id !== $area?->id;
        $previous = $row ? self::state($row) : [];
        $history = $row ? json_decode(Crypt::decryptString($row->history), true, 12, JSON_THROW_ON_ERROR) : [];
        $state = AdvisorFacts::reduce($previous, $input, $area, $moved);
        $grants = AdvisorTools::grants($market, $user ? 'customer' : 'guest', $flow);
        if (isset($input['tool'])) {
            Guard::check($row && $user && $area && ! $state['location_required'] && ! $moved && ! isset($input['model_consent']),
                403, 'TOOL_DENIED');
            AdvisorTools::order($request, $row, $grants, $input['tool']);
            $state['order_query'] = $input['tool'];
        }
        $model = AdvisorModel::extract($request, $market, $scope, $grants, $input, $state);
        if ($model['candidates']) {
            $state = AdvisorFacts::reduce($previous, $input, $area, $moved, $model['candidates']);
        }
        $state['selection'] = AdvisorSupply::selection($input, $state, $previous, $moved);
        $state['mode'] = $model['mode'];
        $state['model_policy'] = $grants['model.extract'] ?? 0;
        $state['last_text'] = trim($input['utterance'] ?? '');
        $state['original'] = $previous['original'] ?? trim($input['utterance'] ?? '');
        $history[] = ['version' => $version, 'utterance' => trim($input['utterance'] ?? ''),
            'answered' => $input['answer']['field'] ?? null, 'at' => $now->toIso8601ZuluString()];
        $values = ['consent_rev' => $model['consent'], 'locale' => $locale, 'area_id' => $area?->id, 'version' => $version,
            'facts' => Crypt::encryptString(Shape::encode($state)), 'history' => Crypt::encryptString(Shape::encode(array_slice($history, -12))),
            'updated_at' => $now];
        if ($row) {
            Guard::check(DB::table('advisor_sessions')->where(['id' => $row->id, 'version' => $row->version])
                ->update($values) === 1, 409, 'VERSION_CONFLICT');
        } else {
            $ref = (string) Str::uuid();
            DB::table('advisor_sessions')->insert($values + ['ref' => $ref, 'flow' => $flow, 'market_id' => $market->id,
                'customer_id' => $user?->id, 'subject_hash' => $scope, 'created_at' => $now, 'expires_at' => $now->copy()->addMinutes($policy['minutes'])]);
        }
        $current = self::session($market, $user, $scope, $ref);
        $result = self::view($market, $area, $current, $state, $locale, false);
        $state['supply_rev'] = $result['verification']['cards'][0]['evidence_rev'] ?? null;
        DB::table('advisor_sessions')->where('id', $current->id)->update(['knowledge_rev' => $result['knowledge_version'],
            'facts' => Crypt::encryptString(Shape::encode($state))]);
        DB::table('advisor_turn_keys')->where($where)->update(['session_ref' => $ref, 'version' => $version]);
        DB::table('advisor_decisions')->insert(['session_id' => $current->id, 'turn_ref' => $turn, 'session_version' => $version,
            'request_id' => $request->attributes->get('pc.request_id') ?: (string) Str::uuid(), 'created_at' => $now,
            'tool_policy_rev' => $grants ? max($grants) : 0,
            'knowledge_rev' => $result['knowledge_version'], 'evidence_refs' => Shape::encode(array_merge(
                array_column($result['knowledge'], 'release_ref'), array_column($result['verification']['cards'], 'public_id'))),
            'decision' => $result['stage'], 'reason_codes' => Shape::encode($result['reason_codes']),
            'duration_ms' => (int) ((hrtime(true) - $start) / 1000000)]);

        return $result;
    }
}
