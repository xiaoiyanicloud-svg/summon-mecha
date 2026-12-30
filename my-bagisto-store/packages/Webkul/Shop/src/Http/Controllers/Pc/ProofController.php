<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class ProofController
{
    use PcAction;

    public function upload(Request $request): JsonResponse
    {
        try {
            Guard::check(! array_diff(array_keys($request->query->all()), ['locale']), 400, 'INVALID_REQUEST');

            return PcResponse::data($request, DB::transaction(fn () => PrivateProof::upload($request)), 202);
        } catch (Guard $error) {
            return PcResponse::error($request, $error->status, $error->reason);
        }
    }

    public function read(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, fn ($code, $input) => PrivateProof::read($request, $ref, $input));
    }
}
