<?php

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Webkul\Shop\Http\Controllers\API\SkillController;
use Webkul\Shop\Models\DeveloperProfile;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Services\Developer\DeveloperSkillService;
use Webkul\Shop\Services\Scenes\SceneAssetGuard;
use Webkul\Shop\Services\Scenes\SceneFinancialMetrics;
use Webkul\Shop\Services\Scenes\SceneOperationsService;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneProjectService;
use Webkul\Shop\Services\Scenes\SceneQualificationService;
use Webkul\Shop\Services\Scenes\SceneReservationService;
use Webkul\Shop\Services\Scenes\SceneSkuService;
use Webkul\Shop\Services\Scenes\SceneSupplyResponse;
use Webkul\Shop\Services\Scenes\SceneWorkflow;
use Webkul\Shop\Services\SkillDelivery\AfterSaleService;
use Webkul\Shop\Services\SkillDelivery\SkillAcceptance;
use Webkul\Shop\Services\SkillDelivery\SkillEvidenceReview;

// 公共初始化的演示需求不属于本次漏斗样本。
DB::table('scene_requests')->update(['is_test' => true]);

function jointLead(int $customer, string $serials, string $day = '01'): array
{
    global $requests;
    $own = $serials === '';
    $input = requestPayload('上海展会中文讲解，按审定脚本迎宾并完成现场问答');
    $input['facts']['own_device'] = $own;
    $input['facts']['quantity'] = $own ? 1 : count(explode(',', $serials));
    $input['facts']['starts_at'] = "2026-11-{$day}T10:00:00+08:00";
    $input['facts']['ends_at'] = "2026-11-{$day}T18:00:00+08:00";
    $owner = new ScenePrincipal($customer, null);
    $r = $requests->create($owner, sc3Key(), $input);
    $id = $r['id'];
    $requests->operate($id, $r['row_version'], 'assign', ['assignee_id' => 1], 2);
    Carbon::setTestNow(now('UTC')->addMinutes(5));
    $requests->operate($id, $r['row_version'] + 1, 'contact', ['channel' => 'phone', 'note' => '隔离演练，核对场地脚本与档期',
        'occurred_at' => now('UTC')->toIso8601String()], 1);
    $service = $own
        ? ['mode' => 'own', 'role' => 'developer', 'candidate' => '开发方 QA7', 'model' => 'isolated-test-model',
            'firmware' => '1.0', 'interface' => 'manual SDK 1.0', 'skill' => '现有展会讲解包']
        : ['mode' => 'rent', 'role' => 'merchant', 'candidate' => '上海隔离供应商', 'device' => $serials,
            'staff' => 'SC3-OPERATOR', 'transport' => '专车', 'rehearsal' => '开场前', 'backup' => '人工接替'];
    $requests->operate($id, $r['row_version'] + 2, 'supply', $service + ['decision' => 'accepted',
        'reason' => '已复核供应范围、档期和本次台数，按当次清单重报', 'basis' => '隔离承接确认',
        'cost_minor' => $own ? 50 : 5500, 'available_from' => '2026-10-01', 'available_until' => '2026-12-31'], 1);
    $row = DB::table('scene_requests')->find($id);
    same('accepted', app(SceneSupplyResponse::class)->current($row)['decision']);
    same($own, $requests->detail($owner, $id)['facts']['own_device']);
    error('SCENE_OBJECT_NOT_FOUND', fn () => $requests->detail(new ScenePrincipal(3 - $customer, null), $id));

    return (array) $row;
}

