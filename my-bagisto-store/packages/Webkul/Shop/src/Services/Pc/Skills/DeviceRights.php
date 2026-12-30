<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Skills;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Admin\Services\Regional\AdminAccess;
use Webkul\Shop\Models\Device;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\CustomerRecords;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\SkillDelivery\DeviceBindingService;

/** 只接收获批的排他性签证。设备登记、代理注册、临时所在地均不能写入归属。 */
final class DeviceRights
{
    public static function proof(object $market, string $ref, string $purpose): array
    {
        $bundle = json_decode((string) getenv('PC_SKILL_EVIDENCE', true), true, 16)[$market->code][$ref] ?? [];
        $key = base64_decode((string) getenv('PC_SKILL_AUTHORITY_PUBLIC', true), true);
        $sig = base64_decode((string) ($bundle['signature'] ?? ''), true);
        $p = $bundle['payload'] ?? null;
        Guard::check(is_array($p) && Shape::uuid($ref) && ($p['ref'] ?? '') === $ref && ($p['kind'] ?? '') === $purpose
            && ($p['region'] ?? '') === $market->runtime_region && ($p['market'] ?? '') === $market->code
            && Shape::uuid($p['issuer_ref'] ?? null) && ($p['approved'] ?? null) === true
            && is_string($key) && strlen($key) === 32 && is_string($sig) && strlen($sig) === 64
            && function_exists('sodium_crypto_sign_verify_detached')
            && sodium_crypto_sign_verify_detached($sig, 'pc.skill.v1|'.Shape::encode($p), $key)
            && PartnerRules::date($p['valid_from'] ?? null) <= PartnerRules::now()
            && PartnerRules::date($p['valid_to'] ?? null) > PartnerRules::now(), 409, 'PROOF_REQUIRED');

        return $p;
    }

    private static function binding(object $device, int $owner): array
    {
        $model = Device::query()->whereKey($device->id)->where('customer_id', $owner)
            ->where('bind_status', Device::STATUS_BOUND)->lockForUpdate()->first();
        Guard::check($model && $model->sn && $model->binding_id, 409, 'REGISTRATION_ONLY');
        $b = DB::table('device_binding')->where('id', $model->binding_id)->lockForUpdate()->first();
        $resolved = app(DeviceBindingService::class)->resolveForCustomer($model, $owner, false);
        Guard::check($b && $b->did && $b->sn === $model->sn && $b->owner_customer_id === $owner
            && $b->devices_id === $model->id && $b->bind_status === 'bound' && $b->bound_at && $b->model_id
            && $resolved['ok'] && $resolved['binding']?->id === $b->id, 409, 'OWNERSHIP_UNVERIFIED');
        $hardware = hash('sha256', strtoupper(trim($b->sn)));
        $code = DB::table('device_model')->where('id', $b->model_id)->sharedLock()->value('model_code');
        $meta = json_decode((string) $b->meta, true);
        $reported = $meta['capability_snapshot'] ?? [];
        $firmware = $model->firmware_version ?: ($reported['firmware_version'] ?? null);
        Guard::check($code && $firmware && (! $model->model_code || $model->model_code === $code)
            && ($reported['model_code'] ?? $code) === $code && ($reported['firmware_version'] ?? $firmware) === $firmware,
            409, 'MODEL_REVIEW');
        $duplicates = DB::table('device_binding')->where('id', '<>', $b->id)->where('bind_status', 'bound')
            ->where(fn ($q) => $q->where('sn', $b->sn)->orWhere('did', $b->did)->orWhere('devices_id', $model->id))
            ->lockForUpdate()->first(['id']) || DB::table('devices')->where('id', '<>', $model->id)
            ->where('bind_status', Device::STATUS_BOUND)->where(fn ($q) => $q->where('sn', $b->sn)->orWhere('binding_id', $b->id))
            ->lockForUpdate()->first(['id']);
        $ownerHash = Shape::digest([$b->did, $b->sn, $b->id, $owner, $model->id, $b->bound_at]);

        return [$b, $hardware, $ownerHash, $code, $firmware, $duplicates];
    }

