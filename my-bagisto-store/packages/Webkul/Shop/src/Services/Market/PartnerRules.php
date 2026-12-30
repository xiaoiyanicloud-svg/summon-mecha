<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class PartnerRules
{
    public const COVERAGE = ['area_ref', 'flow', 'mode', 'scope_key', 'limits', 'valid_from', 'valid_to'];

    public static function table(AdminInstallation|RegionRuntime $local): string
    {
        return match ($local->region) {
            'CN' => 'merchant_partner_links',
            'INTL' => 'regional_partners',
        };
    }

    public static function market(AdminInstallation|RegionRuntime $local, string $market): object
    {
        $row = DB::table('business_markets')->where('code', $market)->sharedLock()->first();
        Guard::check($row && $row->code === $market, 404, 'NOT_FOUND');
        $row->runtime_region = $local->region;

        return $row;
    }

    public static function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }

    public static function date(mixed $iso): string
    {
        $date = is_string($iso) && strlen($iso) === 20
            ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $iso, new \DateTimeZone('UTC')) : false;
        Shape::valid($date && $date->format('Y-m-d\TH:i:s\Z') === $iso && $date->format('Y') >= '1000');

        return $date->format('Y-m-d H:i:s');
    }

    public static function iso(?string $date): ?string
    {
        return $date ? str_replace(' ', 'T', substr($date, 0, 19)).'Z' : null;
    }

    public static function label(mixed $value): void
    {
        Shape::valid(is_string($value) && $value !== '' && trim($value) === $value
            && mb_strlen($value) <= 200 && ! preg_match('/[\p{C}<>]/u', $value));
    }

    public static function coverage(array $input): void
    {
        Shape::fields($input, self::COVERAGE);
        Shape::valid(is_string($input['area_ref']) && Str::isUuid($input['area_ref'])
            && Shape::uuid($input['scope_key']) && in_array($input['flow'], MarketDirectory::FLOWS, true)
            && in_array($input['mode'], ['onsite', 'shipping', 'remote'], true)
            && self::date($input['valid_from']) < self::date($input['valid_to']));
        $limits = $input['limits'];
        Shape::fields($limits, ['max_units', 'staff_refs', 'parts_refs']);
        Shape::valid(is_int($limits['max_units']) && $limits['max_units'] > 0 && $limits['max_units'] <= 100000);
        foreach (['staff_refs', 'parts_refs'] as $key) {
            $refs = $limits[$key];
            Shape::valid(is_array($refs) && array_is_list($refs) && count($refs) <= 64
                && ($key !== 'staff_refs' || $refs !== []));
            foreach ($refs as $ref) {
                Shape::valid(Shape::uuid($ref));
            }
            Shape::valid(count($refs) === count(array_unique($refs)));
        }
    }

    public static function area(int $marketId, string $ref, string $mode): object
    {
        $row = DB::table('service_areas')->where(['market_id' => $marketId, 'ref' => $ref])->sharedLock()->first();
        $time = self::now();
        Guard::check($row && $row->ref === $ref && $row->mode === $mode && trim((string) $row->city_code) !== ''
            && $row->status === 'published' && $row->valid_from <= $time && (! $row->valid_to || $time < $row->valid_to),
            409, 'AREA_INACTIVE');

        return $row;
    }

    /** 只认明确的商家租户与已通过实名的本地签约主体。合作线索及邀请码均不授予供给资格。 */
    public static function shop(string $code, ?int $id = null, ?string $flow = null): object
    {
        $shop = DB::table('merchant_shops as s')->join('merchant_profiles as p', 'p.id', '=', 's.merchant_profile_id')
            ->join('sellers as v', 'v.id', '=', 's.seller_id')->where('v.status', 'active')
            ->where(['s.code' => $code, 's.status' => 'active', 'p.status' => 'active', 'p.realname_status' => 'approved'])
            ->whereNotNull('p.agreement_signed_at')->where('p.agreement_signed_at', '<=', now())
            ->sharedLock()->first(['s.id', 's.code', 's.business_scopes', 's.seller_id', 's.merchant_profile_id']);
        Guard::check($shop && $shop->code === $code && ($id === null || $shop->id === $id), 409, 'SHOP_INELIGIBLE');
        if ($flow !== null) {
            $scope = ['buy' => 'sale_robot', 'rent' => 'rental_robot', 'parts' => 'accessory'][$flow] ?? null;
            $allowed = json_decode((string) $shop->business_scopes, true, 4);
            Guard::check($scope !== null && is_array($allowed) && in_array($scope, $allowed, true), 409, 'SHOP_INELIGIBLE');
        }

        return $shop;
    }
}