function jointPrice(string $code, string $name, string $charge, int $amount): int
{
    global $supply;
    $sku = DB::table('products')->insertGetId(['type' => 'virtual', 'sku' => $code, 'manage_stock' => false]);
    DB::table('product_flat')->insert(['product_id' => $sku, 'channel' => 'default', 'status' => 1, 'visible_individually' => 1]);
    DB::table('product_channels')->insert(['product_id' => $sku, 'channel_id' => 1]);
    $p = $supply->price(['code' => $code, 'name' => $name, 'kind' => 'service', 'unit' => 'project', 'currency' => 'CNY',
        'unit_minor' => $amount, 'tax_bps' => 0, 'charge_type' => $charge, 'valid_from' => '2026-10-01 00:00:00', 'valid_until' => '2026-12-31 00:00:00'], 1);
    $skuService = app(SceneSkuService::class);
    $m = $skuService->register(['price_item_id' => $p['id'], 'channel_id' => 1, 'product_id' => $sku, 'mode' => 'service', 'reason' => '隔离独立费用映射'], 1);
    $skuService->review($m['id'], 1, 'approve', 2);

    return $p['id'];
}

function jointMoney(int $pid, int $proof, string $kind, int $amount, int $deposit = 0): void
{
    $service = app(SceneProjectService::class);
    $v = fn () => DB::table('scene_projects')->find($pid)->row_version;
    $data = ['kind' => $kind, 'deposit_minor' => $deposit, 'amount_minor' => $amount, 'reference' => sc3Key(), 'evidence_ids' => [$proof]];
    $receipt = $service->recordCommercial($pid, $v(), $data, 1);
    $data['reference'] = ' '.strtoupper($data['reference']).' ';
    error('SCENE_COMMERCIAL_REFERENCE_USED', fn () => $service->recordCommercial($pid, $v(), $data, 1));
    error('SCENE_COMMERCIAL_REVIEW_CONFLICT', fn () => $service->reviewCommercial($pid, $receipt['id'], $v(), 1));
    $service->reviewCommercial($pid, $receipt['id'], $v(), 2);
}

function jointPay(array $f): array
{
    $result = sc3Convert($f);
    $q = DB::table('scene_quotes')->find($f['id']);
    same(0, DB::table('skill_entitlements')->count());
    $amount = $q->total_minor + $q->deposit_minor;
    $orders = DB::table('orders')->whereIn('id', array_filter([$result['order_id'], $result['skill_order_id'] ?? null]))->get();
    same($amount, (int) round($orders->sum('grand_total') * 100));
    jointMoney($result['project_id'], $f['proof'], 'payment_receipt', $amount);
    same('offline_verified', DB::table('scene_projects')->find($result['project_id'])->payment_state);

    return $result;
}

function jointTasks(array $f, int $pid, bool $rectify): void
{
    $s = app(SceneProjectService::class);
    $tasks = DB::table('scene_project_tasks')->where('project_id', $pid)->orderBy('id')->get();
    same(['dispatch', 'transport', 'setup', 'rehearsal', 'service'], $tasks->pluck('task_key')->all());
    Carbon::setTestNow(Carbon::parse('2026-11-01T18:00:00+08:00'));
    foreach ($tasks as $i => $task) {
        $s->completeTask($pid, $task->id, $task->row_version, ['checks' => SceneWorkflow::unpack($task->checklist),
            'evidence_ids' => [$f['proof']], 'occurred_at' => sprintf('2026-11-01T%02d:00:00+08:00', 7 + $i)], 1);
    }
    $version = fn () => DB::table('scene_projects')->find($pid)->row_version;
    same('awaiting_acceptance', $s->detail($f['owner'], $pid)['state']);
    foreach ($rectify ? ['fail', 'pass'] : ['pass'] as $result) {
        $r = $s->acceptance($f['owner'], $pid, $version(), sc3Key(), ['items' => [['key' => 'greeting', 'result' => $result,
            'note' => $result === 'fail' ? '未按核准顺序讲解，要求整改' : '逐项核对脚本通过', 'evidence_ids' => [$f['proof']]]]]);
        same($result === 'fail' ? 'rectification' : 'accepted', $r['state']);
    }
}

