<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;
use Webkul\Admin\DataGrids\Regional\MarketDataGrid;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminMarketFeatures;
use Webkul\Shop\Services\Region\PcResponse;

final class MarketsController
{
    use RunsRegionalOperation;

    public function update(Request $request, string $ref): JsonResponse
    {
        return $this->run($request, 'market.configure', 'PUT',
            fn ($actor, $input) => AdminMarketFeatures::update($actor, $request, $ref, $input));
    }

    public function __invoke(Request $request): JsonResponse
    {
        if (! self::valid($request)) {
            return PcResponse::error($request, 400, 'INVALID_REQUEST');
        }
        try {
            $access = $request->attributes->get(AdminAccess::class);
            if (! $access || ! ($grid = new MarketDataGrid($access, $request->query('market')))->allowed()) {
                return PcResponse::error($request, 403, 'ACTION_DENIED');
            }

            return PcResponse::data($request, $grid->process())->header('X-Admin-Scope', $access->fingerprint());
        } catch (Throwable) {
            return PcResponse::error($request, 503, 'REGION_UNAVAILABLE');
        }
    }

    public static function valid(Request $request, array $extra = []): bool
    {
        $q = $request->query->all();

        return $request->getRealMethod() === 'GET' && $request->getContent() === ''
            && ! array_diff(array_keys($q), ['market', 'page', ...$extra])
            && (! isset($q['market']) || (is_string($q['market']) && preg_match('/^[a-z][a-z0-9-]{1,31}$/D', $q['market'])))
            && (! isset($q['page']) || (is_string($q['page']) && preg_match('/^[1-9][0-9]{0,4}$/D', $q['page'])));
    }
}
