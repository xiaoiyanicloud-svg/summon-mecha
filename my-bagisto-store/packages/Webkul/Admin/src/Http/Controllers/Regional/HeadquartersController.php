<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Pc\Reporting\Headquarters;

final class HeadquartersController
{
    use RunsRegionalOperation;

    public function summary(Request $request): JsonResponse
    {
        return $this->run($request, 'hq.summary', 'GET', static fn ($actor) =>
            DB::transaction(static fn () => Headquarters::read($request, $actor->locked()), 3));
    }
}
