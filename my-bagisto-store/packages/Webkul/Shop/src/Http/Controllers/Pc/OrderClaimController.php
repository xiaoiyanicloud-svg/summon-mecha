<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Orders\DomesticAfterSales;

final class OrderClaimController
{
    use PcAction;

    public function store(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            app(DomesticAfterSales::class)->claim($request, $ref, $input), 202);
    }

    public function show(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) => DomesticAfterSales::readCase($request, $ref, $input));
    }
}