function jointTrace(array $f, array $result, int $refund): array
{
    $p = DB::table('scene_projects')->find($result['project_id']);
    $q = DB::table('scene_quotes')->find($p->quote_id);
    $r = DB::table('scene_requests')->find($p->request_id);
    $money = app(SceneFinancialMetrics::class)->summarize([$q->id], [$p]);
    same($refund, $money['total_refund_receipt_minor']);
    same($refund, $money['total_refund_due_minor']);
    same(0, $money['duplicate_receipt_records']);
    same(false, $money['requires_reconciliation']);
    same('accepted', $p->state);
    same('converted', $r->state);
    same(1, DB::table('scene_quote_commercial')->where('quote_id', $q->id)->where('state', 'approved')->count());
    $contact = DB::table('scene_activities')->where('request_id', $r->id)->where('kind', 'contact')->value('occurred_at');
    same(300, strtotime($contact) - strtotime($r->created_at));

    $metrics = app(SceneOperationsService::class)->metrics();
    same(1, $metrics['funnel']['total_requests']);
    foreach (['contacted_requests','quoted_requests','paid_requests','accepted_requests'] as $stage) {
        same(1, $metrics['funnel'][$stage]);
    }
    same(5, $metrics['delivery']['completed_tasks']);
    same($money, $metrics['financial']);
    same($refund === 5000 ? 0 : 2, $metrics['tickets']['resolved_tickets']);
    same($refund === 5000 ? 1 : 0, $metrics['quality']['first_pass_acceptance_count']);

    $account = app(SceneFinancialMetrics::class)->projectAccount($p);
    same(0, $account['quote_line_delta_minor']);
    same(0, $account['quote_order_delta_minor']);
    same((int) $q->deposit_minor, $account['deposit_returned_minor']);
    same((bool) $p->open_dispute, $account['requires_review']);

    return ['project_account' => $account, 'metrics' => array_intersect_key($metrics, array_flip(['funnel','quality','tickets'])), 'request' => $r->request_no, 'request_id' => $r->id, 'assignee' => $r->assignee_id, 'contact' => $contact,
        'created' => $r->created_at, 'supply' => app(SceneSupplyResponse::class)->current($r),
        'quote' => [$q->quote_no, $q->version, $q->content_hash, $q->created_at], 'project' => $p->project_no,
        'order' => $result['order_id'], 'skill_order' => $result['skill_order_id'] ?? null, 'state' => $p->state,
        'tasks' => DB::table('scene_project_tasks')->where('project_id', $p->id)->get(['task_key','state','occurred_at']),
        'attempts' => DB::table('scene_acceptance_records')->where('project_id', $p->id)->get(['result','attempt','created_at']),
        'records' => DB::table('scene_commercial_records')->where('project_id', $p->id)->get(['kind','amount_minor','deposit_minor','recorded_by','reviewed_by','reviewed_at']),
        'funds' => $money, 'deposit_minor' => $q->deposit_minor, 'costs' => '待补'];
}

