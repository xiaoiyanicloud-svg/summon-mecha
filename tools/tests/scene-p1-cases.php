<?php

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Scenes\SceneAiDraftService;
use Webkul\Shop\Services\Scenes\SceneReservationService;
use Webkul\Shop\Services\Scenes\SceneSupplyResponse;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

test('P1 A6 原文、分日例外、追问和显式确认；拒绝建议不写入事实', fn () => sceneSandbox(function () use ($owner, $requests) {
    $ai = app(SceneAiDraftService::class);
    $draft = $ai->build('2027 年 1 月 15 日上午 10 点，上海室内展会，100 人，2 台，预算 8000 元', ['category' => 'enterprise'], 1);
    $values = array_column($draft['suggested_fields'], 'value', 'key');
    same([], $draft['facts']);
    same(['上海', '2027-01-15T10:00:00+08:00', true, 100, 2, 8000, null],
        array_map(fn ($k) => $values[$k], ['city', 'starts_at', 'indoor', 'audience', 'quantity', 'budget_yuan', 'ends_at']));
    same(true, isset($draft['questions']['ends_at']));
    $text = "上海展会两天，预算八千\n第二天改成两台";
    $next = $ai->build($text, [], 1);
    $values = array_filter(array_column($next['suggested_fields'], 'value', 'key'), fn ($v) => $v !== null);
    foreach (['预算8万元' => 80000, '预算十二万元' => 120000] as $budget => $expected) {
        same($expected, array_column($ai->build($budget, [], 1)['suggested_fields'], 'value', 'key')['budget_yuan']);
    }
    same(2, $values['duration_days']);
    same(8000, $values['budget_yuan']);
    same('第2天2台', $values['daily_quantities']);
    same(false, isset($values['quantity']));
    same(['starts_at', 'ends_at', 'sessions', 'own_device', 'acceptor'], array_keys($next['questions']));
    $data = requestPayload($text);
    unset($data['scene_id'], $data['scene_revision_id']);
    $data['source'] = 'ai';
    $data['facts'] = ['city' => '上海', 'budget_yuan' => 8000];
    $data['ai_snapshot'] = ['original_text' => $text, 'version' => $draft['version'], 'suggestions' => $values,
        'confirmed_keys' => ['city'], 'rejected_keys' => ['budget_yuan']];
    error('SCENE_AI_CONFIRMATION_INVALID', fn () => $requests->create($owner, 'p1-draft-00000001', $data));
    $data['facts']['budget_yuan'] = 7500;
    $r = $requests->create($owner, 'p1-draft-00000002', $data);
    $detail = $requests->detail($owner, $r['id']);
    same($data['facts'], $detail['facts']);
    same($text, $detail['source_snapshot']['original_text']);
    same(['budget_yuan'], $detail['source_snapshot']['rejected_keys']);
    same('not_committed', $detail['service_clock']['status']);
    same(true, str_contains($detail['next_step'], '人工分派'));
    same('open', DB::table('scene_operation_todos')->where('dedupe_key', 'calendar:'.$r['id'])->value('state'));
    $requests->supplement($owner, $r['id'], 1, 'p1-supplement-0001', ['original_text' => '补充指定技能和机型',
        'facts' => $detail['facts'] + ['skill_product_id' => 12, 'skill_version_id' => 4, 'target_model' => 'G1 EDU']]);
    $revised = $requests->detail($owner, $r['id']);
    same('G1 EDU', $revised['facts']['target_model']);
    same('上海', $revised['facts']['city']);
    same(2, DB::table('scene_request_revisions')->where('request_id', $r['id'])->count());
}));

test('P1 未分派、拒绝、缺依据、错档期和自带设备回执；客户不可读成本或内部失单原因', fn () => sceneSandbox(function () use ($requests, $owner) {
    $input = requestPayload();
    $input['facts']['own_device'] = true;
    $r = $requests->create($owner, 'p1-own-0000000001', $input);
    $id = $r['id'];
    $data = ['candidate' => '隔离受邀开发者', 'decision' => 'declined', 'role' => 'developer', 'mode' => 'own',
        'reason' => '固件待适配', 'alternative' => '替代定制', 'cost_minor' => 654321];
    error('SCENE_ASSIGN_FIRST', fn () => $requests->operate($id, 1, 'supply', $data, 1));
    $requests->operate($id, 1, 'assign', ['assignee_id' => 1], 2);
    $requests->operate($id, 2, 'supply', $data, 1);
    $detail = $requests->detail($owner, $id);
    same(true, str_contains($detail['next_step'], '替代'));
    $pending = fn () => DB::table('scene_operation_todos')->where('request_id', $id)->where('kind', 'supply_follow_up')->where('state', 'open')->count();
    same(1, $pending());
    same(false, str_contains(json_encode($detail), '654321'));
    $service = app(SceneSupplyResponse::class);
    $request = DB::table('scene_requests')->find($id);
    $data['decision'] = 'accepted';
    $requests->operate($id, 3, 'supply', $data, 1);
    same('pending', $service->current($request)['decision']);
    error('SCENE_SUPPLY_PENDING', fn () => $service->requireAccepted($request));
    $data += ['model' => 'G1', 'firmware' => '1.2', 'interface' => '原生接口', 'skill' => '定制',
        'basis' => '隔离测试回执', 'available_from' => '2026-10-30', 'available_until' => '2026-10-31'];
    $requests->operate($id, 4, 'supply', $data, 1);
    same(['schedule'], $service->current($request)['missing']);
    $data['available_until'] = '2026-11-01';
    $requests->operate($id, 5, 'supply', $data, 1);
    $service->requireAccepted($request);
    same(0, $pending());
    $requests->operate($id, 6, 'close', ['note' => '内部失单原因'], 1);
    same('内部失单原因', DB::table('scene_activities')->where('request_id', $id)->where('kind', 'close')->value('note'));
    same(false, str_contains(SceneWorkflow::json($requests->detail($owner, $id)), '内部失单原因'));
}));

