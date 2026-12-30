<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\Projects\ProjectDetails;
use Webkul\Shop\Services\Pc\Projects\ProjectOrders;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;

final class ProjectOrderController
{
    use PcAction;

    public function convert(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ProjectOrders::convert($request, CustomerRecords::market($request), PcIdentity::current($request, true, true), $ref, $input)), 201);
    }

    public function show(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ProjectScope::run(static fn () => ProjectDetails::read(CustomerRecords::market($request), PcIdentity::current($request)->id, $ref, $input)));
    }
}
