<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Market\PartnerDesk;

final class PartnerController
{
    use RunsRegionalOperation;

    public function index(Request $request): JsonResponse
    {
        return $this->run($request, 'partner.read', 'GET',
            fn ($actor) => PartnerDesk::read($actor, $request));
    }

    public function show(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'partner.read', 'GET',
            fn ($actor) => PartnerDesk::read($actor, $request, $ref));
    }

    public function create(Request $request): JsonResponse
    {
        return $this->run($request, 'partner.create', 'POST',
            fn ($actor, $input) => PartnerDesk::write($actor, $request, 'create', $input), 201);
    }

    public function review(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'partner.review', 'POST',
            fn ($actor, $input) => PartnerDesk::write($actor, $request, 'review', $input, $ref));
    }

    public function capability(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'partner.capability', 'PUT',
            fn ($actor, $input) => PartnerDesk::write($actor, $request, 'capability', $input, $ref));
    }
}
