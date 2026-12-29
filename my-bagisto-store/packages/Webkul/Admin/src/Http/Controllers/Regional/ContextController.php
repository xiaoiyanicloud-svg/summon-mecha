<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Region\PcResponse;

final class ContextController
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! AdminInstallation::enabled()) {
            return PcResponse::error($request, 404, 'NOT_FOUND');
        }
        if ($request->getRealMethod() !== 'GET' || $request->query->count() || $request->getContent() !== '') {
            return PcResponse::error($request, 400, 'INVALID_REQUEST');
        }
        try {
            $access = $request->attributes->get(AdminAccess::class);

            return $access ? PcResponse::data($request, $access->context())->header('X-Admin-Scope', $access->fingerprint())
                : PcResponse::error($request, 403, 'ACTION_DENIED');
        } catch (Throwable) {
            return PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
        }
    }
}
