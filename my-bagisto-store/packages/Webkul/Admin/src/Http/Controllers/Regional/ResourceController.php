<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Market\ResourceDesk;

final class ResourceController
{
    use RunsRegionalOperation;

    public function index(Request $request): JsonResponse
    {
        return $this->run($request, 'resource.read', 'GET',
            fn ($actor) => ResourceDesk::read($actor, $request));
    }

    public function pause(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'resource.pause', 'POST',
            fn ($actor, $input) => ResourceDesk::pause($actor, $request, $ref, $input));
    }
}