test('联合 A · 两台一人、逐台返库、损坏停排、押金及下一笔复用', fn () => sceneSandbox(function () {
    global $supply, $solutionId, $sc3Resource, $sc3Operator;
    Carbon::setTestNow(Carbon::parse('2026-10-20T00:00:00Z'));
    $lead = jointLeadPrepareRental();
    $deposit = jointPrice('deposit.qa', '可退押金', 'deposit', 5000);
    $components = SceneWorkflow::unpack(DB::table('scene_proposals')->find($solutionId)->components);
    $components[0]['quantity'] = $components[0]['max_quantity'] = 2;
    $f = sc3Quote(true, 2, revision: $lead['row'], options: ['supplied' => true, 'components' => $components,
        'candidates' => $lead['candidates'], 'resources' => [$sc3Resource, $lead['bad'], $sc3Operator],
        'items' => [['price_item_id' => 1, 'quantity' => 2, 'billing_units' => 1],
            ['price_item_id' => 2, 'quantity' => 1, 'billing_units' => 1], ['price_item_id' => $deposit, 'quantity' => 1, 'billing_units' => 1]]]);
    $result = jointPay($f);
    $pid = $result['project_id'];
    same(3, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'confirmed')->count());
    jointTasks($f, $pid, false);
    $s = app(SceneProjectService::class);
    $version = fn () => DB::table('scene_projects')->find($pid)->row_version;
    $input = ['parts_checked' => true, 'appearance_checked' => true, 'damage_dispute' => false, 'evidence_ids' => [$f['proof']],
        'occurred_at' => '2026-11-01T18:00:00+08:00'];
    $return = fn ($data) => $s->returnResources($pid, $version(), $data + $input, 1)['returned'];
    error('SCENE_RETURN_RESOURCE_INVALID', fn () => $return([]));
    error('SCENE_RETURN_RESOURCE_INVALID', fn () => $return(['resource_ids' => [$sc3Operator]]));
    // 从同一签收点分叉验证正常返库，回滚后再走故障分支。
    sceneSandbox(function () use ($return, $sc3Resource, $lead, $pid, $f) {
        same(true, $return(['resource_ids' => [$sc3Resource, $lead['bad']]]));
        $account = fn () => app(SceneFinancialMetrics::class)->projectAccount(DB::table('scene_projects')->find($pid));
        same(true, $account()['requires_review']);
        jointMoney($pid, $f['proof'], 'refund_due', 5000, 5000);
        same(true, $account()['requires_review']);
        jointMoney($pid, $f['proof'], 'refund_receipt', 5000, 5000);
        same(false, $account()['requires_review']);
        $GLOBALS['joint']['clean_return_control'] = $account();
    });
    same(false, $return(['resource_ids' => [$sc3Resource]]));
    $partial = $s->detail($f['owner'], $pid);
    same(false, $partial['returned']);
    same(1, count(array_filter(array_column($partial['resources'], 'returned_at'))));
    error('SCENE_RETURN_RESOURCE_INVALID', fn () => $return(['resource_ids' => [$sc3Resource]]));
    Carbon::setTestNow(Carbon::parse('2026-11-01T20:00:00+08:00'));
    app(SceneAssetGuard::class)->forShipment(10, 11);
    try {
        app(SceneAssetGuard::class)->forShipment(11, 11);
        throw new LogicException('晚归设备仍可出库');
    } catch (RuntimeException $e) {
        same(409, $e->getCode());
    }
    same(true, $return(['resource_ids' => [$lead['bad']], 'damage_dispute' => true, 'occurred_at' => '2026-11-01T19:55:00+08:00']));
    $p = DB::table('scene_projects')->find($pid);
    same(2, count(SceneWorkflow::unpack($p->snapshot)['return_records']));
    same(true, (bool) $p->open_dispute);
    same('ready', DB::table('scene_resources')->find($sc3Resource)->state);
    same('maintenance', DB::table('scene_resources')->find($lead['bad'])->state);
    $todo = DB::table('scene_operation_todos')->where('dedupe_key', 'return-risk:'.$pid.':'.$lead['bad'])->first();
    same(1, (int) $todo->assignee_id);
    $resource = DB::table('scene_resources')->find($lead['bad']);
    $restore = fn () => app(Webkul\Shop\Services\Scenes\SceneResourceService::class)->verify($resource->id, $resource->row_version,
        ['verification_reference' => '隔离复核维修交接', 'verification_expires_at' => '2026-12-31 00:00:00',
            'availability' => [['starts_at' => '2026-11-02T00:00:00+08:00', 'ends_at' => '2026-12-30T23:59:59+08:00']],
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0], 1);
    error('SCENE_RESOURCE_COMMITTED', $restore);
    app(SceneOperationsService::class)->assignTodo($todo->id, $todo->row_version, 2, '升级给设备负责人，争议未消除不得重排', 1);
    same(2, DB::table('scene_operation_todos')->find($todo->id)->assignee_id);
    same(true, $s->detail($f['owner'], $pid)['resource_attention']);
    sceneSandbox(function () use ($todo, $restore, $lead) {
        app(SceneOperationsService::class)->resolveTodo($todo->id, $todo->row_version + 1, 'qa_repaired', '隔离维修完成，等待重新核验', 2);
        same('maintenance', DB::table('scene_resources')->find($lead['bad'])->state);
        $restore();
        same('ready', DB::table('scene_resources')->find($lead['bad'])->state);
    });
    jointMoney($pid, $f['proof'], 'refund_due', 5000, 5000);
    foreach (['refund_due' => 1, 'refund_receipt' => 0] as $kind => $part) {
        sceneSandbox(function () use ($pid, $f, $kind, $part) {
            error('SCENE_REFUND_LIMIT', fn () => jointMoney($pid, $f['proof'], $kind, 1, $part));
        });
    }
    same(0, DB::table('scene_commercial_records')->where('kind', 'refund_receipt')->count());
    jointMoney($pid, $f['proof'], 'refund_receipt', 5000, 5000);
    $GLOBALS['joint']['rental'] = jointTrace($f, $result, 5000) + ['returns' => DB::table('scene_reservations')->where('quote_id', $f['id'])->get(['resource_id','returned_at','state']), 'todo' => DB::table('scene_operation_todos')->where('id', $todo->id)->first(['id','dedupe_key','kind','state','assignee_id','row_version']),
        'escalation' => DB::table('scene_activities')->where('request_id', $p->request_id)->orderByDesc('id')->first(['kind','note','actor_id'])];
    jointReuse($lead);
}));

