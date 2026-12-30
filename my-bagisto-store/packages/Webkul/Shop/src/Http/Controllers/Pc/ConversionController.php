<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Inquiries\InquiryClaim;
use Webkul\Shop\Services\Inquiries\RegionalRequests;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class ConversionController
{
    use PcAction;

    public function handle(Request $request, string $market, ?string $ref = null): JsonResponse
    {
        $route = $request->route()->getName();

        return $this->respond($request, static function ($code, $input) use ($request, $ref, $route) {
            Guard::check(RegionalModules::installed('pc.conversions'), 503, 'FEATURE_DISABLED');
            $market = $request->attributes->get('pc.market');
            if ($route === 'region.pc.inquiries.prepare') {
                return InquiryClaim::begin($request, $market, $ref, $input);
            }
            $user = PcIdentity::current($request, true, true);
            if ($route === 'region.pc.inquiries.claim') {
                return InquiryClaim::claim($request, $market, $user, $ref, $input);
            }
            if ($route === 'region.pc.requests.store') {
                Shape::valid(! array_diff(array_keys($input), ['inquiry_ref', 'version', 'contact', 'consent_version', 'facts',
                    'confirmed', 'original_text', 'scene_revision_ref', 'scene_ref', 'area_ref', 'flow']));
                $ref = $input['inquiry_ref'] ?? null;
                Shape::valid($ref === null || Shape::uuid($ref));
                $input['confirmation'] = $input['confirmed'] ?? false;
                $input['consent_rev'] = $input['consent_version'] ?? null;
                unset($input['confirmed'], $input['consent_version'], $input['inquiry_ref']);
            } else {
                Shape::valid(isset($input['target_kind'], $input['version']));
            }

            return RegionalRequests::submit($request, $market, $user, $input, $ref);
        }, in_array($route, ['region.pc.requests.store', 'region.pc.inquiries.convert'], true) ? 201 : 200);
    }
}
