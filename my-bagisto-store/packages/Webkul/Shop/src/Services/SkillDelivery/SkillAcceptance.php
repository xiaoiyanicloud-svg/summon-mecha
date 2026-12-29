<?php

namespace Webkul\Shop\Services\SkillDelivery;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Deploy\KillSwitchService;
use Webkul\Shop\Services\Ops\OperationLogger;

final class SkillAcceptance
{
    public function __construct(private OperationLogger $log) {}

    public function assign(int $version, int $actor, array $data): void
    {
        $input = Validator::make($data, [
            'entitlement_id' => 'required|integer|min:1',
            'criteria' => 'required|string|max:2000',
        ])->validate();
        $criteria = preg_split('/\R+/u', trim($input['criteria']));
        $criteria = array_map('trim', $criteria);
        Validator::make(compact('criteria'), [
            'criteria' => 'required|array|min:1|max:10', 'criteria.*' => 'required|string|distinct|max:200',
        ])->validate();

        DB::transaction(function () use ($actor, $version, $input, $criteria) {
            $e = SkillEntitlement::where('skill_version_id', $version)->lockForUpdate()->findOrFail($input['entitlement_id']);
            $meta = (array) $e->meta;
            if (isset($meta['acceptance']) || ! DB::table('admins')->where('id', $actor)->where('status', 1)->exists()) {
                $this->invalid();
            }
            $meta['acceptance'] = [
                'subject' => $this->subject($e), 'criteria' => $criteria, 'assigned_by' => $actor,
                'assigned_at' => now()->toISOString(), 'status' => 'pending', 'reports' => [],
            ];
            $e->update(['meta' => $meta]);
            $this->log->logOrFail('admin', $actor, 'skill.acceptance.assigned', 'skill_entitlement', $e->id,
                ['version_id' => $version, 'count' => count($criteria)]);
        });
    }

    // Caller holds the customer's order, line, product and entitlement locks.
    public function report(SkillEntitlement $e, array $data): array
    {
        $meta = (array) $e->meta;
        $task = $meta['acceptance'] ?? null;
        if (! $task || $this->subject($e) != $task['subject']) {
            $this->invalid();
        }
        $input = Validator::make($data, [
            'revision' => 'required|integer|min:0',
            'items' => 'required|array|list|size:'.count($task['criteria']),
            'items.*' => 'required|array:result,evidence',
            'items.*.result' => 'required|in:pass,rectify,reject',
            'items.*.evidence' => 'required|string|max:500',
        ])->validate();
        $rev = (int) $input['revision'];
        $items = $input['items'];
        if (isset($task['reports'][$rev]) && $task['reports'][$rev]['items'] == $items) {
            return $task;
        }
        if ($rev !== count($task['reports']) || ! in_array($task['status'], ['pending', 'rectify'], true)) {
            $this->invalid();
        }
        $results = array_column($items, 'result');
        $task['status'] = in_array('reject', $results, true) ? 'reject'
            : (in_array('rectify', $results, true) ? 'rectify' : 'pass');
        $task['reports'][] = ['customer_id' => (int) $e->customer_id, 'at' => now()->toISOString(), 'items' => $items];
        $meta['acceptance'] = $task;
        $e->update(['meta' => $meta]);
        $this->log->logOrFail('customer', (int) $e->customer_id, 'skill.acceptance.reported', 'skill_entitlement', $e->id,
            ['revision' => $rev, 'result' => $task['status']]);

        return $task;
    }

    private function subject(SkillEntitlement $e): array
    {
        if ($e->isTrial() || ! $e->isUsable() || ! $e->isOrderPaid() || ! $e->permitsDevice(null, true)
            || $e->status !== SkillEntitlement::STATUS_ACTIVE || ! $e->version
            || (int) $e->version->product_id !== (int) $e->product_id
            || app(KillSwitchService::class)->isBlockedFor((int) $e->product_id, 'download', true)) {
            $this->invalid();
        }
        $meta = (array) $e->meta;
        $id = $meta['installation']['asset_id'] ?? null;
        $digest = $meta['installation']['hash'] ?? null;
        if (! $id || ! $digest || ! in_array($meta['installed_by'] ?? null, ['user_reported', 'agent'], true)) {
            $this->invalid();
        }
        $asset = app(SkillDeliveryAssetResolver::class)->resolveForVersion(
            (int) $e->skill_version_id, $e->device->model_code, (int) $id, declaredSha256: $digest
        );
        if (! $asset || ! SkillEvidenceReview::bytesMatch($asset)) {
            $this->invalid();
        }

        return [
            'order_id' => $e->order_id, 'order_item_id' => $e->order_item_id, 'customer_id' => $e->customer_id,
            'device_id' => $e->device_id, 'model' => $e->device->model_code, 'did' => $meta['installed_did'] ?? null,
            'version_id' => $e->skill_version_id, 'version' => $e->version->version,
            'asset_id' => $id, 'sha256' => $digest, 'installed_by' => $meta['installed_by'],
        ];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['acceptance' => '请核对已安装的授权、设备、交付文件及最新验收进度。']);
    }
}
