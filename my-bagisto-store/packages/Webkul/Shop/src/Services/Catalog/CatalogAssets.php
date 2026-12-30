<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Admin\Services\Regional\AdminAudit;
use Webkul\Admin\Services\Regional\AdminInstallation;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Models\SkillVersion;
use Webkul\Shop\Services\Deploy\KillSwitchService;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\SkillDelivery\SkillDeliveryAssetResolver;
use Webkul\User\Models\Admin;

/** 受控技术资料的本区接收凭据，不是客户权益，不产生可访问文件的 URL。 */
final class CatalogAssets
{
    public static function apply(Deployment $pin, string $json): array
    {
        Guard::check(strlen($json) <= 16384
            && hash_equals((string) getenv('PC_CATALOG_INPUT_SHA256', true), hash('sha256', $json)));
        $desk = AdminInstallation::forIntake($pin, true);
        $market = $desk->markets[$desk->region][0];
        $input = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        $mode = $input['mode'] ?? null;
        Guard::check(RegionalModules::installed('catalog.assets') && in_array($mode, ['accept', 'verify', 'freeze'], true)
            && getenv('PC_CATALOG_ASSET_'.strtoupper($mode), true) === 'true'
            && ($input['market'] ?? null) === $market && ($input['region'] ?? null) === $desk->region
            && MasterPayload::uuid($input['subject'] ?? null) && MasterPayload::uuid($input['master_uuid'] ?? null)
            && is_int($input['version'] ?? null) && $input['version'] > 0);
        $base = ['mode', 'market', 'region', 'subject', 'master_uuid', 'version'];
        MasterPayload::fields($input, $mode === 'freeze' ? [...$base, 'ref'] : [...$base, 'digest', 'asset_ref',
            'license_ref', 'purpose', 'skill_asset_id']);

        return DB::transaction(static function () use ($desk, $input, $market, $mode) {
            $link = DB::table('admin_identity_links')->where('subject', $input['subject'])->lockForUpdate()->first();
            $user = $link ? Admin::query()->whereKey($link->admin_id)->lockForUpdate()->first() : null;
            if ($user) {
                $user->setRelation('role', $user->role()->lockForUpdate()->first());
            }
            $actor = $user ? AdminAccess::resolve($desk, $user) : null;
            $action = 'catalog.asset.'.$mode;
            Guard::check($actor && $actor->subject === $input['subject'] && $actor->allows($desk->region, $market, $action));
            $key = ['master_uuid' => $input['master_uuid'], 'version' => $input['version'], 'market_key' => $market];
            $receipts = DB::table('catalog_asset_receipts')->where($key);
            $row = (clone $receipts)->lockForUpdate()->first();
            if ($mode === 'freeze') {
                Guard::check($row && $row->ref === $input['ref'], 404, 'NOT_FOUND');
                if ($row->state !== 'frozen') {
                    $receipts->update(['state' => 'frozen', 'frozen_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                    AdminAudit::append($actor->subject, $market, $action, 'asset', $row->ref, 'frozen', null, (string) Str::uuid());
                }

                return ['ref' => $row->ref, 'status' => 'frozen', 'replayed' => $row->state === 'frozen'];
            }
            Guard::check($row || $mode === 'accept', 404, 'NOT_FOUND');
            Guard::check(! $row || $row->state === 'accepted', 409, 'ASSET_FROZEN');
            $body = self::release($input['master_uuid'], $desk->region, $input['purpose']);
            Guard::check(in_array($body['kind'], ['skill', 'media'], true));
            $tech = $body['technical'];
            Guard::check($input['version'] === $body['version'] && $input['digest'] === MasterPayload::digest($body)
                && ($tech['asset_ref'] ?? null) === $input['asset_ref'] && ($tech['license_ref'] ?? null) === $input['license_ref'],
                409, 'VERSION_CONFLICT');
            Guard::check(! DB::table('skill_assets')->where('file_hash', $tech['content_sha256'])
                ->where('asset_role', SkillAsset::ROLE_SOURCE)->exists(), 403, 'SOURCE_DENIED');
            if ($body['kind'] === 'skill') {
                Guard::check($input['purpose'] === 'delivery' && is_int($input['skill_asset_id']) && $input['skill_asset_id'] > 0);
                self::skill($tech, $input['skill_asset_id'], $desk->region);
            } else {
                Guard::check($body['kind'] === 'media' && $input['purpose'] === 'display' && $input['skill_asset_id'] === null);
            }
            $claims = ['release_digest' => $input['digest'], 'purpose' => $input['purpose'],
                'asset_ref' => $tech['asset_ref'], 'content_sha256' => $tech['content_sha256'],
                'license_ref' => $tech['license_ref'], 'skill_asset_id' => $input['skill_asset_id']];
            if ($row) {
                foreach ($claims as $field => $value) {
                    Guard::check($row->$field === $value, 409, 'VERSION_CONFLICT');
                }
            }
            $size = CatalogAssetFiles::inspect($body, $market, ! $row);
            Guard::check(MasterPayload::permits($body, $desk->region, $input['purpose'], gmdate('Y-m-d\TH:i:s\Z')));
            $ref = $row?->ref ?? (string) Str::uuid();
            if (! $row) {
                $receipts->insert($key + $claims + ['ref' => $ref, 'bytes' => $size, 'state' => 'accepted',
                    'received_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
            } else {
                Guard::check($size === $row->bytes, 409, 'ASSET_DIGEST');
            }
            $status = $mode === 'verify' ? 'verified' : 'accepted';
            if (! $row || $mode === 'verify') {
                AdminAudit::append($actor->subject, $market, $action, 'asset', $ref, $status, null, (string) Str::uuid());
            }

            return ['ref' => $ref, 'status' => $status, 'bytes' => $size, 'replayed' => $mode === 'accept' && $row !== null];
        }, 3);
    }

    public static function publicRelease(string $uuid, string $region, string $expires): array
    {
        $body = self::release($uuid, $region, 'display');
        Guard::check(MasterPayload::permits($body, 'CN', 'display', $expires)
            && MasterPayload::permits($body, 'INTL', 'display', $expires), 403, 'LICENSE_DENIED');

        return $body;
    }

    private static function release(string $uuid, string $region, mixed $purpose): array
    {
        Guard::check(in_array($purpose, ['display', 'delivery'], true));
        $current = DB::table('master_releases')->where('master_uuid', $uuid)
            ->orderByDesc('version')->sharedLock()->first();
        Guard::check($current && $current->action === 'publish' && $current->schema_version === 1, 409, 'RELEASE_INACTIVE');
        $body = MasterPayload::normalize(json_decode($current->payload, true, 12, JSON_THROW_ON_ERROR));
        Guard::check($body['master_uuid'] === $uuid && $body['version'] === $current->version
            && substr((string) $current->valid_until, 0, 19) === str_replace('T', ' ', substr($body['valid_until'], 0, -1))
            && hash_equals($current->digest, MasterPayload::digest($body)), 409, 'VERSION_CONFLICT');
        Guard::check(! MasterPayload::missing($body)
            && MasterPayload::permits($body, $region, $purpose, gmdate('Y-m-d\TH:i:s\Z')));

        if (RegionalModules::installed('catalog.consumer')) {
            CatalogAuthority::authorize($uuid, $current->version, $current->digest, $purpose);
        }

        return $body;
    }

    public static function package(object $market, string $ref, bool $validateFile = false): array
    {
        $receipt = DB::table('catalog_asset_receipts')->where(['ref' => $ref, 'market_key' => $market->code,
            'state' => 'accepted', 'purpose' => 'delivery'])->sharedLock()->first();
        Guard::check($receipt && $receipt->skill_asset_id && ! $receipt->frozen_at, 409, 'ASSET_FROZEN');
        $body = self::release($receipt->master_uuid, $market->runtime_region, 'delivery');
        $tech = $body['technical'];
        Guard::check($body['kind'] === 'skill' && $body['version'] === $receipt->version
            && MasterPayload::digest($body) === $receipt->release_digest && $tech['asset_ref'] === $receipt->asset_ref
            && $tech['content_sha256'] === $receipt->content_sha256 && $tech['license_ref'] === $receipt->license_ref,
            409, 'ASSET_DIGEST');
        self::skill($tech, $receipt->skill_asset_id, $market->runtime_region);
        if ($validateFile) {
            Guard::check(CatalogAssetFiles::inspect($body, $market->code, false) === $receipt->bytes, 409, 'ASSET_DIGEST');
        }
        $model = self::release($tech['model_ref'], $market->runtime_region, 'delivery');
        $version = SkillAsset::query()->whereKey($receipt->skill_asset_id)->sharedLock()->value('skill_version_id');

        return [$body, $receipt, SkillVersion::query()->whereKey($version)->sharedLock()->sole(), $model['technical']['model_code']];
    }

    private static function skill(array $tech, int $assetId, string $region): void
    {
        $model = self::release($tech['model_ref'], $region, 'delivery');
        Guard::check($model['kind'] === 'model' && $tech['role'] === 'finished_package');
        $code = $model['technical']['model_code'];
        $asset = SkillAsset::query()->whereKey($assetId)->sharedLock()->first();
        Guard::check($asset && $asset->isFile() && ! $asset->isSource()
            && ($asset->isLegacy() || $asset->isArtifact()) && $asset->review_status === SkillAsset::REVIEW_APPROVED
            && $asset->file_hash === $tech['content_sha256']);
        $version = SkillVersion::query()->whereKey($asset->skill_version_id)->sharedLock()->first();
        Guard::check($version && $version->isPublished() && $version->version === $tech['skill_version']
            && $version->channel === $tech['channel'] && $version->license_mode === $tech['license_mode']
            && is_array($version->delivery_channels) && in_array(SkillAsset::DELIVERY_MANUAL, $version->delivery_channels, true));
        $product = DB::table('products')->where('id', $version->product_id)->sharedLock()->first(['id']);
        Guard::check($product && ! app(KillSwitchService::class)->isBlockedFor($product->id, 'new', true)
            && app(SkillDeliveryAssetResolver::class)->resolveForVersion(
                $version->id, $code, $assetId, declaredSha256: $tech['content_sha256']
            ) !== null);
    }
}
