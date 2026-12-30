<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Projects\FieldDispatch;
use Webkul\Shop\Services\Pc\Projects\ProjectScope;
use Webkul\Shop\Services\Pc\Projects\ServiceTickets;

final class FieldServiceController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.services';
    private const RESOURCE = 'service_record';
    private const READ_MARKETS = 'PC_SERVICE_ADMIN_MARKETS';
    private const WRITE_MARKETS = 'PC_SERVICE_ASSIGN_MARKETS';
    private const READ_ACTION = 'service.read';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => ServiceTickets::read($request, $ref, $i, $a, $m)), $ref);
    }

    public function assignTicket(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.assign', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => FieldDispatch::assign($a, $m, $ref, null, $i)), 'POST', 200);
    }

    public function completeTicket(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'service.task.complete', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => FieldDispatch::complete($a, $m, $ref, null, $i)), 'POST', 200, 'PC_SERVICE_COMPLETE_MARKETS');
    }

    public function assignTask(Request $request, string $ref, string $task): JsonResponse
    {
        return $this->modify($request, 'service.assign', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => FieldDispatch::assign($a, $m, $ref, $task, $i)), 'POST', 200);
    }

    public function completeTask(Request $request, string $ref, string $task): JsonResponse
    {
        return $this->modify($request, 'service.task.complete', $ref, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => FieldDispatch::complete($a, $m, $ref, $task, $i)), 'POST', 200, 'PC_SERVICE_COMPLETE_MARKETS');
    }

    public function projects(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            ProjectScope::run(static fn () => FieldDispatch::projects($request, $a, $m, $i, $ref)), $ref);
    }
}
