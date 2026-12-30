<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;
use Webkul\Shop\Services\Pc\Projects\ServiceTickets;

final class ServiceTicketController
{
    use PcAction;

    public function create(Request $request): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ServiceTickets::create($request, $input)), 202);
    }

    public function index(Request $request): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ServiceTickets::read($request, null, $input)));
    }

    public function show(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ServiceTickets::read($request, $ref, $input)));
    }
}
