<?php

declare(strict_types=1);

namespace Webkul\Admin\Http\Controllers\Regional;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Services\Regional\BusinessScope;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

final class CustomerController
{
    use RunsRegionalOperation;

    public function read(Request $request, ?string $ref = null): JsonResponse
    {
        return $this->run($request, 'customer.read', 'GET', fn ($access) => DB::transaction(static function () use ($access, $ref, $request) {
            $actor = $access->locked();
            $market = BusinessScope::market($actor, $request, 'customer.read', 'PC_ADMIN_CUSTOMER_MARKETS');
            Guard::check(RegionalModules::installed('pc.assets'), 503, 'FEATURE_DISABLED');
            $input = $request->query->all();
            Shape::valid(! array_diff(array_keys($input), $ref ? [] : ['cursor', 'limit', 'q']) && is_string($input['q'] ?? ''));
            $query = DB::table('customers')->whereIn('id',
                DB::table('pc_customer_links')->where('market_id', $market->id)->select('customer_id'));
            $public = static function ($user) use ($market) {
                $link = DB::table('pc_customer_links')->where(['market_id' => $market->id, 'customer_id' => $user->id])->first();

                return ['ref' => $link->ref, 'display_name' => trim($user->first_name.' '.$user->last_name),
                    'status' => $user->status && ! $user->is_suspended ? 'active' : 'inactive',
                    'contacts' => CustomerRecords::masked($user)];
            };
            if ($ref !== null) {
                $id = DB::table('pc_customer_links')->where(['market_id' => $market->id, 'ref' => $ref])->value('customer_id');
                $user = $query->where('id', $id)->first();
                Guard::check($user !== null, 404, 'NOT_FOUND');
                $counts = [];
                foreach (['orders', 'entitlements', 'devices', 'after_sales'] as $kind) {
                    $counts[$kind] = CustomerRecords::owned($market, $id, $kind)->count();
                }

                return $public($user) + ['counts' => $counts];
            }
            $q = trim($input['q'] ?? '');
            if ($q !== '') {
                Shape::valid(mb_strlen($q) <= 100);
                $query->where(fn ($sub) => $sub->whereRaw('LOCATE(?, first_name) > 0', [$q])
                    ->orWhereRaw('LOCATE(?, last_name) > 0', [$q])->orWhere('email', $q));
            }

            return CustomerRecords::page($request, $query, $actor->fingerprint().'.'.$market->code, $input,
                $public, $market->runtime_region);
        }, 3));
    }
}
