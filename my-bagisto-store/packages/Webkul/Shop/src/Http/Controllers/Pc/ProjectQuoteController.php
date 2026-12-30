<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\Projects\ProjectQuotes;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;

final class ProjectQuoteController
{
    use PcAction;

    public function index(Request $request): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () =>
                ProjectQuotes::requests($request, CustomerRecords::market($request), PcIdentity::current($request)->id, null, $input)));
    }

    public function show(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () =>
                ProjectQuotes::requests($request, CustomerRecords::market($request), PcIdentity::current($request)->id, $ref, $input)));
    }

    public function quote(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () =>
                ProjectQuotes::quote(CustomerRecords::market($request), PcIdentity::current($request)->id, $ref, $input)));
    }

    public function supplement(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () =>
                ProjectQuotes::act($request, CustomerRecords::market($request), PcIdentity::current($request, true, true), $ref, 'supplement', $input)));
    }

    public function accept(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () =>
                ProjectQuotes::act($request, CustomerRecords::market($request), PcIdentity::current($request, true, true), $ref, 'accept', $input)));
    }

    public function reject(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () =>
                ProjectQuotes::act($request, CustomerRecords::market($request), PcIdentity::current($request, true, true), $ref, 'reject', $input)));
    }
}
