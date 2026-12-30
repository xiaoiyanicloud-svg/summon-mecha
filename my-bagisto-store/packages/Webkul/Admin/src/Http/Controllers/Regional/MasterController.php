<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Catalog\MasterDirectory;
use Webkul\Shop\Services\Catalog\MasterPublication;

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

    public function publish(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'catalog.master.publish', 'POST',
            fn ($actor, $input) => MasterPublication::issue($actor, $request, $ref, 'publish', $input), 201);
    }

    public function withdraw(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'catalog.master.withdraw', 'POST',
            fn ($actor, $input) => MasterPublication::issue($actor, $request, $ref, 'withdraw', $input));
    }
}
