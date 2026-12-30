<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Projects\ProjectActions;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;

final class ProjectActionController
{
    use PcAction;

    public function acceptance(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ProjectActions::submit($request, $ref, 'acceptance', $input)));
    }

    public function actions(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ProjectActions::submit($request, $ref, 'actions', $input)), 202);
    }

    public function decision(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ProjectActions::submit($request, $ref, 'decision', $input)));
    }
}
