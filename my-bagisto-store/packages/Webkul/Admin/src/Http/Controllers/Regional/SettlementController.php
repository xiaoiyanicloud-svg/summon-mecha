<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\International\PartnerBill;

final class SettlementController
{
    use RunsMarketDesk;

    private const MODULE = 'intl.settlements';
    private const RESOURCE = 'partner_bill';
    private const READ_MARKETS = 'PC_SETTLEMENT_READ_MARKETS';
    private const WRITE_MARKETS = 'PC_SETTLEMENT_REVIEW_MARKETS';
    private const READ_ACTION = 'settlement.read';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            PartnerBill::read($request, $a, $m, $i, $ref), $ref);
    }

    public function prepare(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'settlement.prepare', $ref, static fn ($a, $m, $i) =>
            PartnerBill::change($a, $m, $ref, $i, 'prepare'), 'POST', 200, 'PC_SETTLEMENT_PREPARE_MARKETS');
    }

    public function review(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'settlement.review', $ref, static fn ($a, $m, $i) =>
            PartnerBill::change($a, $m, $ref, $i, 'review'), 'POST', 200);
    }

    public function void(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'settlement.review', $ref, static fn ($a, $m, $i) =>
            PartnerBill::change($a, $m, $ref, $i, 'void'), 'POST', 200);
    }

    public function ack(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'settlement.ack', $ref, static fn ($a, $m, $i) =>
            PartnerBill::change($a, $m, $ref, $i, 'ack'), 'POST', 200);
    }
}
