<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\International\InternationalClaims;

final class InternationalClaimController
{
    use RunsMarketDesk;

    private const MODULE = 'intl.refunds';
    private const RESOURCE = 'order_claim';
    private const READ_MARKETS = 'PC_INTL_CLAIM_ADMIN';
    private const WRITE_MARKETS = 'PC_INTL_CLAIM_REVIEW';
    private const READ_ACTION = 'after_sale.read';

    public function claims(Request $request): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            InternationalClaims::queue($request, $a, $m, $i));
    }

    public function decision(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'after_sale.review', $ref, static fn ($a, $m, $i) =>
            InternationalClaims::decide($a, $m, $ref, $i));
    }
}
