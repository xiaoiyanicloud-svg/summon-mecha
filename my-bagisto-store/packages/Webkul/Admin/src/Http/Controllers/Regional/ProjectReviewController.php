<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Projects\ProjectReview;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;

final class ProjectReviewController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.project_actions';
    private const RESOURCE = 'project';
    private const READ_MARKETS = 'PC_PROJECT_PROGRESS_MARKETS';
    private const WRITE_MARKETS = 'PC_PROJECT_ACTION_MARKETS';
    private const READ_ACTION = 'service.progress';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::read($request, $a, $m, $i, $ref)), $ref);
    }

    public function evaluate(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.evaluate', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'evaluate')), 'POST', 200, 'PC_PROJECT_EVALUATE_MARKETS');
    }

    public function review(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.review', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'review')), 'POST', 200, 'PC_PROJECT_REVIEW_MARKETS');
    }

    public function cancel(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.cancel', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'cancel')), 'POST', 200, 'PC_PROJECT_CANCEL_MARKETS');
    }

    public function rectify(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.rectify', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'rectify')), 'POST', 200, 'PC_PROJECT_RECTIFY_MARKETS');
    }

    public function returned(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.returned', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'returned')), 'POST', 200, 'PC_PROJECT_RETURNED_MARKETS');
    }

    public function resolve(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.resolve', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'resolve')), 'POST', 200, 'PC_PROJECT_RESOLVE_MARKETS');
    }

    public function record(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.record', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'record')), 'POST', 200, 'PC_PROJECT_RECORD_MARKETS');
    }

    public function verify(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.verify', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'verify')), 'POST', 200, 'PC_PROJECT_VERIFY_MARKETS');
    }

    public function settle(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.settle', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ProjectReview::handle($a, $m, $ref, $i, 'settle')), 'POST', 200, 'PC_PROJECT_SETTLE_MARKETS');
    }
}
