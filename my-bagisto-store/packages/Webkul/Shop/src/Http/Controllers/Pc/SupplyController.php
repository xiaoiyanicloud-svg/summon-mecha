<?php

declare(strict_types=1);

namespace Webkul\Shop\Http\Controllers\Pc;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\Availability;
use Webkul\Shop\Services\Market\PublicSupply;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class SupplyController
{
    use PcAction;

    public function __construct(private Availability $availability, private PublicSupply $supply) {}

    public function show(Request $request, string $market, string $ref): JsonResponse
    {
        return $this->respond($request, function (string $code, array $query) use ($ref) {
            Shape::fields($query, ['flow', 'area_ref']);
            Shape::valid(in_array($query['flow'], MarketDirectory::FLOWS, true) && Shape::uuid($query['area_ref']));
            $market = $this->supply->market($code);
            $offer = DB::table('market_offers as o')->join('site_listings as l', 'l.id', '=', 'o.listing_id')
                ->join('market_supply_sources as s', 's.id', '=', 'o.source_id')->join('local_catalog_links as k', 'k.id', '=', 'l.link_id')
                ->where(['o.market_id' => $market->id, 's.market_id' => $market->id, 'l.market_id' => $market->id,
                    'o.ref' => $ref, 'o.state' => 'active', 'l.flow' => $query['flow']])->sharedLock()
                ->first(['o.ref', 'o.service_mode', 's.sku_ref', 'k.public_ref']);
            Guard::check($offer && $offer->ref === $ref, 404, 'NOT_FOUND');
            $input = ['public_id' => $offer->public_ref, 'variant_ref' => $offer->sku_ref, 'offer_ref' => $offer->ref,
                'plan' => $query + ['mode' => $offer->service_mode, 'quantity' => 1]];
            $state = $this->availability->assess($code, $input);

            return ['public_id' => $offer->public_ref, 'variant_ref' => $offer->sku_ref, 'offer_ref' => $ref,
                'mode' => $offer->service_mode, 'limits' => ['max_units' => $state['facts']['authority']['max_units'] ?? null],
                'price' => $state['decision']['price'], 'availability' => $state['decision']];
        });
    }

    public function check(Request $request): JsonResponse
    {
        return $this->respond($request, function (string $code, array $values) use ($request) {
            $owner = ($values['plan']['flow'] ?? '') === 'skills' && isset($values['plan']['device_ref'])
                ? \Webkul\Shop\Services\Pc\PcIdentity::current($request)->id : null;
            $state = $this->availability->assess($code, $values, '', $owner);

            return Availability::projection($state);
        });
    }
}
