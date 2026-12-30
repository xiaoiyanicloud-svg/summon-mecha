<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Pc\Skills\SkillLicenses;

final class SkillLicenseController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.skills';
    private const RESOURCE = 'skill_license';
    private const READ_MARKETS = 'PC_SKILL_ADMIN_MARKETS';
    private const WRITE_MARKETS = 'PC_SKILL_LICENSE_MARKETS';
    private const READ_ACTION = 'skill.read';

    public function read(Request $request): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static fn ($a, $m, $i) =>
            SkillLicenses::read($request, $a, $m, $i));
    }

    public function license(Request $request): JsonResponse
    {
        return $this->modify($request, 'skill.license.review', null, static fn ($a, $m, $i) =>
            SkillLicenses::act($a, $m, null, $i, 'license'), 'POST', 201);
    }

    public function device(Request $request): JsonResponse
    {
        return $this->modify($request, 'skill.device.review', null, static fn ($a, $m, $i) =>
            SkillLicenses::act($a, $m, null, $i, 'device'), 'POST', 201, 'PC_DEVICE_REVIEW_MARKETS');
    }

    public function freeze(Request $request, string $ref): JsonResponse
    {
        return $this->modify($request, 'skill.freeze', $ref, static fn ($a, $m, $i) =>
            SkillLicenses::act($a, $m, $ref, $i, 'freeze'), 'POST', 200, 'PC_SKILL_FREEZE_MARKETS');
    }
}
