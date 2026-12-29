<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Admin\Services\Regional\AdminGrants;
use Webkul\Admin\Services\Regional\AdminTickets;

final class GrantController
{
    use RunsRegionalOperation;

    public function index(Request $request): JsonResponse
    {
        return $this->run($request, 'regional.grants.read', 'GET',
            fn ($actor) => AdminGrants::listing($actor, $request));
    }

    public function update(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'regional.grants.write', 'PUT',
            fn ($actor, $input) => AdminGrants::update($actor, $request, $ref, $input));
    }

    public function issue(Request $request): JsonResponse
    {
        return $this->run($request, 'regional.switch', 'POST',
            fn ($actor, $input) => AdminTickets::issue($actor, $request, $input));
    }
}
