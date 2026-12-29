<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Admin\Services\Regional\AdminSessions;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class ExchangeController
{
    public function accept(Request $request): Response
    {
        try {
            $market = AdminSessions::accept($request, AdminInstallation::verify($request));

            return redirect()->route('admin.regional.home', ['market' => $market], 303);
        } catch (Guard $failure) {
            return PcResponse::error($request, $failure->status, $failure->reason);
        } catch (Throwable) {
            return PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
        }
    }

    public function audits(Request $request): Response
    {
        $id = (string) Str::uuid();
        $request->attributes->set('pc.request_id', $id);
        try {
            Guard::check($request->getRealMethod() === 'GET' && $request->getContent() === '', 400, 'INVALID_REQUEST');
            $actor = $request->attributes->get(AdminAccess::class);
            Guard::check($actor !== null);
            $page = AdminAudit::listing($actor, $request);

            return PcResponse::data($request, $page)->header('X-Admin-Scope', $actor->fingerprint());
        } catch (Guard $failure) {
            return PcResponse::error($request, $failure->status, $failure->reason);
        } catch (Throwable) {
            return PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
        }
    }
}
