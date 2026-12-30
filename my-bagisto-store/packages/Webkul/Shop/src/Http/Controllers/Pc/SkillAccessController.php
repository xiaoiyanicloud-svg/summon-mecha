<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Skills\SkillAccess;

final class SkillAccessController
{
    use PcAction;

    public function handle(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, static fn ($code, $input) =>
            SkillAccess::check($request, $ref, $input));
    }
}