    public static function register(AdminAccess $actor, object $market, string $ref): array
    {
        Guard::check(RegionalModules::installed('pc.skill_safety'), 403, 'FEATURE_DISABLED');
        $p = self::proof($market, $ref, 'device');
        Guard::check(($p['exclusive'] ?? false) === true && ($p['transfer'] ?? '') === 'none'
            && $p['issuer_ref'] !== $actor->subject && is_int($p['device_id'] ?? null) && is_int($p['customer_id'] ?? null)
            && Shape::uuid($p['model_ref'] ?? null) && Shape::uuid($p['registry_ref'] ?? null), 409, 'PROOF_REQUIRED');
        $device = DB::table('devices')->where(['id' => $p['device_id'], 'customer_id' => $p['customer_id']])->lockForUpdate()->first();
        Guard::check($device !== null, 404, 'NOT_FOUND');
        [$b, $hardware, $owner, $code, $firmware, $conflict] = self::binding($device, $p['customer_id']);
        Guard::check(($p['hardware_hash'] ?? '') === $hardware && ($p['owner_hash'] ?? '') === $owner
            && ($p['model_key'] ?? '') === $code && ($p['firmware'] ?? '') === $firmware, 409, 'PROOF_MISMATCH');
        // 本区共享防重键只保留摘要和冲突状态。任何市场都不能读取另一个市场的权属行。
        $register = DB::table('pc_device_disputes');
        $register->insertOrIgnore(['ref' => (string) Str::uuid(), 'hardware_hash' => $hardware,
            'evidence_hash' => Shape::digest($p), 'status' => 'reserved', 'created_at' => now('UTC')]);
        $pin = $register->where('hardware_hash', $hardware)->lockForUpdate()->sole();
        if ($pin->status !== 'reserved' || $conflict || ! hash_equals($pin->evidence_hash, Shape::digest($p))) {
            $register->update(['status' => 'pending_review']);

            return ['ref' => $ref, 'status' => 'disputed'];
        }
        $all = DB::table('pc_device_claims')->where('market_id', $market->id)->where(fn ($q) => $q->where('device_id', $device->id)
            ->orWhere('binding_id', $b->id)->orWhere('hardware_hash', $hardware))->lockForUpdate()->get();
        $existing = $all->first();
        if ($existing && $existing->market_id === $market->id && $existing->proof_hash === Shape::digest($p)
            && ! $conflict && $all->count() === 1) {
            return ['ref' => $existing->ref, 'status' => $existing->status, 'version' => $existing->version];
        }
        if ($existing) {
            DB::table('pc_device_claims')->whereIn('id', $all->pluck('id'))->update(['status' => 'disputed',
                'version' => DB::raw('version + 1')]);

            return ['ref' => $ref, 'status' => 'disputed'];
        }
        $status = $conflict ? 'disputed' : 'confirmed';
        $claim = (string) Str::uuid();
        DB::table('pc_device_claims')->insert(['market_id' => $market->id, 'ref' => $claim, 'customer_id' => $p['customer_id'],
            'device_id' => $device->id, 'binding_id' => $b->id, 'hardware_hash' => $hardware, 'owner_hash' => $owner,
            'model_ref' => $p['model_ref'], 'model_key' => $code, 'firmware' => $firmware, 'proof_hash' => Shape::digest($p),
            'valid_from' => PartnerRules::date($p['valid_from']), 'valid_to' => PartnerRules::date($p['valid_to']),
            'evidence_ref' => $ref, 'status' => $status, 'reviewer_id' => $actor->adminId, 'created_at' => now('UTC')]);
        if (! $conflict) {
            CustomerRecords::attach($market, $p['customer_id'], 'devices', $device->id);
        }

        return ['ref' => $claim, 'status' => $status, 'version' => 1];
    }

    public static function requireDevice(object $market, int $owner, string $ref): array
    {
        Guard::check(RegionalModules::installed('pc.skill_safety'), 403, 'FEATURE_DISABLED');
        $device = CustomerRecords::locate(CustomerRecords::owned($market, $owner, 'devices'), $market, 'devices', $ref, true);
        [$b, $hardware, $stamp, $model, $firmware, $conflict] = self::binding($device, $owner);
        $claim = DB::table('pc_device_claims')->where(['market_id' => $market->id, 'customer_id' => $owner,
            'device_id' => $device->id, 'binding_id' => $b->id, 'hardware_hash' => $hardware])->lockForUpdate()->first();
        $pin = DB::table('pc_device_disputes')->where(['hardware_hash' => $hardware, 'status' => 'reserved'])
            ->lockForUpdate()->first(['evidence_hash']);
        Guard::check($pin && $claim && hash_equals($pin->evidence_hash, $claim->proof_hash), 409, 'OWNERSHIP_REVIEW');
        Guard::check(! $conflict && $claim && $claim->status === 'confirmed' && $claim->owner_hash === $stamp
            && $claim->model_key === $model && $claim->firmware === $firmware && $claim->valid_from <= PartnerRules::now()
            && $claim->valid_to > PartnerRules::now(), 409, 'OWNERSHIP_REVIEW');
        $p = self::proof($market, $claim->evidence_ref, 'device');
        Guard::check($claim->proof_hash === Shape::digest($p) && $p['exclusive'] === true && $p['transfer'] === 'none',
            409, 'OWNERSHIP_REVIEW');

        return [$device, $claim, $b];
    }
}
