<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Ai\Regional\RegionalAdvisor;

final class AdvisorController
{
    use PcAction;

    public function events(Request $request): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            \Webkul\Shop\Services\Ai\Regional\AdvisorInteraction::record($request, $request->attributes->get('pc.market'), $input), 202);
    }

    public function handle(Request $request, string $market, ?string $ref = null): JsonResponse
    {
        return $this->respond($request, static function ($code, $values) use ($request, $ref) {
            $market = $request->attributes->get('pc.market');

            return $ref ? RegionalAdvisor::read($request, $market, $ref, $values)
                : RegionalAdvisor::turn($request, $market, $values);
        });
    }
}
