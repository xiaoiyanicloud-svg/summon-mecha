<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\AccountAccess;
use Webkul\Shop\Services\Region\PcResponse;

final class AccountController
{
    use PcAction;

    public function handle(Request $request): JsonResponse
    {
        $action = substr($request->route()->getName(), strlen('region.pc.'));
        $status = match ($action) {
            'register' => $request->input('verification_ref') ? 201 : 202,
            'reset' => $request->input('step') === 'request' ? 202 : 200,
            'link' => $request->has('identifier') ? 202 : 200,
            default => 200,
        };
        try {
            return $this->respond($request, fn ($code, $values) => AccountAccess::handle($request, $action, $values), $status);
        } catch (UniqueConstraintViolationException) {
            return PcResponse::error($request, 409, 'STATE_CONFLICT');
        }
    }
}
