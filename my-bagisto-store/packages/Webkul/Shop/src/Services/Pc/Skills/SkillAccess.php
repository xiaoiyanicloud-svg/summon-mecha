<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Skills;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Models\SkillVersion;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\Availability;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Market\PublicSupply;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\SkillDelivery\CompatibilityService;
use Webkul\Shop\Services\SkillDelivery\SkillEligibility;
use Webkul\Shop\Services\SkillDelivery\SkillMarketService;

final class SkillAccess
{
    public static function enabled(object $market, string $switch = 'PC_SKILL_MARKETS'): bool
    {
        return in_array($market->code, explode(',', (string) getenv($switch, true)), true)
            && RegionalModules::installed('pc.skills');
    }

    public static function current(object $market, int $productId): SkillVersion
    {
        $channel = DB::table('channels')->where('id', $market->channel_id)->value('code');
        Guard::check($channel && app(SkillMarketService::class)->visibleRows($channel)
            ->where('product_id', $productId)->sharedLock()->first(), 404, 'NOT_FOUND');
        $version = SkillVersion::query()->where('product_id', $productId)->where('status', SkillVersion::STATUS_PUBLISHED)
            ->orderByDesc('released_at')->orderByDesc('id')->sharedLock()->first();
        Guard::check($version !== null, 404, 'NOT_FOUND');

        return $version;
    }

    public static function match(object $market, int $owner, int $product, string $deviceRef, int $versionId, bool $file = false): array
    {
        Guard::check(self::enabled($market), 403, 'FEATURE_DISABLED');
        [$device, $claim, $binding] = DeviceRights::requireDevice($market, $owner, $deviceRef);
        $license = SkillLicenses::resolve($market, $versionId, $claim->model_key, $file);
        $p = $license['p'];
        Guard::check($license['version']->product_id === $product && $p['model_ref'] === $claim->model_ref
            && in_array($claim->firmware, $p['firmware'], true) && $p['level'] === 'L1', 409, 'ADAPTATION_REQUIRED');
        // 原兼容服务只认最近一次发布。不能把最新版本的复核结果套用在另一版文件上。
        $latest = SkillVersion::query()->where('product_id', $product)->where('status', SkillVersion::STATUS_PUBLISHED)
            ->orderByDesc('released_at')->orderByDesc('id')->sharedLock()->value('id');
        Guard::check($latest === $versionId, 409, 'VERSION_REVIEW');
        $adaptation = app(CompatibilityService::class)->check($owner, $product, $device->id);
        Guard::check($adaptation['compatible'] && $adaptation['model'] === $claim->model_key
            && in_array(SkillAsset::DELIVERY_MANUAL, $adaptation['channels'], true)
            && $adaptation['adaptation_status'] === CompatibilityService::STATUS_VERIFIED, 409, 'ADAPTATION_REQUIRED');

        return $license + compact('device', 'claim', 'binding');
    }