function jointLeadPrepareRental(): array
{
    global $supply;
    DB::table('device_binding')->insert(['id' => 11, 'bind_status' => 'bound', 'owner_customer_id' => 1,
        'sn' => 'P1-ROBOT-11', 'did' => 'QA-11', 'model_id' => 1, 'meta' => '{}']);
    $bad = verifiedResourceFixture($supply, ['resource_no' => 'QA-11', 'kind' => 'robot', 'product_id' => 11, 'binding_id' => 11,
        'external_reference' => '展会第二台设备', 'city' => '上海', 'timezone' => 'Asia/Shanghai', 'verification_expires_at' => '2026-12-31 00:00:00'], 2)['id'];
    $candidates = [];
    foreach ([10,11] as $id) {
        $ev = $supply->evidence(['product_id' => 11, 'binding_id' => $id, 'capability' => 'greeting', 'level' => 'L1',
            'scope' => '上海展会中文讲解，仅内部排期复核', 'source_reference' => 'QA-EXPO-'.$id, 'artifact_hash' => hash('sha256', 'QA-EXPO-'.$id),
            'verified_at' => '2026-10-19 00:00:00', 'expires_at' => '2026-12-31 00:00:00',
            'constraints' => ['categories' => ['enterprise'], 'min_clearance_mm' => 1000, 'max_floors' => 1]], 1);
        $supply->reviewEvidence($ev['id'], ['source_verified' => true, 'reason' => '复核内部使用依据'], 2);
        $candidates[] = ['product_id' => 11, 'binding_id' => $id, 'capability' => 'greeting', 'evidence_id' => $ev['id']];
    }

    return compact('bad', 'candidates') + ['row' => jointLead(2, 'P1-ROBOT-10,P1-ROBOT-11')];
}

