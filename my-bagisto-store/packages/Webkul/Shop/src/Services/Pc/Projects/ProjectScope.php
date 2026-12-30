<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\MarketCeiling;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Scenes\SceneProposalService;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

final class ProjectScope
{
    public static function run(callable $work): array
    {
        Guard::check(RegionalModules::installed('pc.quotes'), 404, 'NOT_FOUND');
        try {
            return $work();
        } catch (SceneWorkflowException $e) {
            throw new Guard($e->status, $e->errorCode);
        } catch (ValidationException) {
            throw new Guard(422, 'VALIDATION_FAILED');
        }
    }

    public static function policy(object $market, object $scope, string $purpose = 'quote', ?AdminAccess $actor = null): array
    {
        $p = json_decode((string) getenv('PC_PROJECT_POLICY', true), true, 24)[$market->code][$scope->flow] ?? null;
        $area = DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $scope->area_id])->sharedLock()->first();
        Guard::check($scope->market_id === $market->id && $area && ($p['region'] ?? '') === $market->runtime_region
            && ($p['currency'] ?? '') === $market->currency && ($p['exponent'] ?? null) === $market->exponent
            && ($p[$purpose] ?? false) === true && Shape::uuid($p['approval_ref'] ?? null)
            && in_array($area->ref, $p['areas'] ?? [], true)
            && PartnerRules::date($p['valid_until'] ?? null) > PartnerRules::now(), 403, 'FEATURE_DISABLED');
        $level = MarketCeiling::read($market, $area, $scope->flow, $actor?->installation)['ceiling'];
        Guard::check(in_array($level, $purpose === 'convert' ? ['trade', 'full'] : ['quote', 'trade', 'full'], true),
            409, 'MARKET_INACTIVE');

        return $p;
    }

    public static function digest(array $p): string
    {
        return Shape::digest(array_intersect_key($p, array_flip(['approval_ref', 'terms_ref', 'text', 'region', 'currency',
            'exponent', 'required_price_codes', 'confirmation', 'discount_bps', 'settlement', 'areas'])));
    }

    public static function request(object $market, string $ref, ?int $customer, bool $lock = false): array
    {
        $scope = DB::table('pc_scene_scopes')->where(['market_id' => $market->id, 'ref' => $ref])
            ->when($customer !== null, fn ($q) => $q->where('customer_id', $customer))->first();
        Guard::check($scope && $scope->consent_rev === 'scene-contact-v1', 404, 'NOT_FOUND');
        $row = DB::table('scene_requests')->where(['id' => $scope->request_id, 'customer_id' => $scope->customer_id,
            'consent_version' => $scope->consent_rev])->when($lock, fn ($q) => $q->lockForUpdate())->first();
        Guard::check($row !== null, 404, 'NOT_FOUND');

        return [$scope, $row];
    }

    public static function quote(object $market, string $ref, ?int $customer, bool $lock = false): array
    {
        $link = DB::table('pc_quote_scopes')->where(['market_id' => $market->id, 'ref' => $ref])->first();
        Guard::check($link !== null, 404, 'NOT_FOUND');
        $proposal = DB::table('pc_proposal_scopes')->where('id', $link->proposal_scope_id)->first();
        $requestRef = DB::table('pc_scene_scopes')->where(['market_id' => $market->id, 'id' => $proposal->scope_id])->value('ref');
        Guard::check(is_string($requestRef), 404, 'NOT_FOUND');
        [$scope, $row] = self::request($market, $requestRef, $customer, $lock);
        $quote = DB::table('scene_quotes')->where(['id' => $link->quote_id, 'request_id' => $row->id,
            'proposal_id' => $proposal->proposal_id, 'currency' => $market->currency])
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        Guard::check($quote && ($customer === null || $quote->customer_visible), 404, 'NOT_FOUND');
        if ($lock) {
            $link = DB::table('pc_quote_scopes')->where('id', $link->id)->lockForUpdate()->sole();
        }

        return [$scope, $row, $quote, $link];
    }

    public static function verify(object $market, array $data, string $gate, bool $accepted = false, ?AdminAccess $actor = null): array
    {
        [$scope, $row, $quote, $link] = $data;
        $p = self::policy($market, $scope, $gate, $actor);
        Guard::check($quote->request_revision_no === $row->revision_no && $link->policy_hash === self::digest($p)
            && $link->terms_ref === $p['terms_ref'] && $quote->expires_at > PartnerRules::now()
            && ! in_array($row->state, ['converted', 'closed', 'cancelled'], true), 409, 'QUOTE_STALE');
        if ($accepted) {
            Guard::check($quote->state === 'accepted' && $link->acceptance_ref && $row->state === 'accepted'
                && DB::table('scene_quote_acceptances')->where(['quote_id' => $quote->id, 'terms_hash' => $quote->terms_hash,
                    'content_hash' => $quote->content_hash])->sharedLock()->first(), 409, 'ACCEPTANCE_REQUIRED');
        }
        $service = app(SceneProposalService::class);
        $service->assertIntegrity($quote);
        $service->assertUsable($quote, $row, $market->channel_id);

        return $p;
    }

    public static function hashes(object $quote, array $input): void
    {
        Guard::check(($input['version'] ?? null) === $quote->row_version && ($input['terms_hash'] ?? '') === $quote->terms_hash
            && ($input['content_hash'] ?? '') === $quote->content_hash, 409, 'VERSION_CONFLICT');
    }

    public static function key(\Illuminate\Http\Request $request, string $ref): string
    {
        return hash('sha256', $ref.'|'.$request->header('Idempotency-Key'));
    }
}
