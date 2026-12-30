<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\CustomerAssets;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;

final class CustomerController
{
    use PcAction;

    public function handle(Request $request, string $market, ?string $ref = null): JsonResponse
    {
        $action = substr($request->route()->getName(), strlen('region.pc.'));

        return $this->respond($request, function ($code, $values) use ($request, $action, $ref) {
            $market = CustomerRecords::market($request);
            $write = $request->getRealMethod() !== 'GET';
            $customer = PcIdentity::current($request, true, $write);
            if ($write) {
                return CustomerAssets::write($request, $market, $customer, $action, $values, $ref);
            }
            if (str_starts_with($action, 'orders.')) {
                return CustomerOrders::read($request, $market, $customer, $ref, $values);
            }

            return CustomerAssets::read($request, $market, $customer, $action, $values);
        }, $action === 'address.add' ? 201 : 200);
    }
}
