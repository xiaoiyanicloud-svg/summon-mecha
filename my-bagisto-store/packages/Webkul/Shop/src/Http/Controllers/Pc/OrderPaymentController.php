<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Orders\DomesticPayment;

final class OrderPaymentController
{
    use PcAction;

    public function start(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) => DomesticPayment::run($request, $ref, $input, 'start'), 201);
    }

    public function notice(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) => DomesticPayment::run($request, $ref, $input, 'notice'), 202);
    }

    public function query(Request $request, string $market, string $ref, string $attempt): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) => DomesticPayment::run($request, $ref, $input, 'query', $attempt));
    }
}