test('P1 档案缺失、普通租赁逾期未归、维修、解除后真实预留及需求改版释放', fn () => sceneSandbox(function () use ($owner, $requests, $requestId, $quoteId, $facts, $supply, $proposals) {
    $r = verifiedResourceFixture($supply, ['resource_no' => 'TEST-P1-ROBOT', 'kind' => 'robot', 'product_id' => 11,
        'binding_id' => 10, 'external_reference' => '独立夹具', 'city' => '上海', 'timezone' => 'Asia/Shanghai', 'verification_expires_at' => '2026-12-31 00:00:00'], 2);
    $hold = fn () => app(SceneReservationService::class)->hold($quoteId, ['resource_ids' => [$r['id']]], 'p1-reserve-000001', 1, 1);
    DB::table('device_binding')->where('id', 10)->update(['sn' => null]);
    error('SCENE_ASSET_MANUAL', $hold);
    DB::table('device_binding')->where('id', 10)->update(['sn' => 'P1-ROBOT-10']);
    DB::table('device_binding')->where('id', 10)->update(['sn' => 'P1-OTHER']);
    error('SCENE_SUPPLY_ASSET_CHANGED', $hold);
    DB::table('device_binding')->where('id', 10)->update(['sn' => 'P1-ROBOT-10']);
    $device = DB::table('merchant_order_devices')->insertGetId(['occupied_serial' => 'P1-ROBOT-10']);
    error('SCENE_ASSET_OCCUPIED', $hold);
    DB::table('merchant_order_devices')->where('id', $device)->update(['maintenance_ticket_id' => 9, 'binding_id' => 10]);
    error('SCENE_ASSET_OCCUPIED', $hold);
    DB::table('merchant_order_devices')->where('id', $device)->update(['occupied_serial' => null]);
    $held = $hold();
    same('held', $held['state']);
    foreach (['starts_at' => '2026-11-01T11:00:00+08:00', 'target_model' => '另一机型', 'task_goal' => '改任务'] as $field => $value) {
        sceneSandbox(function () use ($field, $value, $requests, $owner, $requestId, $quoteId, $facts, $proposals, $held) {
            $row = DB::table('scene_requests')->find($requestId);
            $requests->supplement($owner, $requestId, $row->row_version, 'p1-supplement-'.$field,
                ['original_text' => '修订'.$field, 'facts' => [$field => $value] + $facts]);
            same('released', DB::table('scene_reservations')->where('hold_group', $held['hold_group'])->value('state'));
            $quote = DB::table('scene_quotes')->find($quoteId);
            same('voided', $quote->state);
            $updated = DB::table('scene_requests')->find($requestId);
            same(null, app(SceneSupplyResponse::class)->current($updated));
            error('SCENE_SUPPLY_PENDING', fn () => $proposals->assertUsable($quote, $updated, 1));
        });
    }
}));

test('P1 分日峰值、回执编号和报价台数须一致，模糊数量转人工', function () {
    $service = app(SceneSupplyResponse::class);
    $supply = ['mode' => 'rent', 'device' => 'A01，B02'];
    $facts = ['duration_days' => 2, 'quantity' => 1, 'daily_quantities' => '第2天2台'];
    $service->checkQuantities($facts, $supply, 2);
    error('SCENE_SUPPLY_QUANTITY', fn () => $service->checkQuantities($facts, $supply, 1));
    error('SCENE_DAILY_PLAN_PENDING', fn () => $service->checkQuantities(['daily_quantities' => '第3天2台'] + $facts, $supply, 2));
});

test('P1 租赁承接核对机身档案和目标机型，错配停在待确认', fn () => sceneSandbox(function () use ($owner, $requests) {
    $payload = requestPayload();
    $payload['facts']['target_model'] = 'OTHER-MODEL';
    $r = $requests->create($owner, 'p1-model-mismatch-01', $payload);
    sceneReceiptFixture($r['id']);
    $response = app(SceneSupplyResponse::class)->current(DB::table('scene_requests')->find($r['id']));
    same('pending', $response['decision']);
    same(['target_model'], $response['missing']);
}));
