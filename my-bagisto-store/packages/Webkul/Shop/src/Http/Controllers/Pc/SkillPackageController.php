<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Pc\Skills\ManualDelivery;
use Webkul\Shop\Services\Pc\Skills\SkillRights;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class SkillPackageController
{
    use PcAction;

    public function details(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            SkillRights::details(CustomerRecords::market($request), PcIdentity::current($request)->id, $ref, $input, $request->attributes->get('pc.locale')));
    }

    public function acknowledge(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ManualDelivery::act($request, $ref, $input, 'acknowledge'), 201);
    }

    public function delivery(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ManualDelivery::act($request, $ref, $input, 'delivery'), 201);
    }

    public function report(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            ManualDelivery::act($request, $ref, $input, 'report'), 201);
    }

    public function download(Request $request, string $market, string $ref, string $download): Response
    {
        try {
            [$handle, $size, $digest, $code] = DB::transaction(static fn () => ManualDelivery::download($request, $ref, $download));

            return new StreamedResponse(static function () use ($handle): void {
                try {
                    fpassthru($handle);
                } finally {
                    fclose($handle);
                }
            }, 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) $size,
                'Cache-Control' => 'private, no-store', 'Content-Disposition' => 'attachment; filename="skill-'.$digest.'.bin"',
                'X-Content-Type-Options' => 'nosniff', 'X-PC-Market' => $code, 'X-Content-SHA256' => $digest,
                'Referrer-Policy' => 'no-referrer']);
        } catch (Guard $e) {
            return PcResponse::error($request, $e->status, $e->reason);
        }
    }
}
