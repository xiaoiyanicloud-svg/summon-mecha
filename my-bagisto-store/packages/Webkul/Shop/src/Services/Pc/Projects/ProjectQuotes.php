<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneProposalService;
use Webkul\Shop\Services\Scenes\SceneRequestService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

final class ProjectQuotes
{
    private static function query(object $market, ?int $owner)
    {
        return DB::table('pc_scene_scopes')->where(['market_id' => $market->id, 'consent_rev' => 'scene-contact-v1'])
            ->when($owner !== null, fn ($q) => $q->where('customer_id', $owner));
    }

    public static function requests(Request $request, object $market, ?int $owner, ?string $ref, array $input, ?AdminAccess $actor = null): array
    {
        Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['limit', 'cursor', 'flow']));
        Guard::check($owner !== null || $actor !== null);
        if ($ref !== null) {
            [$scope, $row] = ProjectScope::request($market, $ref, $owner);

            return self::detail($market, $scope, $row, $actor !== null);
        }
        $q = self::query($market, $owner);
        if (isset($input['flow'])) {
            Shape::valid(is_string($input['flow']));
            $q->where('flow', $input['flow']);
        }

        return CustomerRecords::page($request, $q, 'pc.requests.'.($actor?->fingerprint() ?? $owner), $input,
            static function ($scope) use ($market, $owner) {
                [, $r] = ProjectScope::request($market, $scope->ref, $owner);

                return self::summary($scope, $r);
            }, $market->runtime_region);
    }

    private static function summary(object $scope, object $row): array
    {
        return ['ref' => $scope->ref, 'request_ref' => $scope->ref, 'display_no' => $row->request_no, 'flow' => $scope->flow,
            'version' => $row->row_version, 'revision' => $row->revision_no, 'status' => $row->state, 'updated_at' => $row->updated_at];
    }

    private static function detail(object $market, object $scope, object $row, bool $admin): array
    {
        $view = self::summary($scope, $row);
        $revision = DB::table('scene_request_revisions')->where(['request_id' => $row->id, 'revision_no' => $row->revision_no])->sole();
        $view['original_text'] = $revision->original_text;
        $view['facts'] = SceneWorkflow::unpack($revision->facts);
        $view['can_supplement'] = ! in_array($row->state, ['converted', 'closed', 'cancelled'], true)
            && in_array($market->code, explode(',', (string) getenv('PC_PROJECT_SUPPLEMENT_MARKETS', true)), true);
        $view['quotes'] = [];
        $view['projects'] = RegionalModules::installed('pc.projects') ? ProjectDetails::listing($market, $row) : [];
        $view['supplements'] = DB::table('pc_scene_supplements')->where('scope_id', $scope->id)->orderBy('revision')->get()
            ->map(fn ($s) => ['revision' => $s->revision, 'note' => $s->note, 'evidence_refs' => json_decode($s->evidence, true)])->all();
        $proposals = DB::table('pc_proposal_scopes')->where('scope_id', $scope->id)->orderByDesc('id')->get();
        foreach ($proposals as $link) {
            if ($admin) {
                $a = DB::table('scene_assessments')->where(['id' => $link->assessment_id, 'request_id' => $row->id])->sole();
                $p = $link->proposal_id ? DB::table('scene_proposals')->where(['id' => $link->proposal_id,
                    'request_id' => $row->id])->sole() : null;
                $view['proposals'][] = ['ref' => $link->ref, 'revision' => $link->request_revision, 'assessment' => $a->state,
                    'version' => $p?->row_version, 'status' => $p?->state, 'title' => $p?->title, 'scope' => $p?->scope,
                    'exclusions' => $p?->exclusions, 'components' => $p ? SceneWorkflow::unpack($p->components) : [],
                    'acceptance' => $p ? SceneWorkflow::unpack($p->acceptance) : [], 'design_ref' => $link->design_ref];
            }
            foreach (DB::table('pc_quote_scopes')->where(['proposal_scope_id' => $link->id, 'market_id' => $market->id])
                ->orderByDesc('id')->get() as $entry) {
                $quote = DB::table('scene_quotes')->where(['id' => $entry->quote_id, 'request_id' => $row->id])->sole();
                if ($admin || $quote->customer_visible) {
                    $view['quotes'][] = self::brief($entry, $quote, $market);
                }
            }
        }

        return $view;
    }

    public static function brief(object $link, object $quote, object $market): array
    {
        return ['ref' => $link->ref, 'version' => $quote->row_version, 'revision' => $quote->version, 'status' => $quote->state,
            'request_revision' => $quote->request_revision_no, 'expires_at' => PartnerRules::iso($quote->expires_at),
            'amount' => ['currency' => $quote->currency, 'exponent' => $market->exponent, 'amount_minor' => (string) $quote->total_minor],
            'terms_hash' => $quote->terms_hash, 'content_hash' => $quote->content_hash];
    }

    public static function quote(object $market, int $owner, string $ref, array $input): array
    {
        Shape::valid(! $input);
        $data = ProjectScope::quote($market, $ref, $owner);
        [$scope, $row, $quote, $link] = $data;
        $engine = app(SceneProposalService::class);
        $engine->assertIntegrity($quote);
        $result = $engine->customerDto($quote);
        unset($result['id'], $result['row_version'], $result['version'], $result['expires_at']);
        foreach (['total_minor', 'subtotal_minor', 'discount_minor', 'tax_minor', 'deposit_minor'] as $name) {
            $result[$name] = (string) $result[$name];
        }
        foreach ($result['items'] as &$item) {
            $item['unit_minor'] = (string) $item['unit_minor'];
            $item['line_minor'] = (string) $item['line_minor'];
        }
        unset($item);
        if ($result['proposal']) {
            foreach ($result['proposal']['components'] as &$component) {
                unset($component['product_id'], $component['skill_version_id']);
            }
            unset($component);
        }
        $actions = [];
        if ($quote->state === 'sent') {
            try {
                ProjectScope::verify($market, $data, 'accept');
                $actions = ['accept', 'reject'];
            } catch (Guard|SceneWorkflowException $e) {
                if ($e->status >= 500) {
                    throw $e;
                }
            }
        }

        $conversion = ProjectOrders::shown($market, $data);
        if ($conversion['commercial']['can_convert'] ?? false) {
            $actions[] = 'convert';
        }

        return self::brief($link, $quote, $market) + $result + $conversion
            + ['request_ref' => $scope->ref, 'allowed_actions' => $actions];
    }

    public static function act(Request $request, object $market, object $customer, string $ref, string $action, array $input): array
    {
        $receipt = PcIdentity::once($request, $customer, 'pc.scene.'.$action, [$ref, $input],
            static function () use ($request, $market, $customer, $ref, $action, $input) {
                $owner = new ScenePrincipal($customer->id, null);
                $key = ProjectScope::key($request, $ref);
                if ($action === 'supplement') {
                    [$scope, $row] = ProjectScope::request($market, $ref, $customer->id, true);
                    Guard::check(in_array($market->code, explode(',', (string) getenv('PC_PROJECT_SUPPLEMENT_MARKETS', true)), true));
                    Shape::valid(! array_diff(array_keys($input), ['version', 'original_text', 'facts', 'note', 'evidence_refs'])
                        && is_int($input['version'] ?? null) && is_array($input['facts'] ?? null)
                        && is_string($input['original_text'] ?? null) && trim($input['original_text'])
                        && is_string($input['note'] ?? '') && mb_strlen($input['note'] ?? '') <= 1000);
                    $area = DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $scope->area_id])->sharedLock()->sole();
                    Shape::valid(($input['facts']['city'] ?? '') === $area->city_code
                        && ($input['facts']['timezone'] ?? '') === $area->timezone
                        && is_string($input['facts']['site'] ?? '') && mb_strlen($input['facts']['site'] ?? '') <= 500);
                    $evidence = $input['evidence_refs'] ?? [];
                    Shape::valid(is_array($evidence) && array_is_list($evidence) && count($evidence) <= 10);
                    foreach ($evidence as $proof) {
                        PrivateProof::checked($request, $proof, 'supplement', $ref);
                    }
                    $result = app(SceneRequestService::class)->supplement($owner, $row->id, $input['version'], $key,
                        ['original_text' => $input['original_text'], 'facts' => $input['facts']]);
                    DB::table('pc_scene_supplements')->insert(['scope_id' => $scope->id, 'revision' => $row->revision_no + 1,
                        'note' => $input['note'] ?? null, 'evidence' => Shape::encode($evidence), 'created_at' => now('UTC')]);

                    return ['ref' => $ref, 'version' => $row->row_version + 1, 'status' => $result['state']];
                }
                $accept = $action === 'accept';
                Shape::fields($input, ['version', 'terms_hash', 'content_hash', $accept ? 'confirmed' : 'reason']);
                $data = ProjectScope::quote($market, $ref, $customer->id, true);
                [, , $quote, $link] = $data;
                ProjectScope::hashes($quote, $input);
                ProjectScope::verify($market, $data, 'accept');
                Guard::check($quote->state === 'sent', 409, 'STATE_CONFLICT');
                $engine = app(SceneProposalService::class);
                if ($accept) {
                    Shape::valid($input['confirmed'] === true);
                    $engine->accept($owner, $quote->id, $key, $quote->terms_hash, $quote->content_hash, $market->channel_id);
                    $token = (string) Str::uuid();
                    DB::table('pc_quote_scopes')->where('id', $link->id)->update(['acceptance_ref' => $token]);

                    return ['ref' => $ref, 'acceptance_ref' => $token, 'status' => 'accepted', 'version' => $quote->row_version + 1];
                }
                $res = $engine->reject($owner, $quote->id, $key, ['row_version' => $input['version'],
                    'terms_hash' => $quote->terms_hash, 'content_hash' => $quote->content_hash, 'reason' => $input['reason']]);

                return ['ref' => $ref, 'status' => $res['state'], 'version' => $quote->row_version + 1];
            });

        return $receipt + ['state' => $receipt['status']];
    }
}