function jointReuse(array $lead): void
{
    global $sc3Resource, $sc3Operator;
    $row = jointLead(1, 'P1-ROBOT-10', '08');
    $candidate = $lead['candidates'][0];
    $f = sc3Quote(true, 1, commercial: false, hold: false, revision: $row, options: ['supplied' => true,
        'candidates' => [$candidate], 'expires' => '2026-11-05 00:00:00', 'deadline' => '2026-11-07T18:00:00+08:00']);
    $hold = fn ($id) => app(SceneReservationService::class)->hold($f['id'], ['resource_ids' => [$id, $sc3Operator]], sc3Key(), 2, 1);
    error('SCENE_RESOURCE_UNAVAILABLE', fn () => $hold($lead['bad']));
    same(0, DB::table('scene_reservations')->where('quote_id', $f['id'])->count());
    $hold($sc3Resource);
    same(2, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'held')->count());
    $metrics = app(SceneOperationsService::class)->metrics();
    same(2, $metrics['funnel']['contacted_requests']);
    same(2, $metrics['funnel']['quoted_requests']);
    same(1, $metrics['funnel']['paid_requests']);
    same(2, $metrics['resources']['active_reservations']);
    $q = DB::table('scene_quotes')->find($f['id']);
    $e = DB::table('scene_evidence')->find($candidate['evidence_id']);
    Carbon::setTestNow(Carbon::parse($e->expires_at, 'UTC'));
    error('SCENE_QUALIFICATION_CHANGED', fn () => app(SceneQualificationService::class)->assertEvidence(
        $e, DB::table('device_binding')->find(10), $candidate, true));
    same(0, app(SceneOperationsService::class)->metrics()['resources']['active_reservations']);
    $GLOBALS['joint']['reuse'] = ['funnel' => $metrics['funnel'], 'request' => $row['request_no'], 'quote' => $q->quote_no, 'total_minor' => $q->total_minor,
        'evidence' => $e->id, 'scope' => $e->scope, 'expires' => $e->expires_at, 'blocked' => ['SCENE_RESOURCE_UNAVAILABLE','SCENE_QUALIFICATION_CHANGED'],
        'new_quantity' => 1, 'reason' => '次周改一台，另台损坏停排，按新工期及人员复核；仅预留未成交',
        'simulated_minutes' => ['first_review' => 30, 'reuse_review' => 10, 'saved' => 20], 'measured_minutes' => null];
}

test('联合 B · 客户自有设备、开发者材料与独立审核、人工交付、整改复验及售后', fn () => sceneSandbox(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-20T00:00:00Z'));
    $row = jointLead(1, '');
    $skill = sc3SkillFixture(false);
    $input = $skill['input'];
    $version = $input['version_id'];
    DB::table('skill_versions')->where('id', $version)->update(['seller_id' => 7]);
    foreach (['devices_id','bound_at'] as $column) {
        if (! Schema::hasColumn('device_binding', $column)) {
            Schema::table('device_binding', fn ($t) => $t->string($column)->nullable());
        }
    }
    DB::table('device_binding')->where('id', 10)->update(['devices_id' => $input['device_id'], 'bound_at' => '2026-10-19 00:00:00']);
    DB::table('devices')->where('id', $input['device_id'])->update(['bind_status' => 'bound', 'sn' => 'P1-ROBOT-10']);
    $seller = new DeveloperProfile;
    $seller->seller_id = 7;
    $submitted = app(DeveloperSkillService::class)->recordCompatibilityEvidence($seller, $version,
        ['model_code' => 'isolated-test-model', 'asset_id' => $input['asset_id'], 'device_did' => 'TEST-SCENE-DID',
            'firmware_version' => '1.0', 'sdk_version' => '1.0', 'source' => 'device', 'evidence_type' => 'install', 'result' => 'match',
            'request_no' => $row['request_no'], 'steps' => '核对包指纹、安装、按脚本讲解', 'limits' => '仅隔离模拟，不证明硬件']);
    same(true, $submitted['ok']);
    $e = $submitted['evidence'];
    $check = fn () => app(SceneQualificationService::class)->skillSnapshot($input, DB::table('device_binding')->find(10));
    error('SCENE_SKILL_QUALIFICATION_INVALID', $check);
    $review = ['task_no' => 'QA-EXPO-OWN', 'scope' => '限本需求与当前环境', 'reference' => '隔离演练资料',
        'expires_at' => '2026-12-30 00:00:00', 'independent_install' => true];
    $approve = fn ($allowed) => app(SkillEvidenceReview::class)->approve($e->id, 2, $review + ['distribution_confirmed' => $allowed]);
    try {
        $approve(false);
        throw new LogicException('缺分发权仍通过');
    } catch (ValidationException $err) {
        same(true, isset($err->errors()['distribution_confirmed']));
    }
    $approve(true);
    $verified = $check();
    same('verified_match', $verified['compatibility_status']);
    $price = jointPrice('onsite.qa', '现场配置服务', 'fee', 2000);
    config(['scenes.commercial_policy' => ['version' => 'qa-own-v1', 'required_price_codes' => ['onsite.qa', 'skill.sc3']]]);
    $f = sc3Quote(hold: false, withSkill: true, revision: $row, options: ['supplied' => true, 'skill' => $skill,
        'items' => [['price_item_id' => $price, 'quantity' => 1, 'billing_units' => 1]], 'dependencies' => ['setup'],
        'components' => [['key' => 'setup', 'label' => '现场配置', 'kind' => 'service', 'price_code' => 'onsite.qa',
            'quantity' => 1, 'min_quantity' => 1, 'max_quantity' => 1, 'required' => true, 'selected' => true, 'dependencies' => []]]]);
    same(0, DB::table('scene_reservations')->where('quote_id', $f['id'])->count());
    $result = jointPay($f);
    $pid = $result['project_id'];
    DB::transaction(fn () => app(Webkul\Shop\Services\Scenes\SceneSkillFulfillmentService::class)->fulfill($pid));
    $ent = SkillEntitlement::where('order_id', $result['skill_order_id'])->sole();
    jointDeliver($ent, $skill, $check);
    jointTasks($f, $pid, true);
    jointSupport($f, $result, $ent);
    Carbon::setTestNow(Carbon::parse($review['expires_at'], 'UTC'));
    error('SCENE_SKILL_QUALIFICATION_INVALID', $check);
}));

