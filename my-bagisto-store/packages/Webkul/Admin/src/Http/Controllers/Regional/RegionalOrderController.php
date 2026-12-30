<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerOrders;
use Webkul\Shop\Services\Pc\CustomerRecords;

final class RegionalOrderController
{
    use RunsMarketDesk;

    private const MODULE = 'pc.assets';
    private const RESOURCE = 'order';
    private const READ_MARKETS = 'PC_ADMIN_ORDER_MARKETS';
    private const READ_ACTION = 'order.read';

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->inspect($request, self::READ_ACTION, static function ($actor, $market, $input) use ($request, $ref) {
            Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['cursor', 'limit', 'status', 'from', 'to']));
            $orders = DB::table('orders')->where('channel_id', $market->channel_id);
            if ($market->runtime_region !== 'CN') {
                $orders->whereExists(static fn ($q) => $q->selectRaw('1')->from('pc_asset_scopes as a')
                    ->where(['a.market_id' => $market->id, 'a.kind' => 'orders'])
                    ->whereColumn('a.record_id', 'orders.id')->whereColumn('a.customer_id', 'orders.customer_id'));
            }
            if ($ref) {
                $order = CustomerRecords::locate($orders, $market, 'orders', $ref);

                return CustomerOrders::project($market, $order, true);
            }
            CustomerOrders::dates($orders, $input);
            if (isset($input['status'])) {
                Shape::valid(is_string($input['status']) && preg_match('/^[a-z][a-z_-]{0,39}$/D', $input['status']));
                $orders->where('status', $input['status']);
            }

            return CustomerRecords::page($request, $orders, 'admin.orders.'.$actor->subject, $input,
                static fn ($order) => CustomerOrders::project($market, $order, false), $market->runtime_region);
        }, $ref);
    }
}
