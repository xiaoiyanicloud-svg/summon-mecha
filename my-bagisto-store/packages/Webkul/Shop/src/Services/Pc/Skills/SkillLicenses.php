<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Skills;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Services\Catalog\CatalogAssets;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

final class SkillLicenses
{
    public static function read(Request $request, AdminAccess $actor, object $market, array $input): array
    {
        Shape::valid(! array_diff(array_keys($input), ['cursor', 'limit']));
        $query = DB::table('pc_skill_decisions')->where('market_id', $market->id);

        return CustomerRecords::page($request, $query, 'skill.decisions.'.$actor->fingerprint(), $input,
            static function ($entry) use ($market) {
                $device = $entry->kind === 'device';
                $current = DB::table($device ? 'pc_device_claims' : 'skill_market_grants')
                    ->where(['market_id' => $market->id, 'ref' => $entry->target_ref])->first();

                return ['ref' => $entry->target_ref, 'kind' => $entry->kind, 'evidence_ref' => $entry->evidence_ref,
                    'version' => $current?->version, 'status' => $current?->status ?? $current?->state ?? $entry->status,
                    'event' => $entry->action, 'event_ref' => $entry->ref, 'created_at' => PartnerRules::iso($entry->created_at),
                    'valid_to' => PartnerRules::iso($current?->valid_to), 'model_key' => $current?->model_key];
            }, $market->runtime_region);
    }

    public static function act(AdminAccess $actor, object $market, ?string $ref, array $input, string $kind): array
    {
        Shape::fields($input, $ref ? ['version', 'kind'] : ['evidence_ref']);
        if (! $ref) {
            Shape::valid(Shape::uuid($input['evidence_ref']));
            $evidence = $input['evidence_ref'];
            $ack = $kind === 'device' ? DeviceRights::register($actor, $market, $evidence)
                : self::issue($actor, $market, $evidence);
            $proofHash = Shape::digest(DeviceRights::proof($market, $evidence, $kind));
        } else {
            $kind = $input['kind'];
            Shape::valid(in_array($kind, ['device', 'license'], true));
            $device = $kind === 'device';
            $query = DB::table($device ? 'pc_device_claims' : 'skill_market_grants')
                ->where(['ref' => $ref, 'market_id' => $market->id]);
            $row = (clone $query)->lockForUpdate()->first();
            Guard::check($row && $row->version === $input['version'], 409, 'VERSION_CONFLICT');
            $evidence = $row->evidence_ref;
            $proofHash = $device ? $row->proof_hash : self::hash($row);
            $status = $device ? 'disputed' : 'revoked';
            $query->update([($device ? 'status' : 'state') => $status, 'version' => $row->version + 1]);
            $ack = ['ref' => $ref, 'status' => $status, 'version' => $row->version + 1];
        }
        DB::table('pc_skill_decisions')->insert(['ref' => (string) Str::uuid(), 'market_id' => $market->id,
            'kind' => $kind, 'target_ref' => $ack['ref'], 'evidence_ref' => $evidence, 'action' => $ref ? 'freeze' : 'review',
            'status' => $ack['status'], 'actor' => $actor->subject, 'proof_hash' => $proofHash, 'created_at' => now('UTC')]);

        return $ack;
    }

    private static function issue(AdminAccess $actor, object $market, string $evidence): array
    {
        $p = DeviceRights::proof($market, $evidence, 'license');
        Guard::check($p['issuer_ref'] !== $actor->subject && Shape::uuid($p['receipt_ref'] ?? null)
            && Shape::uuid($p['public_id'] ?? null) && ($p['delivery_channel'] ?? '') === 'app'
            && in_array($p['level'] ?? '', ['L1', 'L2', 'L3'], true)
            && ! empty($p['firmware']) && is_array($p['firmware']) && array_is_list($p['firmware'])
            && is_bool($p['purchase'] ?? null) && is_bool($p['download'] ?? null)
            && Shape::uuid($p['area_ref'] ?? null) && in_array($p['mode'] ?? '', ['remote', 'onsite'], true),
            409, 'PROOF_REQUIRED');
        [$body, $receipt, $version, $code] = CatalogAssets::package($market, $p['receipt_ref'], true);
        $tech = $body['technical'];
        Guard::check($receipt->license_ref === ($p['license_ref'] ?? '') && $receipt->content_sha256 === ($p['sha256'] ?? '')
            && $code === ($p['model_key'] ?? '') && $tech['model_ref'] === ($p['model_ref'] ?? '')
            && $version->version === ($p['version'] ?? '') && $p['valid_to'] <= $body['valid_until']
            && DB::table('local_catalog_links')->where(['public_ref' => $p['public_id'], 'local_kind' => 'product',
                'local_id' => $version->product_id])->sharedLock()->first(), 409, 'LICENSE_DENIED');
        PartnerRules::area($market->id, $p['area_ref'], $p['mode']);
        $query = DB::table('skill_market_grants')->where(['market_id' => $market->id, 'skill_version_id' => $version->id,
            'model_key' => $code, 'delivery_channel' => 'app']);
        $existing = (clone $query)->where('evidence_ref', $evidence)->lockForUpdate()->first();
        if ($existing) {
            Guard::check(self::hash($existing) === Shape::digest($p), 409, 'VERSION_CONFLICT');

            return ['ref' => $existing->ref, 'status' => $existing->state, 'version' => $existing->version];
        }
        Guard::check(! $query->where('state', 'approved')->where('valid_to', '>', PartnerRules::now())
            ->lockForUpdate()->first(), 409, 'LICENSE_CONFLICT');
        $ref = (string) Str::uuid();
        DB::table('skill_market_grants')->insert(['market_id' => $market->id, 'ref' => $ref, 'skill_version_id' => $version->id,
            'model_key' => $code, 'delivery_channel' => 'app', 'license_scope' => Shape::encode($p),
            'asset_digest' => $receipt->content_sha256, 'evidence_ref' => $evidence, 'valid_from' => PartnerRules::date($p['valid_from']),
            'valid_to' => PartnerRules::date($p['valid_to']), 'state' => 'approved', 'reviewer_id' => $actor->adminId,
            'created_at' => now('UTC')]);

        return ['ref' => $ref, 'status' => 'approved', 'version' => 1];
    }

    private static function hash(object $grant): string
    {
        return Shape::digest(json_decode($grant->license_scope, true, 16, JSON_THROW_ON_ERROR));
    }

    public static function resolve(object $market, int $versionId, string $model, bool $file = false): array
    {
        $rows = DB::table('skill_market_grants')->where(['market_id' => $market->id, 'skill_version_id' => $versionId,
            'model_key' => $model, 'delivery_channel' => 'app', 'state' => 'approved'])->where('valid_from', '<=', PartnerRules::now())
            ->where('valid_to', '>', PartnerRules::now())->limit(2)->sharedLock()->get();
        Guard::check(count($rows) === 1, 409, 'LICENSE_DENIED');
        $grant = $rows->first();
        $p = DeviceRights::proof($market, $grant->evidence_ref, 'license');
        Guard::check(self::hash($grant) === Shape::digest($p), 409, 'LICENSE_DENIED');
        [$body, $asset, $version, $key] = CatalogAssets::package($market, $p['receipt_ref'], $file);
        Guard::check($key === $model && $version->id === $versionId && $p['license_ref'] === $asset->license_ref
            && $grant->asset_digest === $asset->content_sha256 && $body['technical']['model_ref'] === $p['model_ref'],
            409, 'LICENSE_DENIED');

        return compact('grant', 'p', 'body', 'asset', 'version');
    }
}
