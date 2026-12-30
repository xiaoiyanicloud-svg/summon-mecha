<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\Orders\DomesticPricing;
use Webkul\Shop\Services\Pc\Orders\PreviewBook;
use Webkul\Shop\Services\Pc\PcIdentity;

final class CheckoutController
{
    use PcAction;

    public function preview(Request $request): JsonResponse
    {
        return $this->respond($request, static function (string $code, array $input) use ($request) {
            $market = CustomerRecords::market($request);
            $customer = PcIdentity::current($request, false);
            $result = $market->runtime_region === 'INTL'
                ? \Webkul\Shop\Services\Pc\International\InternationalPricing::calculate($market, $customer, $input)
                : DomesticPricing::calculate($market, $customer, $input);

            return PreviewBook::issue($request, $customer, $input, $result);
        });
    }

    public function store(Request $request): JsonResponse
    {
        return $this->respond($request, static fn (string $code, array $input) =>
            \Webkul\Shop\Services\Pc\Orders\DomesticCheckout::submit($request, $input), 201);
    }
}
