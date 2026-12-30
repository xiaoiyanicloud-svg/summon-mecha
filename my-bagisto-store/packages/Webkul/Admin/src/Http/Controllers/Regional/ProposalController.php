<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Projects\ProjectQuotes;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;
use Webkul\Shop\Services\Pc\Projects\ProposalDesk;

final class ProposalController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.quotes';
    private const RESOURCE = 'project_request';
    private const READ_MARKETS = 'PC_PROJECT_ADMIN_MARKETS';
    private const WRITE_MARKETS = 'PC_PROJECT_QUOTE_MARKETS';
    private const READ_ACTION = 'scene.read';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectQuotes::requests($request, $m, null, $ref, $i, $a)), $ref);
    }

    public function proposal(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.design', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProposalDesk::designOrReview($a, $m, $ref, $i, false)), 'POST', 201);
    }

    public function designReview(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.design.review', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProposalDesk::designOrReview($a, $m, $ref, $i, true)), 'POST', 200);
    }

    public function draft(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.quote', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProposalDesk::draft($a, $m, $ref, $i)), 'POST', 201);
    }

    public function transition(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.quote', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProposalDesk::transition($a, $m, $ref, $i, false)), 'POST', 200);
    }

    public function quoteReview(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.quote.review', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProposalDesk::transition($a, $m, $ref, $i, true)), 'POST', 200);
    }
}
