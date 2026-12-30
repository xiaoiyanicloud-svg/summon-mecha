<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Scenes\SceneAssessmentService;
use Webkul\Shop\Services\Scenes\SceneProposalService;
use Webkul\Shop\Services\Scenes\SceneSolutionService;
use Webkul\Shop\Services\Scenes\SceneTime;

final class ProposalDesk
{
    private static function design(array $p, object $scope, object $row, string $ref): array
    {
        $doc = $p['designs'][$ref] ?? null;
        Guard::check(Shape::uuid($ref) && ($doc['request_ref'] ?? null) === $scope->ref
            && ($doc['revision'] ?? null) === $row->revision_no && Shape::uuid($doc['approval_ref'] ?? null)
            && is_array($doc['assessment'] ?? null) && is_array($doc['proposal'] ?? null)
            && is_array($doc['prices'] ?? null) && $doc['prices'], 409, 'DESIGN_STALE');

        return $doc;
    }

    public static function designOrReview(AdminAccess $actor, object $market, string $ref, array $input, bool $review): array
    {
        [$scope, $row] = ProjectScope::request($market, $ref, null, true);
        $p = ProjectScope::policy($market, $scope, 'quote', $actor);
        Guard::check($row->row_version === ($input['version'] ?? null), 409, 'VERSION_CONFLICT');
        if ($review) {
            Shape::fields($input, ['version', 'proposal_ref', 'proposal_version', 'decision', 'reason']);
            Shape::valid(Shape::uuid($input['proposal_ref']) && is_int($input['proposal_version'])
                && is_string($input['reason']) && in_array($input['decision'], ['approve', 'return'], true));
            $link = self::proposal($scope, $row, $input['proposal_ref']);
            $current = self::design($p, $scope, $row, $link->design_ref);
            Guard::check(Shape::digest($current) === $link->design_hash, 409, 'DESIGN_STALE');
            $res = app(SceneSolutionService::class)->decide($link->proposal_id, $input['proposal_version'],
                $input['decision'], $input['reason'], $actor->adminId, $market->channel_id);

            return ['ref' => $link->ref, 'status' => $res['state'], 'version' => $res['row_version']];
        }
        Shape::fields($input, ['version', 'design_ref']);
        Shape::valid(Shape::uuid($input['design_ref']));
        $design = self::design($p, $scope, $row, $input['design_ref']);
        $assessment = app(SceneAssessmentService::class)->assess($row->id, $row->row_version,
            $design['assessment'], $actor->adminId, $market->channel_id);
        $version = $assessment['request_row_version'];
        $proposal = $assessment['state'] === 'feasible' ? app(SceneSolutionService::class)->draft($row->id, $version,
            ['assessment_id' => $assessment['id']] + $design['proposal'], $actor->adminId, $market->channel_id) : null;
        $target = (string) Str::uuid();
        DB::table('pc_proposal_scopes')->insert(['ref' => $target, 'scope_id' => $scope->id, 'request_revision' => $row->revision_no,
            'design_ref' => $input['design_ref'], 'design_hash' => Shape::digest($design), 'assessment_id' => $assessment['id'],
            'proposal_id' => $proposal['id'] ?? null, 'created_at' => now('UTC')]);

        return ['ref' => $target, 'status' => $proposal['state'] ?? $assessment['state'], 'version' => $version];
    }

    private static function proposal(object $scope, object $row, string $ref): object
    {
        $link = DB::table('pc_proposal_scopes')->where(['scope_id' => $scope->id, 'request_revision' => $row->revision_no])
            ->orderByDesc('id')->lockForUpdate()->first();
        Guard::check($link && $link->ref === $ref && $link->proposal_id, 409, 'DESIGN_STALE');

        return $link;
    }

