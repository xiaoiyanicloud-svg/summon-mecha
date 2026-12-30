<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\CatalogFields;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\PcCursor;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

final class CustomerRecords
{
    public static function market(Request $request, string $switch = 'PC_ASSET_MARKETS'): object
    {
        $market = clone $request->attributes->get('pc.market');
        Guard::check($market->status === 'published' && in_array($market->code, explode(',', (string) getenv($switch, true)), true)
            && RegionalModules::installed('pc.assets'), 503, 'FEATURE_DISABLED');
        $market->runtime_region = app(RegionRuntime::class)->region;

        return $market;
    }

    public static function ref(object $market, string $kind, int $id): string
    {
        return CatalogFields::ref($market, 'owned.'.$kind, $id);
    }

    /** 外部引用永远在已按客户及市场收窄的集合内解析。 */
    public static function locate(Builder $query, object $market, string $kind, string $ref, bool $lock = false): object
    {
        Shape::valid(Shape::uuid($ref));
        foreach ((clone $query)->reorder('id')->select('id')->cursor() as $row) {
            if (hash_equals(self::ref($market, $kind, $row->id), $ref)) {
                $match = $query->where('id', $row->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
                Guard::check($match !== null, 404, 'NOT_FOUND');

                return $match;
            }
        }
        throw new Guard(404, 'NOT_FOUND');
    }

    public static function version(object $row): string
    {
        return substr(PcIdentity::fingerprint(Shape::encode((array) $row)), 0, 32);
    }

    public static function attach(object $market, int $customer, string $kind, int $id, ?int $area = null): void
    {
        $key = ['market_id' => $market->id, 'customer_id' => $customer, 'kind' => $kind, 'record_id' => $id];
        DB::table('pc_asset_scopes')->updateOrInsert($key, ['area_id' => $area, 'updated_at' => now('UTC')]);
    }

    public static function owned(object $market, int $customer, string $kind): Builder
    {
        $table = match ($kind) {
            'addresses' => 'addresses', 'favorites' => 'wishlist_items', 'after_sales' => 'after_sale',
            'devices' => 'devices', 'entitlements' => 'skill_entitlements', 'orders' => 'orders',
            default => throw new Guard(422, 'VALIDATION_FAILED'),
        };
        $q = DB::table($table)->where('customer_id', $customer);
        if ($kind === 'addresses') {
            $q->where('address_type', 'customer')->whereNull('order_id')->whereNull('cart_id');
        } elseif ($kind === 'favorites') {
            $q->where('channel_id', $market->channel_id);
        } elseif ($kind === 'orders') {
            $q->where('is_guest', 0);
        }
        if ($market->runtime_region !== 'CN') {
            $q->whereIn('id', DB::table('pc_asset_scopes')->where(['market_id' => $market->id,
                'customer_id' => $customer, 'kind' => $kind])->select('record_id'));
        }

        return $q;
    }

    public static function page(Request $request, Builder $q, string $scope, array $input, callable $map, ?string $region = null): array
    {
        $limit = filter_var($input['limit'] ?? 24, FILTER_VALIDATE_INT);
        Shape::valid($limit && $limit > 0 && $limit <= 48 && is_string($input['cursor'] ?? ''));
        $cursor = new PcCursor($request, $scope, 'v1', $region);
        $after = $cursor->read($input['cursor'] ?? null);
        Guard::check($after !== null, 409, 'CURSOR_STALE');
        $rows = $q->when($after, fn ($query) => $query->where('id', '<', $after))->orderByDesc('id')->limit($limit + 1)->get();
        $shown = $rows->take($limit);

        return ['items' => $shown->map($map)->values()->all(),
            'next_cursor' => $rows->count() > $limit ? $cursor->issue($shown->last()->id) : null];
    }

    public static function masked(object $customer): array
    {
        $email = (string) $customer->email;
        $parts = explode('@', $email);
        $mobile = preg_replace('/\D/', '', (string) $customer->phone);

        return ['email' => count($parts) === 2 && ! str_ends_with($email, '.local') ? mb_substr($parts[0], 0, 1).'***@'.$parts[1] : null,
            'phone' => strlen($mobile) >= 6 ? '***'.substr($mobile, -4) : null];
    }
}
