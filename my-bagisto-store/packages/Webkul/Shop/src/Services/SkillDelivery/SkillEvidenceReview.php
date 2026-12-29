<?php

namespace Webkul\Shop\Services\SkillDelivery;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Webkul\Shop\Models\DeviceBinding;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Models\SkillCompatibilityEvidence as Evidence;
use Webkul\Shop\Models\SkillVersion;
use Webkul\Shop\Services\Ops\OperationLogger;

/** 测试方式沿用 source，登记身份由入口固定。独立复核只对指定设备与字节有效。 */
class SkillEvidenceReview
{
    public function approve(int $id, int $actor, array $input): void
    {
        $data = Validator::make($input, [
            'task_no' => 'required|string|max:100', 'reference' => 'required|string|max:500',
            'scope' => 'required|string|max:500', 'distribution_confirmed' => 'accepted',
            'independent_install' => 'accepted', 'expires_at' => 'required|date|after:now',
        ])->validate();
        DB::transaction(function () use ($id, $actor, $data) {
            $e = Evidence::lockForUpdate()->findOrFail($id);
            $v = SkillVersion::lockForUpdate()->findOrFail($e->skill_version_id);
            $b = $e->device_did ? DeviceBinding::where('did', $e->device_did)->lockForUpdate()->first() : null;
            $asset = app(SkillDeliveryAssetResolver::class)->resolveForVersion($v->id, $e->model_code, (int) $e->asset_id);
            $snapshot = $b?->meta['capability_snapshot'] ?? [];
            if (! DB::table('admins')->where('id', $actor)->where('status', 1)->exists()
                || $e->independent_review || ! $asset || ! $b || ! is_array($snapshot)
                || $b->model?->model_code !== $e->model_code
                || ! $this->matches($e, $v, $asset, $b, $e->model_code, $e->firmware_version, $snapshot)) {
                throw ValidationException::withMessages(['evidence' => '来源、设备、环境、产物或验证范围不符，或本条已复核。请重新登记。']);
            }
            $context = (array) $e->test_context;
            $request = null;
            if ($context['origin'] === 'developer') {
                $request = DB::table('scene_requests')->where('request_no', $context['request_no'] ?? '')
                    ->lockForUpdate()->first();
                if (! $request || blank($context['steps'] ?? null) || blank($context['limits'] ?? null)) {
                    throw ValidationException::withMessages(['evidence' => '独立复核须核对原始需求单、自测步骤及限制。']);
                }
            }
            $e->independent_review = [
                'request_id' => $request?->id, 'request_revision' => $request?->revision_no,
                'admin_id' => $actor, 'reviewed_at' => now()->timestamp, 'expires_at' => strtotime($data['expires_at']),
                'task_no' => $data['task_no'], 'reference' => $data['reference'], 'scope' => $data['scope'],
                'distribution_confirmed' => true, 'independent_install' => true,
                'fingerprint' => $this->fingerprint($e, $v, $b),
            ];
            $e->save();
            app(OperationLogger::class)->logOrFail('admin', $actor, 'skill.evidence.reviewed', 'skill_compatibility_evidence', $id,
                ['asset_id' => $asset->id, 'version_id' => $v->id, 'expires_at' => $e->independent_review['expires_at']]);
        });
    }

    public function valid(Evidence $e, SkillVersion $v, SkillAsset $asset, ?DeviceBinding $b, ?string $model, ?string $firmware, array $snapshot): bool
    {
        $review = $e->independent_review;

        if (($e->test_context['origin'] ?? null) === 'developer'
            && (empty($review['request_id']) || ! DB::table('scene_requests')->where('id', $review['request_id'])
                ->where('request_no', $e->test_context['request_no'] ?? '')
                ->where('revision_no', $review['request_revision'] ?? null)->exists())) {
            return false;
        }

        return $b && ! empty($review['admin_id']) && ! empty($review['reference']) && ! empty($review['task_no'])
            && ! empty($review['scope']) && ($review['distribution_confirmed'] ?? false) === true
            && ($review['independent_install'] ?? false) === true && ($review['expires_at'] ?? 0) > now()->timestamp
            && hash_equals($this->fingerprint($e, $v, $b), $review['fingerprint'] ?? '')
            && $this->matches($e, $v, $asset, $b, $model, $firmware, $snapshot);
    }

    private function fingerprint(Evidence $e, SkillVersion $v, DeviceBinding $b): string
    {
        return hash('sha256', json_encode([$e->id, $e->test_context, $e->summary, $e->getRawOriginal('observed_at'), $e->verified_by, $e->device_did, $e->asset_id, $e->asset_hash, $e->model_code,
            $e->firmware_version, $e->sdk_version, $e->development_version, $e->agent_version,
            $v->id, $v->version, $v->compatibility, $v->delivery_channels, $b->id, $b->owner_customer_id, $b->model_id,
            $b->devices_id, $b->getRawOriginal('bound_at')], JSON_THROW_ON_ERROR));
    }

    private function matches(Evidence $e, SkillVersion $v, SkillAsset $asset, DeviceBinding $b, ?string $model, ?string $firmware, array $snapshot): bool
    {
        $origin = $e->test_context['origin'] ?? null;
        if (! (($origin === 'developer' && $v->seller_id && $e->verified_by === 'seller:'.$v->seller_id)
            || ($origin === 'internal' && $e->verified_by === 'internal:key'))) {
            return false;
        }
        if ($v->status !== 'published' || (int) $v->product_id !== $e->product_id || ! $e->observed_at || $e->observed_at->isFuture()
            || $e->source !== 'device' || $e->evidence_type !== 'install' || $e->result !== 'match'
            || ! $b->owner_customer_id || $b->bind_status !== 'bound' || ! $e->device_did || $b->did !== $e->device_did
            || $e->model_code !== $model || ($snapshot['model_code'] ?? $model) !== $model
            || ! $firmware || $e->firmware_version !== $firmware || ! $e->sdk_version
            || $e->asset_id !== (int) $asset->id || $e->asset_hash !== $asset->file_hash || ! $asset->isFile()
            || ! preg_match('/^[a-f0-9]{64}$/D', (string) $e->asset_hash)) {
            return false;
        }
        foreach (['firmware_version', 'sdk_version', 'agent_version', 'development_version'] as $key) {
            if (($snapshot[$key] ?? null) !== $e->$key) {
                return false;
            }
        }

        return self::bytesMatch($asset);
    }

    public static function bytesMatch(SkillAsset $asset): bool
    {
        if (! $asset->fileExists()) {
            return false;
        }
        $stream = Storage::disk(SkillAsset::disk())->readStream($asset->file_path);
        if (! is_resource($stream)) {
            return false;
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return feof($stream) && hash_equals((string) $asset->file_hash, hash_final($hash));
        } finally {
            fclose($stream);
        }
    }
}