function jointDeliver(SkillEntitlement $ent, array $skill, callable $check): void
{
    foreach (['2026_10_13_000003_create_deploy_and_audit_tables','2026_10_16_000002_add_channel_to_install_record'] as $file) {
        (require app()->basePath('packages/Webkul/Shop/src/Database/Migrations/'.$file.'.php'))->up();
    }
    if (! Request::hasMacro('validate')) {
        Request::macro('validate', function (array $rules) {
            return Illuminate\Support\Facades\Validator::make($this->all(), $rules)->validate();
        });
    }
    $request = Request::create('/qa/skill', 'POST', ['device_id' => $skill['input']['device_id']]);
    app()->instance('request', $request);
    $api = app(SkillController::class);
    $id = $ent->id;
    $GLOBALS['sc3AuthenticatedCustomer'] = 2;
    same(404, $api->bindDevice($request, $id)->getStatusCode());
    $GLOBALS['sc3AuthenticatedCustomer'] = 1;
    $bind = $api->bindDevice($request, $id);
    same(200, $bind->getStatusCode());
    same('granted', $ent->refresh()->status);
    $asset = $skill['input']['asset_id'];
    $download = $api->download($id, $asset);
    same(200, $download->getStatusCode());
    ob_start();
    $download->sendContent();
    $bytes = ob_get_clean();
    same(hash_file('sha256', $skill['path']), hash('sha256', $bytes));
    same(200, $api->confirmInstall($id)->getStatusCode());
    same('user_reported', $ent->refresh()->meta['installed_by']);
    same('active', $ent->status);
    $accept = app(SkillAcceptance::class);
    $accept->assign($ent->skill_version_id, 2, ['entitlement_id' => $id, 'criteria' => '按核准展会讲解脚本顺序完成迎宾']);
    $report = fn ($rev, $result) => $api->acceptance(Request::create('/qa/acceptance', 'POST', ['revision' => $rev,
        'items' => [['result' => $result, 'evidence' => $rev ? '重新核对现场脚本顺序' : '脚本次序不符，需整改']]]), $id, $accept);
    same(200, $report(0, 'rectify')->getStatusCode());
    foreach (['package','device'] as $fault) {
        if ($fault === 'package') {
            file_put_contents($skill['path'], 'QA REPLACEMENT');
        } else {
            DB::table('device_binding')->where('id', 10)->update(['did' => 'QA-REPLACED']);
        }
        error('SCENE_SKILL_QUALIFICATION_INVALID', $check);
        try {
            $report(1, 'pass');
            throw new LogicException('变更后沿用了旧验收');
        } catch (ValidationException $e) {
            same(true, isset($e->errors()['acceptance']));
        }
        same('rectify', $ent->refresh()->meta['acceptance']['status']);
        file_put_contents($skill['path'], $bytes);
        DB::table('device_binding')->where('id', 10)->update(['did' => 'TEST-SCENE-DID']);
    }
    same(200, $report(1, 'pass')->getStatusCode());
    same('pass', $ent->refresh()->meta['acceptance']['status']);
    $e = DB::table('skill_compatibility_evidence')->where('skill_version_id', $ent->skill_version_id)->sole();
    $review = SceneWorkflow::unpack($e->independent_review);
    $GLOBALS['joint']['delivery'] = ['evidence_id' => $e->id, 'tester' => $e->verified_by, 'reviewer' => $review['admin_id'],
        'did' => $e->device_did, 'firmware' => $e->firmware_version, 'sdk' => $e->sdk_version, 'task_no' => $review['task_no'],
        'version' => $ent->skill_version_id, 'asset_id' => $asset, 'request_id' => $review['request_id'],
        'request_no' => SceneWorkflow::unpack($e->test_context)['request_no'], 'source' => $ent->meta['installed_by'], 'hash' => hash('sha256', $bytes),
        'entitlement' => $id, 'attempts' => $ent->meta['acceptance']['reports']];
}

