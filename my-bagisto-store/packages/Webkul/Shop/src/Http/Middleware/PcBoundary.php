<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\PcResponse;
use Webkul\Shop\Services\Region\RegionRuntime;

final class PcBoundary
{
    public function __construct(private RegionRuntime $runtime, private MarketDirectory $markets) {}

    public function handle(Request $request, Closure $next): Response
    {
        $market = $request->route('market');
        $key = 'pc:'.$this->runtime->region.':'.hash('sha256', (string) $request->server->get('REMOTE_ADDR'));
        if (RateLimiter::increment($key, 60) > 1800) {
            return PcResponse::error($request, 429, 'RATE_LIMITED')->header('Retry-After', '60');
        }
        $proof = $request->route()->getName() === 'region.pc.proofs.create' && $request->getRealMethod() === 'POST'
            && str_starts_with(strtolower((string) $request->header('Content-Type')), 'multipart/form-data;');
        if ($request->getRealMethod() !== 'GET' && ! $proof && ! $request->isJson()) {
            return PcResponse::error($request, 415, 'INVALID_REQUEST');
        }
        if ($request->getMethod() !== $request->getRealMethod()
            || $this->forbidden($request->query->all()) || $this->forbidden($request->request->all())) {
            return PcResponse::error($request, 400, 'INVALID_REQUEST');
        }
        $locale = $request->query('locale');
        if ($locale !== null && ! in_array($locale, ['zh', 'en', 'ja'], true)) {
            return PcResponse::error($request, 422, 'VALIDATION_FAILED');
        }
        $request->attributes->set('pc.locale', $locale ?? $request->getPreferredLanguage(['zh', 'en', 'ja']) ?? 'zh');
        if ($market !== null) {
            $entry = $this->markets->find($market);
            if (! $entry) {
                return PcResponse::error($request, 404, 'MARKET_UNKNOWN');
            }
            $request->attributes->set('pc.market', $entry);
        }

        return $next($request);
    }

    private function forbidden(array $values): bool
    {
        foreach ($values as $name => $value) {
            if (in_array(strtolower((string) $name), ['db', 'database', 'connection', 'region', 'region_override',
                'market', 'market_id', 'channel_id', 'buyer_id', 'customer_id', 'approved', 'paid', '_method'], true)
                || (is_array($value) && $this->forbidden($value))) {
                return true;
            }
        }

        return false;
    }
}
