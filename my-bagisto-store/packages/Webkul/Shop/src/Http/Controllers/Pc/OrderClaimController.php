<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\International\InternationalClaims;
use Webkul\Shop\Services\Pc\Orders\DomesticAfterSales;

final class OrderClaimController
{
    use PcAction;

    public function store(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            CustomerRecords::market($request)->runtime_region === 'INTL'
                ? InternationalClaims::claim($request, $ref, $input) : app(DomesticAfterSales::class)->claim($request, $ref, $input), 202);
    }

    public function show(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            CustomerRecords::market($request)->runtime_region === 'INTL'
                ? InternationalClaims::readCase($request, $ref, $input) : DomesticAfterSales::readCase($request, $ref, $input));
    }
}
