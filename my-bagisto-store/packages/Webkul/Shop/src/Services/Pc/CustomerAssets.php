<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PublicSupply;
use Webkul\Shop\Services\Pc\Skills\SkillAccess;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class CustomerAssets
{
    private const TYPES = ['favorites', 'devices', 'entitlements', 'after_sales'];

    public static function read(Request $request, object $market, object $customer, string $action, array $values): array
    {
        $owner = $customer->id;
        if ($action === 'me') {
            Shape::valid(! $values);
            $counts = [];
            foreach ([...self::TYPES, 'addresses', 'orders'] as $kind) {
                $counts[$kind] = CustomerRecords::owned($market, $owner, $kind)->count();
            }

            return ['ref' => $customer->pc_ref, 'display_name' => trim($customer->first_name.' '.$customer->last_name),
                'masked_contacts' => CustomerRecords::masked($customer), 'asset_counts' => $counts,
                'version' => CustomerRecords::version($customer), 'actions' => self::writes($market) ? ['address', 'favorite'] : []];
        }
        $kind = $action === 'addresses' ? 'addresses' : ($values['kind'] ?? null);
        Shape::valid(! array_diff(array_keys($values), $action === 'addresses' ? ['limit', 'cursor'] : ['limit', 'cursor', 'kind'])
            && ($action === 'addresses' || in_array($kind, self::TYPES, true)));
        $query = CustomerRecords::owned($market, $owner, $kind);

        return CustomerRecords::page($request, $query, 'asset.'.$customer->pc_ref.'.'.$kind, $values,
            static function ($row) use ($market, $kind, $owner, $request) {
                $result = ['ref' => CustomerRecords::ref($market, $kind, $row->id), 'version' => CustomerRecords::version($row)];
                if ($kind === 'addresses') {
                    $scope = DB::table('pc_asset_scopes')->where(['market_id' => $market->id, 'customer_id' => $owner,
                        'kind' => $kind, 'record_id' => $row->id])->value('area_id');

                    return $result + ['recipient' => trim($row->first_name.' '.$row->last_name), 'country' => $row->country,
                        'subdivision' => $row->state, 'city' => $row->city, 'line' => $row->address,
                        'postcode' => $row->postcode, 'phone' => $row->phone, 'default' => (bool) $row->default_address,
                        'area_ref' => $scope ? DB::table('service_areas')->where(['market_id' => $market->id, 'id' => $scope])->value('ref') : null];
                }
                $title = $row->display_name ?? $row->type ?? null;
                if ($kind === 'favorites' || $kind === 'entitlements') {
                    $lang = $request->attributes->get('pc.locale');
                    $title = DB::table('product_flat')->where('product_id', $row->product_id)
                        ->where('channel', DB::table('channels')->where('id', $market->channel_id)->value('code'))
                        ->whereIn('locale', $lang === 'zh' ? ['zh', 'zh_CN'] : [$lang])->where('status', 1)->value('name');
                }

                if ($kind === 'devices') {
                    $result += SkillAccess::deviceView($market, $owner, $result['ref']);
                }

                return $result + ['title' => $title, 'scope' => $market->code, 'kind' => $kind,
                    'status' => $kind === 'favorites' ? 'saved' : ($row->bind_status ?? $row->status ?? 'unknown'),
                    'actions' => $kind === 'favorites' && self::writes($market) ? ['remove'] : []];
            });
    }

    private static function writes(object $market): bool
    {
        return in_array($market->code, explode(',', (string) getenv('PC_ASSET_WRITE_MARKETS', true)), true);
    }

    public static function write(Request $request, object $market, object $customer, string $action, array $data, ?string $ref): array
    {
        Guard::check(self::writes($market), 403, 'FEATURE_DISABLED');

        return PcIdentity::once($request, $customer, 'asset.'.$action, [$ref, $data],
            static function () use ($market, $customer, $action, $data, $ref) {
                if (str_starts_with($action, 'address.')) {
                    return self::address($market, $customer, $data, $ref);
                }
                if ($action === 'favorite.remove') {
                    Shape::valid(! $data);
                    $query = CustomerRecords::owned($market, $customer->id, 'favorites');
                    $item = CustomerRecords::locate(clone $query, $market, 'favorites', $ref, true);
                    $query->where('id', $item->id)->delete();
                    DB::table('pc_asset_scopes')->where(['customer_id' => $customer->id, 'kind' => 'favorites',
                        'record_id' => $item->id, 'market_id' => $market->id])->delete();

                    return ['ref' => $ref, 'status' => 'removed', 'version' => CustomerRecords::version($item)];
                }
                Shape::fields($data, ['public_id']);
                Shape::valid(Shape::uuid($data['public_id']));
                $id = DB::table('local_catalog_links')->where(['public_ref' => $data['public_id'], 'local_kind' => 'product'])->value('id');
                $supply = app(PublicSupply::class);
                $current = $supply->market($market->code, 'PC_CATALOG_MARKETS');
                $list = $supply->active($current)->where('link_id', $id)->orderBy('id')->sharedLock()->get();
                $found = null;
                foreach ($list as $listing) {
                    try {
                        $found = $supply->visible($current, $listing);
                        break;
                    } catch (Guard $e) {
                        if ($e->status >= 500) {
                            throw $e;
                        }
                    }
                }
                Guard::check($found && $found['link']->public_ref === $data['public_id'], 404, 'NOT_FOUND');
                $key = ['customer_id' => $customer->id, 'product_id' => $found['link']->local_id, 'channel_id' => $market->channel_id];
                $q = DB::table('wishlist_items')->where($key);
                $item = (clone $q)->lockForUpdate()->first();
                if (! $item) {
                    $id = DB::table('wishlist_items')->insertGetId($key + ['created_at' => now(), 'updated_at' => now()]);
                    $item = $q->where('id', $id)->first();
                }
                CustomerRecords::attach($market, $customer->id, 'favorites', $item->id);

                return ['ref' => CustomerRecords::ref($market, 'favorites', $item->id),
                    'status' => 'saved', 'version' => CustomerRecords::version($item)];
            });
    }

    private static function address(object $market, object $customer, array $data, ?string $ref): array
    {
        Shape::valid(! array_key_exists('default', $data) || is_bool($data['default']));
        $makeDefault = $data['default'] ?? false;
        unset($data['default']);
        Shape::fields($data, array_merge(['country', 'subdivision', 'city', 'area_ref', 'line', 'postcode', 'recipient', 'phone'],
            $ref ? ['version'] : []));
        foreach ($data as $key => $value) {
            Shape::valid(is_string($value) && mb_strlen($value) <= ($key === 'line' ? 250 : 100)
                && trim($value) === $value && ! preg_match('/[<>\p{C}]/u', $value));
        }
        // 服务地目录包含数据库签发的 v1 及应用签发的 v4，两者都必须精确匹配本市场的公开配送地。
        $areaRef = $data['area_ref'];
        Shape::valid((Shape::uuid($areaRef) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-1[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $areaRef))
            && $data['line'] !== '' && $data['recipient'] !== ''
            && preg_match('/^\+?[0-9 ()-]{6,30}$/D', $data['phone']) && strlen(preg_replace('/\D/', '', $data['phone'])) >= 6);
        $directory = app(MarketDirectory::class);
        $area = $directory->areas($market)->where('ref', $areaRef)->sharedLock()->first();
        Guard::check($area && $area->ref === $areaRef && $directory->validArea($market, $area) && $area->mode === 'shipping'
            && $data['country'] === $market->country && $data['subdivision'] === (string) $area->subdivision
            && $area->city_code === $data['city'], 422, 'AREA_MISMATCH');
        $valid = match (PcIdentity::policy($market)['postcode'] ?? null) {
            'six_digits' => preg_match('/^\d{6}$/D', $data['postcode']),
            'alphanumeric' => preg_match('/^[0-9A-Za-z][0-9A-Za-z -]{1,15}$/D', $data['postcode']),
            'optional' => preg_match('/^[0-9A-Za-z -]{0,16}$/D', $data['postcode']),
            default => false,
        };
        Shape::valid((bool) $valid);
        $values = ['first_name' => $data['recipient'], 'last_name' => '', 'state' => $area->subdivision,
            'city' => $data['city'], 'country' => $market->country, 'address' => $data['line'],
            'postcode' => $data['postcode'], 'phone' => $data['phone'], 'updated_at' => now()];
        if ($makeDefault) {
            $values['default_address'] = true;
        }
        $query = CustomerRecords::owned($market, $customer->id, 'addresses');
        if ($ref) {
            $row = CustomerRecords::locate(clone $query, $market, 'addresses', $ref, true);
            Guard::check(hash_equals(CustomerRecords::version($row), $data['version']), 409, 'STATE_CONFLICT');
            $id = $row->id;
            (clone $query)->where('id', $id)->update($values);
        } else {
            $id = DB::table('addresses')->insertGetId($values + ['customer_id' => $customer->id, 'address_type' => 'customer',
                'default_address' => false, 'created_at' => now()]);
        }
        // 与当前客户行锁及地址保存处于同一事务，仅替换本市场地址簿的旧默认项。
        if ($makeDefault) {
            (clone $query)->where('id', '<>', $id)->where('default_address', true)
                ->update(['default_address' => false, 'updated_at' => now()]);
        }
        CustomerRecords::attach($market, $customer->id, 'addresses', $id, $area->id);
        $address = $query->where('id', $id)->first();

        return ['ref' => CustomerRecords::ref($market, 'addresses', $id), 'status' => 'saved',
            'version' => CustomerRecords::version($address)];
    }
}
