<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Market;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 只判定本地伙伴及其覆盖依据。审批上限不能作为库存、排班、许可或最终交易授权。 */
final class PartnerCoverage
{
    public static function key(object $market, object $row): array
    {
        return ['market_id' => $market->id, 'partner_kind' => $market->runtime_region === 'CN' ? 'merchant_shop' : 'regional',
            'partner_id' => $market->runtime_region === 'CN' ? $row->merchant_shop_id : $row->id];
    }

    public static function application(object $market, object $row, ?string $flow = null): array
    {
        $record = PartnerEvidence::proof($market, $row->legal_ref, 'application', $row->application_ref);
        $app = $record['claims'];
        $profile = json_decode(Crypt::decryptString($row->profile), true, 5, JSON_THROW_ON_ERROR);
        Guard::check($app['display_name'] === $row->display_name && $app['contact_ref'] === $profile['contact_ref']
            && $app['type'] === $profile['type'], 409, 'EVIDENCE_INACTIVE');
        if ($market->runtime_region === 'CN') {
            $shop = PartnerRules::shop($app['shop_code'], $row->merchant_shop_id, $flow);
            Guard::check($shop->seller_id === $profile['seller_id'] && $shop->merchant_profile_id === $profile['merchant_profile_id'],
                409, 'SHOP_INELIGIBLE');
        } else {
            Guard::check($row->merchant_shop_id === null, 409, 'SHOP_INELIGIBLE');
        }

        return $record;
    }

    public static function approved(object $market, object $row, string $flow): void
    {
        Guard::check($market->status === 'published' && $row->market_id === $market->id
            && $row->status === 'approved' && $row->agreement_ref && $row->approved_at
            && $row->approved_at <= PartnerRules::now() && $row->expires_at > PartnerRules::now(), 409, 'PARTNER_INACTIVE');
        self::application($market, $row, $flow);
        $proof = PartnerEvidence::proof($market, $row->legal_ref, 'agreement', $row->agreement_ref);
        Guard::check($proof['claims']['application_ref'] === $row->application_ref, 409, 'EVIDENCE_INACTIVE');
    }

    public static function facts(object $cap, object $area): array
    {
        return ['area_ref' => $area->ref, 'mode' => $cap->mode, 'flow' => $cap->flow, 'scope_key' => $cap->scope_key,
            'limits' => json_decode($cap->limits, true, 5, JSON_THROW_ON_ERROR),
            'valid_from' => PartnerRules::iso($cap->valid_from), 'valid_to' => PartnerRules::iso($cap->valid_to)];
    }

    public static function confirm(object $market, object $row, object $cap, array $plan): array
    {
        self::approved($market, $row, $plan['flow']);
        $area = PartnerRules::area($market->id, $plan['area_ref'], $plan['mode']);
        $key = self::key($market, $row);
        $now = PartnerRules::now();
        Guard::check($cap->market_id === $key['market_id'] && $cap->partner_kind === $key['partner_kind']
            && $cap->partner_id === $key['partner_id'] && $cap->area_id === $area->id && $cap->flow === $plan['flow']
            && $cap->mode === $plan['mode'] && $cap->scope_key === $plan['scope_key'] && $cap->status === 'approved'
            && $cap->agreement_ref === $row->agreement_ref && $cap->valid_from <= $now && $cap->valid_to > $now,
            409, 'CAPABILITY_INACTIVE');
        $proof = PartnerEvidence::proof($market, $row->legal_ref, 'capacity', $cap->evidence_ref);
        $facts = self::facts($cap, $area);
        Guard::check(Shape::digest($proof['claims']) === Shape::digest(['agreement_ref' => $row->agreement_ref] + $facts),
            409, 'EVIDENCE_INACTIVE');
        Guard::check(is_int($plan['units']) && $plan['units'] > 0 && $plan['units'] <= $facts['limits']['max_units'],
            409, 'CAPACITY_EXCEEDED');
        $deadline = min($cap->valid_to, $row->expires_at, $area->valid_to ?: $cap->valid_to);

        return ['partner_ref' => $row->ref, 'capability_ref' => $cap->ref, 'version' => $row->row_version,
            'valid_to' => PartnerRules::iso($deadline), 'max_units' => $facts['limits']['max_units']];
    }

    /** 调用方在同一事务内作最终判定并写入，直至提交前都持有伙伴和资质共享锁。 */
    public static function requireFor(string $marketCode, string $partnerRef, string $capabilityRef, array $plan): array
    {
        Guard::check(DB::transactionLevel() > 0 && app()->bound(RegionRuntime::class), 503, 'REGION_UNAVAILABLE');
        $runtime = app(RegionRuntime::class);
        $enabled = explode(',', (string) getenv('PC_PARTNER_MARKETS', true));
        Guard::check(in_array($marketCode, $enabled, true) && $marketCode !== ''
            && RegionalModules::installed('market.partners.'.strtolower($runtime->region))
            && RegionalModules::installed('market.coverage'), 503, 'FEATURE_DISABLED');
        Shape::fields($plan, ['area_ref', 'flow', 'mode', 'scope_key', 'units']);
        Shape::valid(Shape::uuid($partnerRef) && Shape::uuid($capabilityRef) && Shape::uuid($plan['scope_key'])
            && is_string($plan['area_ref']) && is_string($plan['flow']) && is_string($plan['mode']));
        $market = PartnerRules::market($runtime, $marketCode);
        $row = DB::table(PartnerRules::table($runtime))->where(['market_id' => $market->id, 'ref' => $partnerRef])
            ->sharedLock()->first();
        Guard::check($row !== null, 404, 'NOT_FOUND');
        $cap = DB::table('partner_capabilities')->where(self::key($market, $row))->where('ref', $capabilityRef)
            ->sharedLock()->first();
        Guard::check($cap !== null, 404, 'NOT_FOUND');

        return self::confirm($market, $row, $cap, $plan);
    }
}
