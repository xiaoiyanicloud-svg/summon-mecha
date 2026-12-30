<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

trait RunsRegionalOperation
{
    private function run(Request $request, string $action, string $method, callable $execute, int $success = 200): JsonResponse
    {
        $id = $request->attributes->get('pc.request_id') ?? (string) Str::uuid();
        $request->attributes->set('pc.request_id', $id);
        $actor = null;
        try {
            Guard::check($request->getRealMethod() === $method, 400, 'INVALID_REQUEST');
            if ($method !== 'GET') {
                Guard::check($request->headers->get('Origin') === $request->getSchemeAndHttpHost());
            }
            $actor = $request->attributes->get(AdminAccess::class);
            Guard::check($actor !== null);
            if ($method === 'GET') {
                Guard::check($request->getContent() === '', 400, 'INVALID_REQUEST');
                $data = $execute($actor);
            } else {
                Guard::check($request->headers->get('Origin') === $actor->installation->origin);
                Guard::check($request->isJson() && ! $request->query->count() && strlen($request->getContent()) <= 16384
                    && ! $request->headers->has('X-HTTP-Method-Override') && $request->headers->has('X-CSRF-TOKEN'),
                    400, 'INVALID_REQUEST');
                $input = $request->json()->all();
                $data = DB::transaction(fn () => $execute($actor->locked(), $input), 3);
            }

            return PcResponse::data($request, $data, $success)->header('X-Admin-Scope', $actor->fingerprint())
                ->header('Referrer-Policy', 'no-referrer');
        } catch (Guard $failure) {
            try {
                if ($actor && ($actor->installation->grantsEnabled() || $actor->installation->signing())) {
                    $market = array_key_first($actor->scopes[$actor->installation->region]);
                    AdminAudit::append($actor->subject, $market, $action, 'request', null, 'denied', $failure->reason, $id);
                }
            } catch (Throwable) {
                return PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
            }

            return PcResponse::error($request, $failure->status, $failure->reason);
        } catch (Throwable) {
            return PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
        }
    }
}
