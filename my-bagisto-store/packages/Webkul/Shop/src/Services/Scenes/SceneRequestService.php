<?php

namespace Webkul\Shop\Services\Scenes;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SceneRequestService
{
    public function __construct(protected SceneWorkflow $flow, protected SceneSchemaRegistry $schemas, protected ScenePublicationService $publication) {}

    public function create(ScenePrincipal $owner, string $key, array $input): array
    {
        $this->flow->enabled('requests_enabled');
        $data = $this->validate($input);
        $guestCapability = $owner->customerId ? null : $owner->guestCapability();

        return $this->flow->command($owner->scope(), 'scene.request.create', $key, $data, function () use ($owner, $data, $guestCapability) {
            $revision = null;
            if (! empty($data['scene_id'])) {
                if (config('scenes.publication_v2')) {
                    if (empty($data['scene_revision_id'])) {
                        throw new SceneWorkflowException('SCENE_REVISION_REQUIRED', '请先刷新场景再提交。', 409);
                    }
                    $revision = $this->publication->active((int) $data['scene_id'], (int) $data['scene_revision_id'], true);
                } else {
                    $scene = SceneWorkflow::requireRow('scenes', (int) $data['scene_id']);
                    if (! $scene->status) {
                        throw new SceneWorkflowException('SCENE_UNAVAILABLE', '场景已停用。', 404);
                    }
                    $data['category'] = $scene->category;
                }
            }
            $schema = $revision ? SceneWorkflow::unpack($revision->requirement_schema) : $this->schemas->schema($data['category'] ?? 'enterprise');
            $facts = $this->schemas->validate($data['facts'], $schema);
            $id = DB::table('scene_requests')->insertGetId([
                'request_no' => 'SR-'.strtoupper(str_replace('-', '', (string) Str::uuid())),
                'customer_id' => $owner->customerId, 'guest_access_hash' => $owner->customerId ? null : $owner->guestHash,
                'guest_expires_at' => $guestCapability?->expires_at,
                'scene_id' => $data['scene_id'] ?? null, 'scene_revision_id' => $revision?->id,
                'revision_no' => 1, 'row_version' => 1, 'state' => 'submitted',
                'source' => $data['source'], 'consent_version' => $data['consent_version'],
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $sourceSnapshot = isset($data['ai_snapshot']) ? $this->aiSnapshot($data['ai_snapshot'], $schema, $facts) : null;
            $this->writeRevision($id, 1, $data['original_text'], $facts, $schema, $sourceSnapshot);
            app(SceneIntakeClockService::class)->start(SceneWorkflow::requireRow('scene_requests', $id, false));
            DB::table('scene_request_contacts')->insert([
                'request_id' => $id, 'encrypted_contact' => Crypt::encryptString(SceneWorkflow::json($data['contact'])),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->activity($id, 'submitted', 'customer', $owner->customerId, null, 'customer');
            $this->flow->record($owner->customerId ? 'customer' : 'guest', $owner->customerId, 'scene_request', $id, 1, 'scene.request.submitted');

            return $this->summary(SceneWorkflow::requireRow('scene_requests', $id, false));
        }, fn ($result) => $owner->request((int) $result['id']));
    }

    public function supplement(ScenePrincipal $owner, int $id, int $expected, string $key, array $input): array
    {
        $this->flow->enabled('requests_enabled');
        $data = Validator::make($input, ['original_text' => 'required|string|max:20000', 'facts' => 'present|array|max:30', 'upgrade_schema_version' => 'sometimes|in:2'])->validate();

        return $this->flow->command($owner->scope(), 'scene.request.supplement:'.$id, $key, [$expected, $data], function () use ($owner, $id, $expected, $data) {
            $row = $owner->request($id, true);
            SceneWorkflow::version($row, $expected);
            if (in_array($row->state, ['converted', 'closed', 'cancelled'], true)) {
                throw new SceneWorkflowException('SCENE_CHANGE_REQUIRED', '已进入履约或关闭的需求请通过变更或售后入口处理。', 409);
            }
            $previous = DB::table('scene_request_revisions')->where('request_id', $id)->where('revision_no', $row->revision_no)->first();
            $schema = SceneWorkflow::unpack($previous->schema_snapshot);
            if (isset($data['upgrade_schema_version'])) {
                $schema = $this->schemas->schema($schema['category'], 2);
            }
            $facts = $this->schemas->validate($data['facts'], $schema);
            $next = (int) $row->revision_no + 1;
            $this->supplyFollowUp($row, 'revised');
            $this->writeRevision($id, $next, $data['original_text'], $facts, $schema, $previous->source_snapshot ? SceneWorkflow::unpack($previous->source_snapshot) : null);
            DB::table('scene_requests')->where('id', $id)->update(['revision_no' => $next, 'row_version' => $expected + 1, 'state' => 'submitted', 'updated_at' => now('UTC')]);
            app(SceneQuoteLifecycleService::class)->invalidate($id, ['draft', 'in_review', 'approved', 'sent', 'accepted', 'returned'],
                'request_revised', $owner->customerId ? 'customer' : 'guest', $owner->customerId);
            $this->activity($id, 'supplemented', 'customer', $owner->customerId, null, 'customer');
            $this->flow->record($owner->customerId ? 'customer' : 'guest', $owner->customerId, 'scene_request', $id, $expected + 1, 'scene.request.supplemented');

            return $this->summary(SceneWorkflow::requireRow('scene_requests', $id, false));
        }, fn () => $owner->request($id));
    }

    public function claim(ScenePrincipal $owner, int $id): array
    {
        $this->flow->enabled('requests_enabled');
        if (! $owner->customerId || ! $owner->guestHash) {
            throw new SceneWorkflowException('SCENE_CLAIM_PROOF_REQUIRED', '登录后仍需提供原需求访问凭证。', 403);
        }
        $owner->guestCapability();

        return DB::transaction(function () use ($owner, $id) {
            $row = SceneWorkflow::requireRow('scene_requests', $id);
            if ((int) $row->customer_id === $owner->customerId) {
                return $this->summary($row);
            }
            if ($row->customer_id || ! $row->guest_access_hash || ! hash_equals($row->guest_access_hash, $owner->guestHash) || $row->guest_expires_at <= now('UTC')) {
                throw new SceneWorkflowException('SCENE_OBJECT_NOT_FOUND', '原访问凭证无效或已过期。', 404);
            }
            DB::table('scene_requests')->where('id', $id)->update([
                'customer_id' => $owner->customerId, 'guest_access_hash' => null, 'guest_expires_at' => null,
                'row_version' => $row->row_version + 1, 'updated_at' => now('UTC'),
            ]);
            $this->flow->record('customer', $owner->customerId, 'scene_request', $id, $row->row_version + 1, 'scene.request.claimed');

            return $this->summary(SceneWorkflow::requireRow('scene_requests', $id, false));
        }, 3);
    }

    public function operate(int $id, int $expected, string $action, array $input, int $actor): array
    {
        $this->flow->enabled('requests_enabled');
        $data = Validator::make($input, [
            'assignee_id' => 'nullable|integer|exists:admins,id', 'note' => 'nullable|string|max:5000',
            'occurred_at' => 'nullable|date', 'channel' => 'nullable|in:phone,email,in_person,wechat',
        ])->validate();

        return DB::transaction(function () use ($id, $expected, $action, $data, $actor, $input) {
            $row = SceneWorkflow::requireRow('scene_requests', $id);
            SceneWorkflow::version($row, $expected);
            if (in_array($row->state, ['converted', 'closed', 'cancelled'], true)) {
                throw new SceneWorkflowException('SCENE_STATE_CONFLICT', '该需求已进入履约或已关闭。', 409);
            }
            $patch = ['row_version' => $expected + 1, 'updated_at' => now('UTC')];
            if ($action === 'assign' && ! empty($data['assignee_id'])) {
                if (! DB::table('admins')->where('id', $data['assignee_id'])->where('status', 1)->exists()) {
                    throw new SceneWorkflowException('SCENE_ASSIGNEE_INACTIVE', '不能分派给已停用的工作人员。');
                }
                $patch += ['assignee_id' => $data['assignee_id'], 'state' => $row->state === 'submitted' ? 'triaged' : $row->state];
                app(SceneIntakeClockService::class)->routed($id, (int) $data['assignee_id']);
            } elseif ($action === 'supply') {
                if (! $row->assignee_id) {
                    throw new SceneWorkflowException('SCENE_ASSIGN_FIRST', '请先分派需求。', 409);
                }
                $response = app(SceneSupplyResponse::class)->validate($row, $input);
                $this->supplyFollowUp($row, $response['decision']);
                $data = ['note' => SceneWorkflow::json($response)];
                app(SceneQuoteLifecycleService::class)->invalidate($id, ['draft', 'in_review', 'approved', 'sent', 'accepted', 'returned'],
                    'supply_updated', 'admin', $actor);
                $patch['state'] = 'triaged';
            } elseif ($action === 'contact' && ! empty($data['note']) && ! empty($data['occurred_at']) && ! empty($data['channel'])) {
                $data['occurred_at'] = SceneTime::occurredAt($data['occurred_at']);
                app(SceneIntakeClockService::class)->contacted($row, $data['occurred_at']);
            } elseif ($action === 'close' && ! empty($data['note'])) {
                if (DB::table('scene_quotes')->where('request_id', $id)->where('state', 'accepted')->exists()) {
                    throw new SceneWorkflowException('SCENE_ACCEPTED_QUOTE_EXISTS', '已有接受的报价，需先处理商务撤销。', 409);
                }
                $patch['state'] = 'closed';
                $this->supplyFollowUp($row, 'closed');
                DB::table('scene_service_clocks')->where('request_id', $id)->where('state', 'awaiting_contact')->update(['state' => 'stopped', 'updated_at' => now('UTC')]);
                DB::table('scene_operation_todos')->where('request_id', $id)->where('state', 'open')->whereIn('kind', ['calendar_unconfigured', 'contact_overdue', 'contact_escalation', 'unassigned_request'])->update(['state' => 'resolved', 'resolution_code' => 'request_closed', 'updated_at' => now('UTC')]);
                app(SceneQuoteLifecycleService::class)->invalidate($id, ['draft', 'in_review', 'approved', 'sent', 'returned'], 'request_closed', 'admin', $actor);
            } else {
                throw new SceneWorkflowException('SCENE_OPERATION_INVALID', '操作或必填资料无效。');
            }
            DB::table('scene_requests')->where('id', $id)->update($patch);
            $this->activity($id, $action, 'admin', $actor, $data['note'] ?? null, 'internal', $data['occurred_at'] ?? null);
            $this->flow->record('admin', $actor, 'scene_request', $id, $expected + 1, 'scene.request.'.$action);

            return $this->summary(SceneWorkflow::requireRow('scene_requests', $id, false));
        }, 3);
    }

    private function supplyFollowUp(object $request, string $decision): void
    {
        DB::table('scene_operation_todos')->where('request_id', $request->id)->where('kind', 'supply_follow_up')->where('state', 'open')
            ->update(['state' => 'resolved', 'resolution_code' => 'supply_'.$decision, 'updated_at' => now('UTC')]);
        if (in_array($decision, ['declined', 'pending', 'revised'], true) && $request->assignee_id) {
            DB::table('scene_operation_todos')->insert([
                'dedupe_key' => 'supply:'.$request->id.':'.$request->row_version, 'kind' => 'supply_follow_up',
                'request_id' => $request->id, 'assignee_id' => $request->assignee_id, 'state' => 'open',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
    }

    public function detail(ScenePrincipal $owner, int $id): array
    {
        $row = $owner->request($id);
        $revision = DB::table('scene_request_revisions')->where('request_id', $id)->where('revision_no', $row->revision_no)->first();
        $quotes = DB::table('scene_quotes')->where('request_id', $id)->where('customer_visible', true)->orderByDesc('version')->get();
        $projects = DB::table('scene_projects')->where('request_id', $id)->get(['id', 'project_no', 'state', 'commercial_state', 'payment_state']);

        $decision = app(SceneSupplyResponse::class)->current($row)['decision'] ?? null;
        $next = match (true) {
            in_array($row->state, ['closed', 'cancelled'], true) => '需求已结束，如需调整请重新提交。',
            $row->state === 'converted' => '请查看项目中的现场任务、验收和售后。',
            ! $row->assignee_id => '已进入人工分派队列，等待负责人接单。',
            $row->state === 'accepted' => '已确认报价，等待商务复核和资源落实。',
            $quotes->contains('state', 'sent') => '请核对报价和档期后确认或退回。',
            $decision === 'declined' => '候选方未能承接，负责人将核实替代方案。',
            $decision === 'accepted' => '已有承接回执，等待方案及报价复核。',
            default => '负责人将核实现场条件、设备和可用档期。',
        };

        return $this->summary($row) + [
            'assigned' => (bool) $row->assignee_id, 'next_step' => $next,
            'original_text' => $revision->original_text, 'facts' => SceneWorkflow::unpack($revision->facts),
            'schema' => SceneWorkflow::unpack($revision->schema_snapshot),
            'source_snapshot' => $revision->source_snapshot ? SceneWorkflow::unpack($revision->source_snapshot) : null,
            'quotes' => $quotes->map(fn ($q) => app(SceneProposalService::class)->customerDto($q))->all(),
            'projects' => $projects->all(),
            'activities' => DB::table('scene_activities')->where('request_id', $id)->where('visibility', 'customer')->orderBy('id')->get(['id', 'kind', 'occurred_at'])->all(),
            'attachments' => DB::table('scene_attachments')->where('request_id', $id)->get(['id', 'mime', 'size', 'created_at', 'expires_at', 'state', 'revoked_at'])->map(fn ($a) => [
                'id' => (int) $a->id, 'mime' => $a->mime, 'size' => (int) $a->size, 'created_at' => $a->created_at, 'expires_at' => $a->expires_at,
                'availability_state' => $a->state === 'clean' ? ($a->revoked_at ? 'revoked' : ($a->expires_at <= now('UTC') ? 'expired' : 'available')) : $a->state,
            ])->all(),
            'service_clock' => app(SceneIntakeClockService::class)->customerDto($id),
        ];
    }

    public function summary(object $r): array
    {
        return ['id' => (int) $r->id, 'request_no' => $r->request_no, 'state' => $r->state,
            'revision_no' => (int) $r->revision_no, 'row_version' => (int) $r->row_version,
            'scene_id' => $r->scene_id, 'created_at' => $r->created_at, 'updated_at' => $r->updated_at];
    }

    private function validate(array $input): array
    {
        return Validator::make($input, [
            'scene_id' => 'nullable|integer|min:1|max:4294967295', 'scene_revision_id' => 'nullable|integer|min:1',
            'category' => 'nullable|string|max:40', 'original_text' => 'required|string|max:20000',
            'facts' => 'present|array|max:30', 'source' => 'required|in:home,scene,robot,ai,ticket,legacy_custom',
            'consent_version' => 'required|in:scene-contact-v1',
            'contact' => 'required|array:name,phone,company,wechat',
            'contact.name' => 'required|string|max:100', 'contact.phone' => 'required|string|regex:/^\+?[0-9 -]{7,25}$/',
            'contact.company' => 'nullable|string|max:255', 'contact.wechat' => 'nullable|string|max:100',
            'ai_snapshot' => 'sometimes|array:version,original_text,suggestions,confirmed_keys,rejected_keys',
            'ai_snapshot.version' => 'required_with:ai_snapshot|in:scene-ai-draft-v1', 'ai_snapshot.original_text' => 'required_with:ai_snapshot|string|max:20000',
            'ai_snapshot.suggestions' => 'required_with:ai_snapshot|array|max:30', 'ai_snapshot.confirmed_keys' => 'present_with:ai_snapshot|array|max:30',
            'ai_snapshot.rejected_keys' => 'sometimes|array|max:30', 'ai_snapshot.rejected_keys.*' => 'required|string|distinct|max:80',
            'ai_snapshot.confirmed_keys.*' => 'required|string|distinct|max:80',
        ])->validate();
    }

    private function aiSnapshot(array $snapshot, array $schema, array $facts): array
    {
        $suggestions = $this->schemas->validate($snapshot['suggestions'], $schema);
        $rejected = $snapshot['rejected_keys'] ?? [];
        $confirmed = $snapshot['confirmed_keys'] ?? [];
        foreach ($suggestions as $key => $value) {
            if ($value !== null && ($facts[$key] ?? null) === $value && ! in_array($key, $confirmed, true)) {
                throw new SceneWorkflowException('SCENE_AI_CONFIRMATION_INVALID', '请先确认或修改建议值。');
            }
        }
        if (array_intersect($confirmed, $rejected) || array_diff([...$confirmed, ...$rejected], array_keys($suggestions))
            || array_filter($confirmed, fn ($key) => ! isset($facts[$key]) || $facts[$key] !== $suggestions[$key])) {
            throw new SceneWorkflowException('SCENE_AI_CONFIRMATION_INVALID', '确认项必须来自当前待确认草稿。');
        }

        return ['version' => $snapshot['version'], 'original_text' => $snapshot['original_text'], 'suggestions' => $suggestions,
            'confirmed_keys' => $confirmed, 'rejected_keys' => $rejected, 'trust' => 'customer_confirmed_input_only_not_task_evidence'];
    }

    private function writeRevision(int $id, int $no, string $text, array $facts, array $schema, ?array $sourceSnapshot = null): void
    {
        DB::table('scene_request_revisions')->insert(['request_id' => $id, 'revision_no' => $no,
            'original_text' => $text, 'facts' => SceneWorkflow::json($facts), 'schema_snapshot' => SceneWorkflow::json($schema),
            'input_hash' => SceneWorkflow::hash([$text, $facts, $schema]), 'source_snapshot' => $sourceSnapshot ? SceneWorkflow::json($sourceSnapshot) : null, 'created_at' => now('UTC')]);
    }

    private function activity(int $id, string $kind, string $actorType, ?int $actorId, ?string $note, string $visibility, mixed $occurred = null): void
    {
        DB::table('scene_activities')->insert(['request_id' => $id, 'kind' => $kind, 'actor_type' => $actorType,
            'actor_id' => $actorId, 'note' => $note, 'visibility' => $visibility, 'occurred_at' => $occurred ?? now('UTC'), 'created_at' => now('UTC')]);
    }
}
