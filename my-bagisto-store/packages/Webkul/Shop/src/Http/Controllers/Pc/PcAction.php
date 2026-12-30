<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

trait PcAction
{
    protected function respond(Request $request, callable $action, int $status = 200): JsonResponse
    {
        try {
            $values = $request->query->all();
            unset($values['locale']);
            if ($request->getRealMethod() !== 'GET') {
                Guard::check(! $values && strlen($request->getContent()) <= 131072, 400, 'INVALID_REQUEST');
                try {
                    $values = json_decode($request->getContent() ?: '{}', true, 24, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new Guard(400, 'INVALID_REQUEST');
                }
                Guard::check(is_array($values) && (! $values || ! array_is_list($values)), 400, 'INVALID_REQUEST');
            }
            $code = $request->attributes->get('pc.market')->code;
            $body = DB::transaction(static fn () => $action($code, $values), 3);

            return PcResponse::data($request, $body, $status);
        } catch (Guard $error) {
            return PcResponse::error($request, $error->status, $error->reason);
        }
    }
}
