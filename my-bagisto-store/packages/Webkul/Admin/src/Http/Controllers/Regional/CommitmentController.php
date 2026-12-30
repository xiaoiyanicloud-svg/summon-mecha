<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Projects\ProjectCommercial;
use Webkul\Shop\Services\Pc\Projects\ProjectHolds;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;

final class CommitmentController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.reservations';
    private const RESOURCE = 'project_quote';
    private const READ_MARKETS = 'PC_PROJECT_ADMIN_MARKETS';
    private const WRITE_MARKETS = 'PC_PROJECT_HOLDS_MARKETS';
    private const READ_ACTION = 'scene.read';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectCommercial::read($request, $a, $m, $i, $ref)), $ref);
    }

    public function hold(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.reserve', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectHolds::change($a, $m, $ref, $i, false, ProjectScope::key($request, $ref))), 'POST', 200);
    }

    public function release(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.reserve', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectHolds::change($a, $m, $ref, $i, true, ProjectScope::key($request, $ref))), 'POST', 200, 'PC_PROJECT_RELEASE_MARKETS');
    }

    public function record(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.commercial.record', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectCommercial::action($a, $m, $ref, $i, false, ProjectScope::key($request, $ref))), 'POST', 201, 'PC_PROJECT_RECORD_MARKETS');
    }

    public function review(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'scene.commercial.review', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectCommercial::action($a, $m, $ref, $i, true, ProjectScope::key($request, $ref))), 'POST', 200, 'PC_PROJECT_REVIEW_MARKETS');
    }
}
