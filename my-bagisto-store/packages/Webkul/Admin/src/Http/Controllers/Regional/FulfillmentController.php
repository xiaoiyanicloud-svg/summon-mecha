<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\International\DeliveryDesk;

final class FulfillmentController
{
    use RunsMarketDesk;

    private const MODULE = 'intl.delivery';
    private const RESOURCE = 'fulfillment';
    private const READ_MARKETS = 'PC_FULFILLMENT_MARKETS';
    private const WRITE_MARKETS = 'PC_FULFILLMENT_FOLLOW_MARKETS';
    private const READ_ACTION = 'fulfillment.read';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            DeliveryDesk::read($request, $a, $m, $i, $ref), $ref);
    }

    public function doassign(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'fulfillment.assign', $ref, static fn ($a, $m, $i) =>
            DeliveryDesk::change($a, $m, $ref, 'assign', $i), 'POST', 200, 'PC_FULFILLMENT_START_MARKETS');
    }

    public function doship(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'fulfillment.ship', $ref, static fn ($a, $m, $i) =>
            DeliveryDesk::change($a, $m, $ref, 'ship', $i), 'POST', 200, 'PC_FULFILLMENT_START_MARKETS');
    }

    public function dohandover(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'fulfillment.handover', $ref, static fn ($a, $m, $i) =>
            DeliveryDesk::change($a, $m, $ref, 'handover', $i), 'POST', 200);
    }

    public function doreturn(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'fulfillment.return', $ref, static fn ($a, $m, $i) =>
            DeliveryDesk::change($a, $m, $ref, 'return', $i), 'POST', 200);
    }

    public function doinspect(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'fulfillment.inspect', $ref, static fn ($a, $m, $i) =>
            DeliveryDesk::change($a, $m, $ref, 'inspect', $i), 'POST', 200);
    }

    public function docomplete(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'fulfillment.complete', $ref, static fn ($a, $m, $i) =>
            DeliveryDesk::change($a, $m, $ref, 'complete', $i), 'POST', 200);
    }
}