function jointSupport(array $f, array $result, SkillEntitlement $ent): void
{
    $s = app(SceneProjectService::class);
    $pid = $result['project_id'];
    $version = fn () => DB::table('scene_projects')->find($pid)->row_version;
    sceneSandbox(function () use ($s, $f, $pid, $version, $ent) {
        $item = DB::table('order_items')->find($ent->order_item_id);
        $extra = SceneWorkflow::unpack($item->additional);
        $extra['scene']['sku_mapping_id'] = 999999;
        DB::table('order_items')->where('id', $item->id)->update(['additional' => SceneWorkflow::json($extra)]);
        error('SCENE_SKILL_ENTITLEMENT_INVALID', fn () => $s->customerAction($f['owner'], $pid, $version(), sc3Key(), 'after_sale',
            ['scope' => 'skill_fault', 'entitlement_id' => $ent->id, 'reason' => '篡改映射']));
    });
    $t = $s->customerAction($f['owner'], $pid, $version(), sc3Key(), 'after_sale', ['scope' => 'skill_fault',
        'entitlement_id' => $ent->id, 'reason' => '拒收后已调序复验，申请复核费用']);
    error('SCENE_SKILL_REFUND_REQUIRES_D10', fn () => $s->resolveTicket($t['id'], 1, '绕过审核', 2, 10));
    $s->resolveTicket($t['id'], 1, '已复验，费用转独立技能售后', 1);
    $d10 = app(AfterSaleService::class);
    $refund = $d10->apply(1, $ent->id, 'qa', '脚本整改后费用复核');
    same('reviewing', $refund['data']['status']);
    $case = Webkul\Shop\Models\AfterSale::where('entitlement_id', $ent->id)->sole();
    same(true, $d10->reject($case->id, 2, '技能复验已通过，现场服务延误另行协商')['ok']);
    same(0, Webkul\Shop\Models\RefundRequest::count());
    $ticket = $s->customerAction($f['owner'], $pid, $version(), sc3Key(), 'after_sale', ['scope' => 'platform_service', 'reason' => '现场服务延误']);
    $s->resolveTicket($ticket['id'], 1, '服务延误协商退还现场服务费 1 元', 1, 100);
    $due = DB::table('scene_commercial_records')->where('project_id', $pid)->where('kind', 'refund_due')->sole();
    $s->reviewCommercial($pid, $due->id, $version(), 2);
    jointMoney($pid, $f['proof'], 'refund_receipt', 100);
    same(2, count($s->detail($f['owner'], $pid)['tickets']));
    $GLOBALS['joint']['own'] = jointTrace($f, $result, 100) + ['skill_refund' => $case->refresh()->status,
        'tickets' => DB::table('scene_service_tickets')->where('project_id', $pid)->get(['scope','state','resolution','assignee_id'])];
}