    public static function draft(AdminAccess $actor, object $market, string $ref, array $input): array
    {
        Shape::fields($input, ['version', 'approved_proposal_ref', 'price_refs', 'terms_ref', 'schedule', 'expires_at']);
        Shape::valid(Shape::uuid($input['approved_proposal_ref']) && is_array($input['price_refs'])
            && array_is_list($input['price_refs']) && is_array($input['schedule']));
        [$scope, $row] = ProjectScope::request($market, $ref, null, true);
        $p = ProjectScope::policy($market, $scope, 'quote', $actor);
        $plan = self::proposal($scope, $row, $input['approved_proposal_ref']);
        $design = self::design($p, $scope, $row, $plan->design_ref);
        $area = DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $scope->area_id])->sole();
        SceneTime::schedule($input['schedule']);
        Guard::check($row->row_version === $input['version'] && $p['terms_ref'] === $input['terms_ref']
            && $input['schedule']['timezone'] === $area->timezone && Shape::digest($design) === $plan->design_hash
            && PartnerRules::date($input['expires_at']) <= PartnerRules::date($p['valid_until'])
            && $input['price_refs'] === array_keys($design['prices']), 409, 'VERSION_CONFLICT');
        $items = [];
        foreach ($design['prices'] as $key => $price) {
            Shape::valid(Shape::uuid($key) && is_array($price));
            $source = DB::table('scene_price_items')->where(['code' => $price['code'], 'version' => $price['version'],
                'currency' => $market->currency])->whereNull('revoked_at')->sharedLock()->sole();
            Guard::check($source->code === $price['code'] && (string) $source->unit_minor === $price['unit_minor']
                && $source->kind === $price['kind'] && $source->product_id === ($price['product_id'] ?? null),
                409, 'PRICE_CHANGED');
            $items[] = ['price_item_id' => $source->id, 'quantity' => $price['quantity'], 'billing_units' => $price['billing_units']];
        }
        $data = ['assessment_id' => $plan->assessment_id, 'proposal_id' => $plan->proposal_id, 'items' => $items,
            'discount_bps' => $p['discount_bps'], 'schedule' => $input['schedule'], 'expires_at' => $input['expires_at'],
            'confirmation' => $p['confirmation'], 'confirmation_deadline' => $design['confirmation_deadline']];
        $answer = MarketProposal::configured($market, $p)->draft($row->id, $row->row_version, $data,
            $actor->adminId, $market->channel_id);
        $id = (string) Str::uuid();
        DB::table('pc_quote_scopes')->insert(['ref' => $id, 'proposal_scope_id' => $plan->id, 'quote_id' => $answer['id'],
            'market_id' => $market->id, 'terms_ref' => $p['terms_ref'], 'policy_hash' => ProjectScope::digest($p),
            'prices' => Shape::encode($input['price_refs']), 'created_at' => now('UTC')]);
        $q = DB::table('scene_quotes')->where('id', $answer['id'])->sole();

        return ['ref' => $id, 'status' => $q->state, 'version' => $q->row_version, 'content_hash' => $q->content_hash,
            'terms_hash' => $q->terms_hash];
    }

    public static function transition(AdminAccess $actor, object $market, string $ref, array $input, bool $review): array
    {
        Shape::valid(! array_diff(array_keys($input), ['version', 'quote_ref', 'quote_version', 'action', 'reason'])
            && Shape::uuid($input['quote_ref'] ?? null) && is_int($input['quote_version'] ?? null)
            && in_array($input['action'] ?? null, $review ? ['approve', 'return'] : ['review', 'send', 'void'], true)
            && is_string($input['reason'] ?? ''));
        $data = ProjectScope::quote($market, $input['quote_ref'], null, true);
        [$scope, $row, $q, $link] = $data;
        Guard::check($ref === $scope->ref && $row->row_version === ($input['version'] ?? null), 409, 'VERSION_CONFLICT');
        if (! in_array($input['action'], ['void', 'return'], true)) {
            ProjectScope::verify($market, $data, 'quote', false, $actor);
        }
        $res = app(SceneProposalService::class)->transition($q->id, $input['quote_version'], $input['action'], $actor->adminId,
            $market->channel_id, $input['reason'] ?? null);

        return ['ref' => $link->ref, 'version' => $res['row_version'], 'status' => $res['state']];
    }
}
