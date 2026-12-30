<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Catalog\MasterDirectory;

final class MasterController
{
    use RunsRegionalOperation;

    public function index(Request $request): JsonResponse
    {
        return $this->run($request, 'catalog.master.read', 'GET', fn ($actor) => MasterDirectory::listing($actor, $request));
    }

    public function show(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'catalog.master.read', 'GET', fn ($actor) => MasterDirectory::listing($actor, $request, $ref));
    }
}
