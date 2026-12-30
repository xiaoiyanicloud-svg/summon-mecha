<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Admin\Services\Regional\BusinessScope;
use Webkul\Shop\Services\Pc\International\RefundOrder;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class RefundController
{
    use RunsMarketDesk;

    private const MODULE = 'intl.refunds';
    private const RESOURCE = 'international_refund';
    private const READ_MARKETS = 'PC_FINANCE_MARKETS';
    private const WRITE_MARKETS = 'PC_INTL_REFUND_MARKETS';
    private const READ_ACTION = 'finance.read';

    public function store(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'finance.refund', $ref, static function ($a, $m, $i) use ($ref, $request) {
            Guard::check(BusinessScope::visible($a, $m->code, 'order.read', 'PC_ADMIN_ORDER_MARKETS'));

            return RefundOrder::request($a, $m, $ref, $i, $request->header('Idempotency-Key'));
        }, 'POST', 202);
    }

    public function bank(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'finance.review', $ref, static fn ($a, $m, $i) =>
            RefundOrder::bank($a, $m, $ref, $i), 'POST', 200, 'PC_FINANCE_REVIEW_MARKETS');
    }
}
