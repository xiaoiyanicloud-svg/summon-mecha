<?php

namespace Webkul\Shop\Services\Scenes;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** 人工核实的承接回执，随内部活动追加。独立的能力评估和逐台预留仍须通过。 */
class SceneSupplyResponse
{
    public const CHECKS = [
        'own' => ['model' => '机型', 'firmware' => '固件', 'interface' => '接口', 'skill' => '现有技能或定制评估'],
        'rent' => ['device' => '实机编号 SN（多台用逗号分隔）', 'staff' => '人员', 'transport' => '运输', 'rehearsal' => '彩排', 'backup' => '备用安排'],
    ];

    public function validate(object $request, array $input): array
    {
        $rules = [
            'candidate' => 'required|string|max:160', 'role' => 'required|in:merchant,developer',
            'decision' => 'required|in:pending,declined,accepted', 'mode' => 'required|in:own,rent',
            'reason' => 'required|string|max:500', 'alternative' => 'required_if:decision,declined|nullable|string|max:500',
            'basis' => 'nullable|string|max:500', 'cost_minor' => 'nullable|integer|min:0|max:999999999',
            'available_from' => 'nullable|date_format:Y-m-d', 'available_until' => 'nullable|date_format:Y-m-d|after_or_equal:available_from',
        ];
        $checks = self::CHECKS[($input['mode'] ?? null) === 'own' ? 'own' : 'rent'];
        foreach ($checks as $key => $label) {
            $rules[$key] = 'nullable|string|max:300';
        }
        $data = Validator::make($input, $rules)->validate();
        $data['revision'] = (int) $request->revision_no;
        $revision = DB::table('scene_request_revisions')->where('request_id', $request->id)->where('revision_no', $request->revision_no)->first();
        $facts = SceneWorkflow::unpack($revision->facts);
        if ($data['decision'] === 'accepted') {
            $missing = [];
            foreach (['basis', 'cost_minor', 'available_from', 'available_until', ...array_keys($checks)] as $key) {
                if (! isset($data[$key]) || trim((string) $data[$key]) === '') {
                    $missing[] = $key;
                }
            }
            if (! isset($facts['starts_at'], $facts['ends_at']) || ($data['available_from'] ?? '') > substr($facts['starts_at'], 0, 10)
                || ($data['available_until'] ?? '') < substr($facts['ends_at'], 0, 10)) {
                $missing[] = 'schedule';
            }
            if (isset($facts['own_device']) && $facts['own_device'] !== ($data['mode'] === 'own')) {
                $missing[] = 'own_device';
            }
            if ($data['mode'] === 'own' && ! empty($facts['target_model'])
                && strcasecmp(trim($facts['target_model']), trim($data['model'] ?? '')) !== 0) {
                $missing[] = 'target_model';
            }
            if ($data['mode'] === 'rent' && ! empty($data['device'])) {
                $serials = $this->serials($data);
                $bindings = DB::table('device_binding')->whereIn('sn', $serials)->where('bind_status', 'bound')->get();
                if (! empty($facts['target_model'])) {
                    foreach ($bindings as $binding) {
                        $model = app(SceneQualificationService::class)->bindingSnapshot($binding)['model_code'];
                        if (! $model || strcasecmp(trim($facts['target_model']), trim($model)) !== 0) {
                            $missing[] = 'target_model';
                            break;
                        }
                    }
                }
                $identified = $bindings->map(fn ($row) => strtoupper($row->sn))->sort()->values()->all();
                if (! $serials || $identified !== $serials || count(array_unique($serials)) !== count($serials)) {
                    $missing[] = 'device_identity';
                }
            }
            if ($missing) {
                $data['decision'] = 'pending';
                $data['missing'] = $missing;
            }
        }

        return $data;
    }

    public function serials(array $response): array
    {
        $serials = preg_split('/[\s,，]+/u', strtoupper(trim($response['device'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        sort($serials, SORT_STRING);

        return $serials;
    }

    public function checkQuantities(array $facts, array $response, int $robotCount): void
    {
        if ($response['mode'] !== 'rent') {
            return;
        }
        $peak = (int) ($facts['quantity'] ?? 0);
        if (! empty($facts['daily_quantities'])) {
            $days = [];
            foreach (preg_split('/[,，;；\n]+/u', $facts['daily_quantities']) as $part) {
                if (! preg_match('/^第([1-9]\d{0,2})天([1-9]\d{0,3})台$/uD', trim($part), $m)
                    || isset($days[$m[1]]) || (int) $m[1] > ($facts['duration_days'] ?? 365)) {
                    throw new SceneWorkflowException('SCENE_DAILY_PLAN_PENDING', '请与客户核对分日台数，例如第2天2台。', 409);
                }
                $days[$m[1]] = (int) $m[2];
                $peak = max($peak, (int) $m[2]);
            }
        }
        if (($peak && $peak !== $robotCount) || count($this->serials($response)) !== $robotCount) {
            throw new SceneWorkflowException('SCENE_SUPPLY_QUANTITY', '请核实需求峰值台数、承接实机和报价清单，按完整时段预留全部实机。', 409);
        }
    }

    public function current(object $request): ?array
    {
        $note = DB::table('scene_activities')->where('request_id', $request->id)->where('kind', 'supply')->orderByDesc('id')->value('note');
        $response = $note ? SceneWorkflow::unpack($note) : [];

        return ($response['revision'] ?? null) === (int) $request->revision_no ? $response : null;
    }

    public function requireAccepted(object $request): void
    {
        if (! $request->assignee_id || ($this->current($request)['decision'] ?? null) !== 'accepted') {
            throw new SceneWorkflowException('SCENE_SUPPLY_PENDING', '本版需求尚无负责人或完整的承接回执，请先人工核实供给。', 409);
        }
    }
}