    public static function check(Request $request, string $public, array $input): array
    {
        Shape::valid(! array_diff(array_keys($input), ['device_ref', 'model_ref', 'firmware', 'area_ref', 'offer_ref']));
        foreach (['device_ref', 'model_ref', 'area_ref', 'offer_ref'] as $key) {
            Shape::valid(! isset($input[$key]) || Shape::uuid($input[$key]));
        }
        Shape::valid(! isset($input['firmware']) || (is_string($input['firmware']) && mb_strlen($input['firmware']) <= 96));
        $market = app(PublicSupply::class)->market($request->attributes->get('pc.market')->code);
        Guard::check(self::enabled($market), 404, 'NOT_FOUND');
        $owner = PcIdentity::current($request, isset($input['device_ref']));
        [$listing] = app(PublicSupply::class)->listing($market, $public, 'skills');
        $version = self::current($market, $listing->product_id);
        $result = ['display' => true, 'purchasable' => false, 'deliverable' => false, 'allowed_channels' => [],
            'version' => $version->version, 'level' => 'L3', 'reasons' => ['DEVICE_REQUIRED'], 'models' => []];
        $entries = DB::table('skill_market_grants')->where(['market_id' => $market->id, 'skill_version_id' => $version->id,
            'delivery_channel' => 'app', 'state' => 'approved'])->where('valid_from', '<=', PartnerRules::now())
            ->where('valid_to', '>', PartnerRules::now())->limit(100)->get();
        foreach ($entries as $entry) {
            try {
                $license = SkillLicenses::resolve($market, $version->id, $entry->model_key);
                $p = $license['p'];
                if ($p['public_id'] !== $public || ($input['model_ref'] ?? $p['model_ref']) !== $p['model_ref']) {
                    continue;
                }
                $result['models'][] = ['model_ref' => $p['model_ref'], 'model' => $entry->model_key, 'level' => $p['level'],
                    'firmware' => $p['firmware'], 'license' => 'per_device', 'expires_at' => $p['valid_to']];
            } catch (Guard) {
                continue;
            }
        }
        if (! isset($input['device_ref'])) {
            return $result;
        }
        try {
            $match = self::match($market, $owner->id, $listing->product_id, $input['device_ref'], $version->id);
            $p = $match['p'];
            Guard::check($p['public_id'] === $public && ($input['model_ref'] ?? $p['model_ref']) === $p['model_ref']
                && ($input['firmware'] ?? $match['claim']->firmware) === $match['claim']->firmware, 409, 'ADAPTATION_REQUIRED');
            $result['level'] = $p['level'];
            Guard::check(($input['area_ref'] ?? '') === $p['area_ref'], 409, 'SERVICE_AREA_REQUIRED');
            $selection = ['public_id' => $public, 'plan' => ['flow' => 'skills', 'area_ref' => $p['area_ref'],
                'mode' => $p['mode'], 'quantity' => 1, 'device_ref' => $input['device_ref']]];
            if (isset($input['offer_ref'])) {
                $selection['offer_ref'] = $input['offer_ref'];
            }
            $supply = app(Availability::class)->assess($market->code, $selection);
            $result['purchasable'] = $p['purchase'] && $supply['decision']['decision'] === 'CHECKOUT';
            $result['reasons'] = $result['purchasable'] ? [] : $supply['decision']['reason_codes'];
            $result['allowed_channels'] = $p['download'] ? ['app'] : [];
            $query = CustomerRecords::owned($market, $owner->id, 'entitlements')->where('skill_version_id', $version->id)
                ->where('product_id', $listing->product_id)->where('device_id', $match['device']->id);
            foreach ($query->get() as $record) {
                $entitlement = SkillEntitlement::query()->find($record->id);
                if ($entitlement && $entitlement->isUsable() && ! $entitlement->isTrial()
                    && $entitlement->delivery_channel === 'app' && app(SkillEligibility::class)->funded($entitlement)
                    && app(SkillEligibility::class)->device($entitlement, $match['binding']->did, true)) {
                    $result['purchasable'] = false;
                    $result['reasons'] = ['ALREADY_OWNED'];
                    $result['entitlement_ref'] = CustomerRecords::ref($market, 'entitlements', $record->id);
                    $result['deliverable'] = $p['download'] && self::enabled($market, 'PC_SKILL_DELIVERY_MARKETS');
                    break;
                }
            }
        } catch (Guard $e) {
            $result['reasons'] = [$e->status === 404 ? 'DEVICE_UNAVAILABLE' : $e->reason];
        }

        return $result;
    }

    public static function deviceView(object $market, int $owner, string $ref): array
    {
        if (! self::enabled($market)) {
            return [];
        }
        try {
            [, $claim] = DeviceRights::requireDevice($market, $owner, $ref);

            return ['ownership' => 'confirmed', 'model' => $claim->model_key, 'model_ref' => $claim->model_ref,
                'firmware' => $claim->firmware, 'region' => $market->runtime_region, 'valid_to' => PartnerRules::iso($claim->valid_to)];
        } catch (Guard $e) {
            return ['ownership' => $e->reason === 'REGISTRATION_ONLY' ? 'registered' : 'review_required'];
        }
    }
}
