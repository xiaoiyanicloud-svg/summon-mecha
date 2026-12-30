<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Inquiries\InquiryDesk;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class InquiryController
{
    use PcAction;

    public function handle(Request $request, string $market, ?string $ref = null): JsonResponse
    {
        $write = $request->getRealMethod() === 'POST';

        return $this->respond($request, function ($code, $values) use ($request, $ref, $write) {
            Guard::check(RegionalModules::installed('pc.inquiries'), 503, 'FEATURE_DISABLED');
            $market = $request->attributes->get('pc.market');
            $customer = PcIdentity::current($request, ! $write && ! $ref, $write);
            if ($write) {
                return InquiryDesk::accept($request, $market, $customer, $values);
            }
            if ($ref) {
                Guard::check(! $values, 400, 'INVALID_REQUEST');

                return \Webkul\Shop\Services\Inquiries\InquiryClaim::detail($request, $market, $customer,
                    InquiryDesk::find($request, $market, $customer, $ref));
            }

            return InquiryDesk::index($request, $market, $customer, $values);
        }, $write ? 202 : 200);
    }
}
