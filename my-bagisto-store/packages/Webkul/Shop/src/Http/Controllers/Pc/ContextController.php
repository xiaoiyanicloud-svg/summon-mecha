<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionRuntime;

final class ContextController
{
    public function __construct(private MarketDirectory $directory, private RegionRuntime $runtime) {}

    public function markets(Request $request): JsonResponse
    {
        return PcResponse::data($request, ['items' => $this->directory->published($request->attributes->get('pc.locale'))]);
    }

    public function context(Request $request): JsonResponse
    {
        $market = $request->attributes->get('pc.market');
        $locale = $request->attributes->get('pc.locale');
        $area = null;
        if ($request->query->has('area_ref')) {
            if (Validator::make($request->query(), ['area_ref' => 'required|uuid'])->fails()) {
                return PcResponse::error($request, 422, 'VALIDATION_FAILED');
            }
            $area = $this->directory->areas($market)->where('ref', $request->query('area_ref'))->first();
            if (! $area || ! $this->directory->validArea($market, $area)) {
                return PcResponse::error($request, 403, 'MARKET_DENIED');
            }
        }

        return PcResponse::data($request, [
            'region' => $this->runtime->region, 'market' => $market->code, 'locale' => $locale,
            'area' => $area ? $this->directory->presentArea($market, $area, $locale) : null,
            'currency' => ['code' => $market->currency, 'exponent' => (int) $market->exponent],
            'features' => $area ? $this->directory->features($market, $area) : [],
            'session_state' => PcIdentity::current($request, false) ? 'authenticated' : 'guest',
            'subject_ref' => PcIdentity::fingerprint('browser.'.PcIdentity::subject($request)),
            'checkout_flows' => \Webkul\Shop\Services\Pc\Orders\CheckoutPolicy::flows($market),
            'advisor' => \Webkul\Shop\Services\Ai\Regional\RegionalAdvisor::capabilities($market),
            'account' => PcIdentity::capabilities($market),
            'inquiries' => \Webkul\Shop\Services\Inquiries\InquiryDesk::options($market),
            'attachments' => \Webkul\Shop\Services\Pc\PrivateProof::policy($market),
            'csrf_token' => $request->session()->token(), 'policy_rev' => (string) $market->policy_rev,
        ]);
    }

    public function areas(Request $request): JsonResponse
    {
        $market = $request->attributes->get('pc.market');
        $locale = $request->attributes->get('pc.locale');
        if ($market->status !== 'published') {
            return PcResponse::error($request, 403, 'MARKET_DENIED');
        }
        if (Validator::make($request->query(), [
            'country' => 'sometimes|string|size:2', 'subdivision' => 'sometimes|string|max:80',
            'mode' => 'sometimes|in:onsite,remote,shipping', 'flow' => 'sometimes|in:'.implode(',', MarketDirectory::FLOWS),
            'q' => 'sometimes|string|max:80', 'limit' => 'sometimes|integer|min:1|max:48',
            'cursor' => 'sometimes|string|max:2048', 'sort' => 'sometimes|in:newest',
        ])->fails()) {
            return PcResponse::error($request, 422, 'VALIDATION_FAILED');
        }
        if ($request->query('country', $market->country) !== $market->country) {
            return PcResponse::data($request, ['items' => [], 'next_cursor' => null]);
        }
        $query = $this->directory->areas($market);
        foreach (['mode', 'subdivision'] as $key) {
            if ($request->query->has($key)) {
                $query->where($key, $request->query($key));
            }
        }
        if ($term = $request->query('q')) {
            $like = '%'.addcslashes($term, '\\%_').'%';
            $query->where(fn ($q) => $q->where('city_code', 'like', $like)
                ->orWhere('label_i18n->'.$locale, 'like', $like));
        }
        $cursor = new PcCursor($request, 'public-areas', (string) $market->policy_rev);
        $last = $cursor->read($request->query('cursor'));
        if ($last === null) {
            return PcResponse::error($request, 409, 'CURSOR_STALE');
        }
        $items = [];
        $limit = (int) $request->query('limit', 24);
        $flow = $request->query('flow');
        $previous = null;
        $next = null;
        if ($last > 0) {
            $query->where('id', '<', $last);
        }
        foreach ($query->lazyByIdDesc(48) as $area) {
            if (! $this->directory->validArea($market, $area)
                || ($flow && empty($this->directory->features($market, $area)[$flow]))) {
                continue;
            }
            if (count($items) === $limit) {
                $next = $cursor->issue($previous);
                break;
            }
            $items[] = $this->directory->presentArea($market, $area, $locale);
            $previous = (int) $area->id;
        }

        return PcResponse::data($request, ['items' => $items, 'next_cursor' => $next]);
    }
}
