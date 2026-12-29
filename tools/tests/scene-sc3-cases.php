<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Webkul\Shop\Services\Scenes\SceneCommercialService;
use Webkul\Shop\Services\Scenes\SceneOrderConversionService;
use Webkul\Shop\Services\Scenes\SceneOrderWriter;
use Webkul\Shop\Services\Scenes\ScenePrincipal;
use Webkul\Shop\Services\Scenes\SceneReservationService;
use Webkul\Shop\Services\Scenes\SceneResourceService;
use Webkul\Shop\Services\Scenes\SceneSkuService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

function sc3Key(): string
{
    return 'sc3-'.bin2hex(random_bytes(12));
}

test('SC3 独立核验逐台资源与真实服务 SKU；来源与班次不默认完成', function () use ($supply) {
    DB::table('customers')->where('id', 1)->update(['email' => 'sc3-one@example.invalid']);
    DB::table('customers')->where('id', 2)->update(['email' => 'sc3-two@example.invalid']);
    DB::table('products')->where('id', 11)->update(['sku' => 'SC3-ROBOT', 'manage_stock' => true]);
    foreach ([101, 102, 103] as $id) {
        DB::table('products')->insert(['id' => $id, 'type' => 'virtual', 'sku' => 'SC3-SERVICE-'.$id, 'manage_stock' => false]);
        DB::table('product_flat')->insert(['product_id' => $id, 'channel' => 'default', 'status' => 1, 'visible_individually' => 1]);
        DB::table('product_channels')->insert(['product_id' => $id, 'channel_id' => 1]);
    }
    DB::table('categories')->insert(['id' => 2]);
    DB::table('category_translations')->insert(['category_id' => 2, 'slug' => 'skill']);
    $GLOBALS['sc3Resource'] = verifiedResourceFixture($supply, ['resource_no' => 'SC3-ROBOT', 'kind' => 'robot', 'product_id' => 11, 'binding_id' => 10, 'external_reference' => '独立设备核验报告', 'city' => '上海', 'timezone' => 'Asia/Shanghai', 'verification_expires_at' => '2026-12-31 00:00:00'], 2)['id'];
    $GLOBALS['sc3Operator'] = verifiedResourceFixture($supply, ['resource_no' => 'SC3-OPERATOR', 'kind' => 'operator', 'external_reference' => '隔离人员资质与排班', 'city' => '上海', 'timezone' => 'Asia/Shanghai', 'verification_expires_at' => '2026-12-31 00:00:00'], 2)['id'];
    $price = $supply->price(['code' => 'operator.test', 'name' => '人员', 'kind' => 'operator', 'unit' => 'shift', 'currency' => 'CNY', 'unit_minor' => 3001, 'tax_bps' => 600, 'charge_type' => 'fee', 'valid_from' => '2026-10-01 00:00:00', 'valid_until' => '2026-12-31 00:00:00'], 1);
    $GLOBALS['sc3OperatorPrice'] = $price['id'];
    foreach ([1 => 101, 2 => 102, $price['id'] => 103] as $priceId => $productId) {
        $m = app(SceneSkuService::class)->register(['price_item_id' => $priceId, 'channel_id' => 1, 'product_id' => $productId, 'mode' => 'service', 'reason' => '隔离服务费用真实 SKU 映射'], 1);
        error('SCENE_SELF_APPROVAL', fn () => app(SceneSkuService::class)->review($m['id'], 1, 'approve', 1));
        app(SceneSkuService::class)->review($m['id'], 1, 'approve', 2);
    }
    same('ready', DB::table('scene_resources')->find($GLOBALS['sc3Resource'])->state);
});

/** 全部经过需求→原件勘察→评估→独立批准 BOM→报价→接受→商务复核；不直接拼接 accepted 状态。 */
function sc3Quote(bool $operator = false, int $customer = 1, bool $commercial = true, bool $hold = true, bool $withSkill = false, ?array $revision = null, array $options = []): array
{
    global $facts, $requests, $supply, $proposals, $solutionId, $sceneTestFiles;
    $owner = new ScenePrincipal($customer, null);
    $r = $revision ?? $requests->create($owner, sc3Key(), requestPayload('SC3 隔离完整链路需求'));
    $currentFacts = $requests->detail($owner, $r['id'])['facts'];
    $source = DB::table('scene_attachments')->orderBy('id')->first();
    $storageKey = (string) Illuminate\Support\Str::uuid();
    $path = storage_path('app/private/scenes/'.$storageKey);
    copy(storage_path('app/private/scenes/'.$source->storage_key), $path);
    $sceneTestFiles[] = $path;
    $proof = DB::table('scene_attachments')->insertGetId(['request_id' => $r['id'], 'storage_key' => $storageKey, 'sha256' => $source->sha256, 'mime' => $source->mime, 'size' => $source->size, 'state' => 'clean', 'expires_at' => '2027-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
    $survey = app(Webkul\Shop\Services\Scenes\SceneSurveyService::class)->record($r['id'], $r['row_version'], ['facts' => $currentFacts, 'verified_keys' => array_keys($currentFacts), 'evidence_ids' => [$proof], 'occurred_at' => '2026-10-19T18:00:00+08:00', 'note' => 'SC3 隔离现场原件'], 1);
    $e = DB::table('scene_evidence')->orderBy('id')->first();
    $candidates = [['product_id' => 11, 'binding_id' => 10, 'capability' => 'greeting', 'evidence_id' => $e->id]];
    $candidates = $options['candidates'] ?? $candidates;
    $skill = $withSkill ? ($options['skill'] ?? sc3SkillFixture()) : null;
    if ($skill) {
        foreach (['greeting', 'script_skill'] as $capability) {
            $evidence = $supply->evidence(['product_id' => 11, 'binding_id' => 10, 'capability' => $capability, 'level' => 'L1', 'scope' => '隔离设备与技能脚本任务', 'source_reference' => sc3Key(), 'artifact_hash' => str_repeat('c', 64), 'verified_at' => '2026-10-19T00:00:00Z', 'expires_at' => '2026-12-31T00:00:00Z',
                'constraints' => ['categories' => ['enterprise'], 'min_clearance_mm' => 1000, 'max_floors' => 1]] + ($capability === 'script_skill' ? ['skill' => $skill['input']] : []), 1);
            $supply->reviewEvidence($evidence['id'], ['source_verified' => 1, 'reason' => '独立复核任务与指定技能产物'], 2);
            $candidates[$capability === 'greeting' ? 0 : 1] = ['product_id' => 11, 'binding_id' => 10, 'capability' => $capability, 'evidence_id' => $evidence['id']];
        }
    }
    $a = app(Webkul\Shop\Services\Scenes\SceneAssessmentService::class)->assess($r['id'], (int) DB::table('scene_requests')->find($r['id'])->row_version,
        ['survey_id' => $survey['id'], 'candidates' => $candidates], 1, 1);
    $original = DB::table('scene_proposals')->find($solutionId);
    $components = SceneWorkflow::unpack($original->components);
    $items = [['price_item_id' => 1, 'quantity' => 1, 'billing_units' => 1], ['price_item_id' => 2, 'quantity' => 1, 'billing_units' => 1]];
    $components = $options['components'] ?? $components;
    $items = $options['items'] ?? $items;
    if ($skill) {
        $components[] = ['key' => 'script', 'label' => '已核验技能', 'kind' => 'skill', 'product_id' => 12, 'skill_version_id' => $skill['input']['version_id'], 'price_code' => 'skill.sc3', 'quantity' => 1, 'min_quantity' => 1, 'max_quantity' => 1, 'required' => true, 'selected' => true, 'dependencies' => $options['dependencies'] ?? ['robot']];
        $price = $supply->price(['code' => 'skill.sc3', 'name' => '技能', 'kind' => 'skill', 'product_id' => 12, 'unit' => 'item', 'currency' => 'CNY', 'unit_minor' => 101, 'tax_bps' => 0, 'charge_type' => 'fee', 'valid_from' => '2026-10-01T00:00:00Z', 'valid_until' => '2026-12-31T00:00:00Z'], 1);
        $items[] = ['price_item_id' => $price['id'], 'quantity' => 1, 'billing_units' => 1];
        $mapping = app(SceneSkuService::class)->register(['price_item_id' => $price['id'], 'channel_id' => 1, 'product_id' => 12, 'mode' => 'skill', 'reason' => '原技能商品与正式版本一致'], 1);
        app(SceneSkuService::class)->review($mapping['id'], 1, 'approve', 2);
    }
    if ($operator) {
        $components[] = ['key' => 'operator', 'label' => '人员', 'kind' => 'operator', 'price_code' => 'operator.test', 'quantity' => 1, 'min_quantity' => 1, 'max_quantity' => 1, 'required' => true, 'selected' => true, 'dependencies' => ['robot']];
        $items[] = ['price_item_id' => $GLOBALS['sc3OperatorPrice'], 'quantity' => 1, 'billing_units' => 1];
    }
    $solution = app(Webkul\Shop\Services\Scenes\SceneSolutionService::class)->draft($r['id'], (int) DB::table('scene_requests')->find($r['id'])->row_version,
        ['assessment_id' => $a['id'], 'title' => 'SC3 完整履约方案', 'scope' => $original->scope, 'exclusions' => $original->exclusions,
            'components' => array_map(fn ($c) => array_diff_key($c, ['unit' => true]), $components), 'acceptance' => SceneWorkflow::unpack($original->acceptance)], 1, 1);
    app(Webkul\Shop\Services\Scenes\SceneSolutionService::class)->decide($solution['id'], 1, 'approve', 'SC3 独立复核完整方案', 2, 1);
    if (empty($options['supplied'])) {
        sceneReceiptFixture($r['id']);
    }
    $q = $proposals->draft($r['id'], (int) DB::table('scene_requests')->find($r['id'])->row_version,
        quoteFixtureInput($a['id'], ['proposal_id' => $solution['id'], 'items' => $items,
            'schedule' => array_intersect_key($currentFacts, array_flip(['starts_at', 'ends_at', 'timezone'])) + ['buffer_before_minutes' => 60, 'buffer_after_minutes' => 60], 'confirmation' => ['method' => 'offline_contract', 'required_minor' => 0], 'expires_at' => $options['expires'] ?? '2026-10-30 00:00:00', 'confirmation_deadline' => $options['deadline'] ?? '2026-10-31T18:00:00+08:00']), 1, 1);
    sendFixtureQuote($q['id']);
    $row = DB::table('scene_quotes')->find($q['id']);
    $proposals->accept($owner, $q['id'], sc3Key(), $row->terms_hash, $row->content_hash, 1);
    $data = ['terms_hash' => $row->terms_hash, 'content_hash' => $row->content_hash, 'hold_group' => null];
    if ($commercial) {
        $c = app(SceneCommercialService::class)->record($q['id'], ['kind' => 'offline_contract', 'amount_minor' => 0, 'reference' => sc3Key(), 'occurred_at' => '2026-10-19T18:00:00+08:00', 'evidence_ids' => [$proof]], sc3Key(), 1);
        app(SceneCommercialService::class)->review($q['id'], $c['id'], ['decision' => 'approve', 'reason' => '已核对真实隔离合同原件'], 2);
    }
    if ($hold) {
        $h = app(SceneReservationService::class)->hold($q['id'], ['resource_ids' => $options['resources'] ?? ($operator ? [$GLOBALS['sc3Resource'], $GLOBALS['sc3Operator']] : [$GLOBALS['sc3Resource']])], sc3Key(), 2, 1);
        $data['hold_group'] = $h['hold_group'];
    }

    return ['id' => $q['id'], 'request_id' => $r['id'], 'owner' => $owner, 'data' => $data, 'proof' => $proof];
}

function sc3SkillFixture(bool $review = true): array
{
    global $sceneTestFiles;
    DB::table('products')->insert(['id' => 12, 'type' => 'simple', 'sku' => 'SC3-SKILL', 'manage_stock' => true]);
    DB::table('product_flat')->insert(['product_id' => 12, 'channel' => 'default', 'locale' => 'en', 'name' => '隔离技能', 'price' => 1.01, 'status' => 1, 'visible_individually' => 1]);
    DB::table('product_channels')->insert(['product_id' => 12, 'channel_id' => 1]);
    DB::table('product_categories')->insert(['product_id' => 12, 'category_id' => 2]);
    DB::table('product_inventories')->insert(['product_id' => 12, 'inventory_source_id' => 1, 'qty' => 10]);
    DB::table('device_model')->where('id', 1)->update(['comm_channels' => '["manual"]', 'firmware_versions' => '["1.0"]']);
    DB::table('device_binding')->where('id', 10)->update(['meta' => SceneWorkflow::json(['capability_snapshot' => ['firmware_version' => '1.0', 'sdk_version' => '1.0']])]);
    $device = DB::table('devices')->insertGetId(['customer_id' => 1, 'binding_id' => 10, 'sn' => 'SC3-DEVICE', 'model_code' => 'isolated-test-model', 'firmware_version' => '1.0']);
    $version = DB::table('skill_versions')->insertGetId(['product_id' => 12, 'version' => '1.0', 'status' => 'published', 'license_mode' => 'per_device', 'pricing_mode' => 'buyout', 'released_at' => '2026-10-19 00:00:00',
        'compatibility' => SceneWorkflow::json(['models' => [['model' => 'isolated-test-model', 'min_firmware' => '1.0']]]), 'delivery_channels' => '["manual"]']);
    $name = 'sc3-skill-'.bin2hex(random_bytes(8)).'.bin';
    $path = storage_path('app/private/'.$name);
    file_put_contents($path, 'SC3 ISOLATED SKILL ARTIFACT');
    $sceneTestFiles[] = $path;
    $asset = DB::table('skill_assets')->insertGetId(['skill_version_id' => $version, 'carrier_type' => 'file', 'file_path' => $name, 'file_name' => 'sc3.bin', 'file_hash' => hash_file('sha256', $path), 'sort_order' => 0]);
    if (! $review) {
        return ['input' => ['version_id' => $version, 'asset_id' => $asset, 'device_id' => $device], 'path' => $path];
    }
    $evidence = DB::table('skill_compatibility_evidence')->insertGetId(['skill_version_id' => $version, 'product_id' => 12, 'model_code' => 'isolated-test-model', 'asset_id' => $asset, 'asset_hash' => hash_file('sha256', $path), 'source' => 'device', 'evidence_type' => 'install', 'result' => 'match', 'observed_at' => '2026-10-19 00:00:00']);
    sceneReviewSkillInstallation($evidence);

    return ['input' => ['version_id' => $version, 'asset_id' => $asset, 'device_id' => $device]];
}

function sc3Convert(array $f, ?string $key = null): array
{
    return app(SceneOrderConversionService::class)->convert($f['owner'], $f['id'], $f['data'], $key ?? sc3Key(), 1);
}

if (in_array('--joint', $argv, true)) {
    if (SCENE_SC3_MODE !== 'sqlite' || DB::connection()->getConfig('database') !== ':memory:') {
        throw new RuntimeException('联合验收仅限隔离内存库');
    }
    require __DIR__.'/scene-joint-cases.php';

    return;
}

test('P1 同单改期、重估重报价、重新确认预留转单、五项任务、整改复验和售后回读', fn () => sceneSandbox(function () {
    global $requests;
    $first = sc3Quote();
    $owner = $first['owner'];
    $requestId = $first['request_id'];
    $detail = $requests->detail($owner, $requestId);
    $facts = $detail['facts'];
    $facts['starts_at'] = '2026-11-01T11:00:00+08:00';
    $facts['task_goal'] = '改为双人接待并增加一名操作员';
    $revision = $requests->supplement($owner, $requestId, $detail['row_version'], sc3Key(),
        ['original_text' => '改时间和人员安排', 'facts' => $facts]);
    $old = DB::table('scene_quotes')->find($first['id']);
    same('voided', $old->state);
    same('released', DB::table('scene_reservations')->where('quote_id', $old->id)->value('state'));
    $second = sc3Quote(true, revision: $revision);
    $new = DB::table('scene_quotes')->find($second['id']);
    same(2, (int) $new->request_revision_no);
    same(true, $new->assessment_id !== $old->assessment_id && $new->total_minor > $old->total_minor);
    same(true, $new->content_hash !== $old->content_hash);
    same(1, DB::table('scene_quote_acceptances')->where('quote_id', $new->id)->count());
    $result = sc3Convert($second);
    same(2, DB::table('scene_reservations')->where('quote_id', $new->id)->where('state', 'confirmed')->count());
    $projectId = $result['project_id'];
    $service = app(Webkul\Shop\Services\Scenes\SceneProjectService::class);
    $version = fn () => (int) DB::table('scene_projects')->find($projectId)->row_version;
    $tasks = DB::table('scene_project_tasks')->where('project_id', $projectId)->orderBy('id')->get();
    same(['dispatch', 'transport', 'setup', 'rehearsal', 'service'], $tasks->pluck('task_key')->all());
    $now = Carbon::getTestNow();
    try {
        Carbon::setTestNow(Carbon::parse('2026-11-01T11:00:00Z'));
        foreach ($tasks as $i => $task) {
            $service->completeTask($projectId, $task->id, $task->row_version,
                ['checks' => SceneWorkflow::unpack($task->checklist), 'evidence_ids' => [$second['proof']],
                    'occurred_at' => sprintf('2026-11-01T%02d:00:00+08:00', 7 + $i)], 1);
        }
        same('awaiting_acceptance', DB::table('scene_projects')->find($projectId)->state);
        foreach (['fail' => 'rectification', 'pass' => 'accepted'] as $result => $expected) {
            same($expected, $service->acceptance($owner, $projectId, $version(), sc3Key(),
                ['items' => [['key' => 'greeting', 'result' => $result, 'note' => '隔离验收记录', 'evidence_ids' => []]]])['state']);
        }
        $ticket = $service->customerAction($owner, $projectId, $version(), sc3Key(), 'after_sale', ['reason' => '隔离回访申请']);
        $service->resolveTicket($ticket['id'], 1, '隔离回访处理完成', 1);
        same('隔离回访处理完成', $service->detail($owner, $projectId)['tickets'][0]->resolution);
        same('converted', $requests->detail($owner, $requestId)['state']);
    } finally {
        Carbon::setTestNow($now);
    }
}));

test('SC3 服务端核价、订单/项目/资源/任务同事务；重复键、新键与丢响应返回同一订单', fn () => sceneSandbox(function () {
    $f = sc3Quote(true);
    $key = sc3Key();
    $f['data']['price'] = 1;
    $result = sc3Convert($f, $key);
    same($result, sc3Convert($f, $key));
    same($result, sc3Convert($f));
    same('confirmed', $result['delivery_status']);
    same('unpaid', $result['payment_state']);
    same(1, DB::table('scene_order_links')->where('quote_id', $f['id'])->count());
    same(2, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'confirmed')->count());
    same(5, DB::table('scene_project_tasks')->where('project_id', $result['project_id'])->count());
    same('pending', DB::table('orders')->find($result['order_id'])->status);
    same('order_shipping', DB::table('addresses')->where('order_id', $result['order_id'])->where('address_type', 'order_shipping')->value('address_type'));
    same(0, DB::table('product_ordered_inventories')->where('product_id', 11)->count());
    $q = DB::table('scene_quotes')->find($f['id']);
    same((int) $q->total_minor, (int) round((float) DB::table('orders')->find($result['order_id'])->grand_total * 100));
    error('SCENE_OBJECT_NOT_FOUND', fn () => app(SceneOrderConversionService::class)->convert(new ScenePrincipal(2, null), $f['id'], $f['data'], sc3Key(), 1));
}));

test('SC3 商务未复核/自审/跨需求原件/重复凭证均拒绝，客户上传不置已收款', fn () => sceneSandbox(function () {
    $f = sc3Quote(false, 1, false);
    error('SCENE_COMMERCIAL_UNCONFIRMED', fn () => sc3Convert($f));
    $input = ['kind' => 'offline_contract', 'amount_minor' => 0, 'reference' => sc3Key(), 'occurred_at' => '2026-10-19T18:00:00+08:00', 'evidence_ids' => [$f['proof']]];
    $s = app(SceneCommercialService::class);
    $key = sc3Key();
    $c = $s->record($f['id'], $input, $key, 1);
    same($c, $s->record($f['id'], $input, $key, 1));
    error('SCENE_SELF_APPROVAL', fn () => $s->review($f['id'], $c['id'], ['decision' => 'approve', 'reason' => '自审拒绝'], 1));
    error('SCENE_COMMERCIAL_REFERENCE_USED', fn () => $s->record($f['id'], $input, sc3Key(), 2));
    $bad = $input;
    $bad['reference'] = sc3Key();
    $bad['evidence_ids'] = [DB::table('scene_attachments')->orderBy('id')->value('id')];
    error('SCENE_COMMERCIAL_EVIDENCE_INVALID', fn () => $s->record($f['id'], $bad, sc3Key(), 1));
    $s->review($f['id'], $c['id'], ['decision' => 'approve', 'reason' => '独立核对真实合同'], 2);
    same('unpaid', sc3Convert($f)['payment_state']);
}));

test('SC3 已有效接受不因报价期限过去失效；商务确认期限仍约束；新内容版本保留已接受承诺', fn () => sceneSandbox(function () {
    $f = sc3Quote(false, 1, true, false);
    $q = DB::table('scene_quotes')->find($f['id']);
    try {
        Carbon::setTestNow('2026-10-30T08:00:00Z');
        app(Webkul\Shop\Services\Scenes\SceneProposalService::class)->assertUsable($q, DB::table('scene_requests')->find($f['request_id']), 1);
        $h = app(SceneReservationService::class)->hold($f['id'], ['resource_ids' => [$GLOBALS['sc3Resource']]], sc3Key(), 2, 1);
        same(true, Carbon::parse($h['expires_at'])->greaterThan(now('UTC')));
        Carbon::setTestNow('2026-10-31T10:00:00Z');
        $f['data']['hold_group'] = $h['hold_group'];
        error('SCENE_CONFIRMATION_EXPIRED', fn () => sc3Convert($f));
        same('accepted', DB::table('scene_quotes')->find($f['id'])->state);
    } finally {
        Carbon::setTestNow('2026-10-20T00:00:00Z');
    }
}));

test('SC3 历史资源显式补来源后仍须独立核验；重复来源和自审不产生可承诺容量', fn () => sceneSandbox(function () {
    $id = DB::table('scene_resources')->insertGetId(['resource_no' => 'SC3-LEGACY', 'kind' => 'accessory', 'external_reference' => '历史待补', 'city' => '上海', 'timezone' => 'Asia/Shanghai', 'state' => 'ready', 'created_at' => now(), 'updated_at' => now()]);
    $s = app(SceneResourceService::class);
    $r = $s->registerLegacy($id, 1, ['identity_reference' => 'SC3-LEGACY-ASSET', 'external_reference' => '隔离原件的实际补录来源'], 1);
    same('unverified', $r['state']);
    $input = ['verification_reference' => '隔离核验原件', 'verification_expires_at' => '2026-12-31T00:00:00Z', 'buffer_before_minutes' => 10, 'buffer_after_minutes' => 20,
        'availability' => [['starts_at' => '2026-11-01T08:00:00+08:00', 'ends_at' => '2026-11-01T22:00:00+08:00']]];
    error('SCENE_SELF_APPROVAL', fn () => $s->verify($id, 2, $input, 1));
    same('ready', $s->verify($id, 2, $input, 2)['state']);
    error('SCENE_RESOURCE_COMMITTED', fn () => $s->registerLegacy($id, 3, ['identity_reference' => '不能覆盖', 'external_reference' => '不能覆盖已登记来源'], 2));
}));

test('SC3 履约任务和验收由报价冻结，修改运行配置不改变已接受承诺；客户不见内部来源', fn () => sceneSandbox(function () {
    $f = sc3Quote(true);
    $original = config('scenes.workflows.manual_site_v1');
    try {
        config(['scenes.workflows.manual_site_v1' => ['version' => 999, 'tasks' => []]]);
        $result = sc3Convert($f);
        $detail = app(Webkul\Shop\Services\Scenes\SceneProjectService::class)->detail($f['owner'], $result['project_id']);
        same(5, count($detail['tasks']));
        same(2, count($detail['resources']));
        same(1, count($detail['orders']));
        same(false, str_contains(SceneWorkflow::json($detail), 'verification_reference'));
        same(false, str_contains(SceneWorkflow::json($detail), 'external_reference'));
        same('system', DB::table('operation_log')->where('target_id', $result['project_id'])->where('action', 'scene.project.tasks.initialized')->value('actor_type'));
    } finally {
        config(['scenes.workflows.manual_site_v1' => $original]);
    }
}));

test('SC3 held 到期即不占用，停止 worker 仍正确；新客户抢占后旧 hold 不可转确认', fn () => sceneSandbox(function () {
    $one = sc3Quote();
    DB::table('scene_reservations')->where('quote_id', $one['id'])->update(['hold_expires_at' => now()->subSecond()]);
    $two = sc3Quote(false, 2);
    error('SCENE_RESOURCE_CONFLICT', fn () => sc3Convert($one));
    same(0, DB::table('scene_order_links')->where('quote_id', $one['id'])->count());
    sc3Convert($two);
    app(SceneReservationService::class)->expire();
    same(1, DB::table('scene_reservations')->where('quote_id', $two['id'])->where('state', 'confirmed')->count());
}));

test('SC3 多资源一项故障则全部不确认；已承诺资源不替换，影响待办可查', fn () => sceneSandbox(function () {
    $f = sc3Quote(true);
    $r = DB::table('scene_resources')->find($GLOBALS['sc3Operator']);
    app(SceneReservationService::class)->pause((int) $r->id, (int) $r->row_version, '隔离班次人员不可用', 1);
    error('SCENE_RESOURCE_UNAVAILABLE', fn () => sc3Convert($f));
    same(2, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'held')->count());
    same(0, DB::table('scene_projects')->where('quote_id', $f['id'])->count());
    same(1, DB::table('scene_operation_todos')->where('request_id', $f['request_id'])->where('kind', 'resource_impact')->count());
}));

test('SC3 人员班次、城市、行程和休息缓冲拒绝超范围；相邻半开区间可用', fn () => sceneSandbox(function () {
    $r = DB::table('scene_resources')->find($GLOBALS['sc3Operator']);
    $s = Webkul\Shop\Services\Scenes\SceneTime::schedule(['starts_at' => '2026-11-01T10:00:00+08:00', 'ends_at' => '2026-11-01T11:00:00+08:00', 'timezone' => 'Asia/Shanghai', 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);
    $r->availability = SceneWorkflow::json([['from' => '2026-11-01 02:00:00', 'until' => '2026-11-01 03:00:00']]);
    same('2026-11-01 03:00:00', app(SceneResourceService::class)->interval($r, $s, '上海')['occupies_until']);
    $r->buffer_after_minutes = 1;
    error('SCENE_RESOURCE_OUTSIDE_SHIFT', fn () => app(SceneResourceService::class)->interval($r, $s, '上海'));
    error('SCENE_RESOURCE_UNAVAILABLE', fn () => app(SceneResourceService::class)->interval($r, $s, '北京'));
}));

test('SC3 客户身份、渠道、指纹与冻结金额不可绕过；停写仍可查原确认结果', fn () => sceneSandbox(function () {
    $f = sc3Quote();
    $wrong = $f;
    $wrong['data']['content_hash'] = str_repeat('a', 64);
    error('SCENE_TERMS_CHANGED', fn () => sc3Convert($wrong));
    error('SCENE_ASSESSMENT_STALE', fn () => app(SceneOrderConversionService::class)->convert($f['owner'], $f['id'], $f['data'], sc3Key(), 2));
    DB::table('scene_quotes')->where('id', $f['id'])->increment('total_minor');
    error('SCENE_QUOTE_INTEGRITY', fn () => sc3Convert($f));
    DB::table('scene_quotes')->where('id', $f['id'])->decrement('total_minor');
    $result = sc3Convert($f);
    config(['scenes.order_conversion_enabled' => false]);
    try {
        error('SCENE_WRITES_DISABLED', fn () => sc3Convert($f));
        same($result, app(SceneOrderConversionService::class)->status($f['owner'], $f['id'])['receipt']);
    } finally {
        config(['scenes.order_conversion_enabled' => true]);
    }
}));

test('SC3 SKU 缺失/撤销/类型不符拒绝且不留半套资源；已确认组不能当 hold 释放', fn () => sceneSandbox(function () {
    $f = sc3Quote();
    $m = DB::table('scene_sku_mappings')->where('price_item_id', 1)->first();
    app(SceneSkuService::class)->review((int) $m->id, (int) $m->row_version, 'revoke', 2);
    error('SCENE_SKU_MAPPING_REQUIRED', fn () => sc3Convert($f));
    same(1, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'held')->count());
    DB::table('scene_sku_mappings')->where('id', $m->id)->update(['state' => 'approved']);
    sc3Convert($f);
    error('SCENE_CHANGE_REQUIRED', fn () => app(SceneReservationService::class)->release($f['id'], $f['data']['hold_group'], sc3Key(), 1));
}));

// 每个故障在独立转换事务触发；MySQL DDL 放在事务外，避免触发器隐式提交污染断言。
foreach ([['orders', '1=1'], ['order_payment', '1=1'], ['addresses', "NEW.address_type='order_shipping'"], ['addresses', "NEW.address_type='order_billing'"],
    ['order_items', 'NEW.product_id=101'], ['order_items', 'NEW.product_id=102'], ['scene_projects', '1=1'], ['scene_order_links', '1=1'],
    ['scene_project_tasks', "NEW.task_key='dispatch'"], ['operation_log', "NEW.action='scene.order.converted'"], ['business_outbox', "NEW.event_type='scene.order.converted'"]] as [$table,$condition]) {
    test('SC3 故障回滚 '.$table.' / '.$condition, function () use ($table, $condition) {
        $f = sc3Quote();
        $mysql = DB::connection()->getDriverName() === 'mysql';
        DB::unprepared($mysql ? "CREATE TRIGGER sc3_fault BEFORE INSERT ON $table FOR EACH ROW BEGIN IF $condition THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='SC3_INJECTED'; END IF; END"
            : "CREATE TRIGGER sc3_fault BEFORE INSERT ON $table WHEN $condition BEGIN SELECT RAISE(ABORT,'SC3_INJECTED'); END");
        try {
            try {
                sc3Convert($f);
                throw new LogicException('故障未注入');
            } catch (Illuminate\Database\QueryException) {
            }
            same(0, DB::transactionLevel());
            same(0, DB::table('scene_order_links')->where('quote_id', $f['id'])->count());
            same(0, DB::table('scene_projects')->where('quote_id', $f['id'])->count());
            same(1, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'held')->count());
            same(0, DB::table('order_items')->where('additional', 'like', '%'.$f['data']['content_hash'].'%')->count());
            same(0, DB::table('business_idempotency_keys')->where('operation', 'scene.quote.convert:'.$f['id'])->count());
        } finally {
            DB::unprepared('DROP TRIGGER sc3_fault');
            app(SceneReservationService::class)->release($f['id'], $f['data']['hold_group'], sc3Key(), 1);
        }
    });
}

test('SC3 listener Throwable 回滚真实仓储、地址、款项、关联、强审计及 outbox', function () {
    $f = sc3Quote();
    $hits = 0;
    Event::listen('checkout.order.save.after', function () use (&$hits) {
        $hits++;
        throw new Error('SC3_LISTENER_FAILURE');
    });
    try {
        try {
            sc3Convert($f);
            throw new LogicException('监听故障未注入');
        } catch (Error $e) {
            same('SC3_LISTENER_FAILURE', $e->getMessage());
        }
        same(1, $hits);
        same(0, DB::transactionLevel());
        same(0, DB::table('scene_projects')->where('quote_id', $f['id'])->count());
        same(1, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'held')->count());
    } finally {
        Event::forget('checkout.order.save.after');
        Event::listen('checkout.order.save.after', [Webkul\Shop\Listeners\Order::class, 'afterCreated']);
        Event::listen('checkout.order.save.after', [Webkul\Shop\Listeners\SkillDelivery::class, 'afterOrderCreated']);
        app(SceneReservationService::class)->release($f['id'], $f['data']['hold_group'], sc3Key(), 1);
    }
});

test('SC3 删除全部场景元数据、修改普通类型或后台直调仓储仍不能购买服务 SKU', fn () => sceneSandbox(function () {
    $f = sc3Quote();
    $orders = app(SceneOrderWriter::class)->prepare(DB::table('scene_quotes')->find($f['id']), DB::table('scene_requests')->find($f['request_id']), 1);
    $data = $orders['plan'];
    foreach ($data['items'] as &$item) {
        $item['additional'] = [];
    } unset($item);
    foreach (['buy', 'rent', 'plan', 'accessory'] as $type) {
        $data['order_type'] = $type;
        try {
            app(Webkul\Shop\Services\Scenes\SceneOrderRepository::class)->create($data);
            throw new LogicException('服务 SKU 绕过报价');
        } catch (Illuminate\Validation\ValidationException $e) {
            same(true, isset($e->errors()['scene']));
        }
    }
    same(0, DB::table('orders')->count());
}));

test('SC3 技能费用独立拆单，服务建单不发授权；实际收款独立复核后复用既有授权且幂等', fn () => sceneSandbox(function () {
    $f = sc3Quote(false, 1, true, true, true);
    $result = sc3Convert($f);
    same(true, $result['skill_order_id'] > 0);
    same('skill', DB::table('orders')->find($result['skill_order_id'])->order_type);
    same(0, DB::table('skill_entitlements')->count());
    same(1, (int) DB::table('product_ordered_inventories')->where('product_id', 12)->value('qty'));
    DB::transaction(fn () => app(Webkul\Shop\Services\Scenes\SceneSkillFulfillmentService::class)->fulfill($result['project_id']));
    same(0, DB::table('skill_entitlements')->count());
    $q = DB::table('scene_quotes')->find($f['id']);
    $s = app(Webkul\Shop\Services\Scenes\SceneProjectService::class);
    $receipt = $s->recordCommercial($result['project_id'], 1, ['kind' => 'payment_receipt', 'amount_minor' => (int) $q->total_minor, 'reference' => sc3Key(), 'evidence_ids' => [$f['proof']]], 1);
    same('unpaid', DB::table('scene_projects')->find($result['project_id'])->payment_state);
    $s->reviewCommercial($result['project_id'], $receipt['id'], 2, 2);
    same('offline_verified', DB::table('scene_projects')->find($result['project_id'])->payment_state);
    DB::transaction(fn () => app(Webkul\Shop\Services\Scenes\SceneSkillFulfillmentService::class)->fulfill($result['project_id']));
    DB::transaction(fn () => app(Webkul\Shop\Services\Scenes\SceneSkillFulfillmentService::class)->fulfill($result['project_id']));
    same(1, DB::table('skill_entitlements')->count());
    $entitlement = DB::table('skill_entitlements')->first();
    same($result['skill_order_id'], (int) $entitlement->order_id);
    same('pending_bind', $entitlement->status);
    same(null, $entitlement->device_id);
    $paid = (int) round((float) DB::table('orders')->whereIn('id', [$result['order_id'], $result['skill_order_id']])->sum('grand_total') * 100);
    same((int) $q->total_minor, $paid);
}));

test('SC3 未批准的错误 SKU 草案不影响普通租买，普通机器人订单继续进入既有仓储', fn () => sceneSandbox(function () {
    $f = sc3Quote();
    $price = app(Webkul\Shop\Services\Scenes\SceneSupplyService::class)->price(['code' => 'draft.sku.test', 'name' => '未批准错误映射测试', 'kind' => 'service', 'unit' => 'item', 'currency' => 'CNY', 'unit_minor' => 1, 'tax_bps' => 0, 'charge_type' => 'fee', 'valid_from' => '2026-10-01T00:00:00Z', 'valid_until' => '2026-12-31T00:00:00Z'], 1);
    app(SceneSkuService::class)->register(['price_item_id' => $price['id'], 'channel_id' => 1, 'product_id' => 11, 'mode' => 'service', 'reason' => '未批准的错误映射草案'], 1);
    $orders = app(SceneOrderWriter::class)->prepare(DB::table('scene_quotes')->find($f['id']), DB::table('scene_requests')->find($f['request_id']), 1);
    $data = $orders['plan'];
    $item = $data['items'][0];
    $item['product_id'] = 11;
    $item['type'] = 'simple';
    $item['sku'] = 'SC3-ROBOT';
    $item['additional'] = [];
    $data['items'] = [$item];
    foreach (['rent', 'buy'] as $type) {
        $data['order_type'] = $type;
        $order = app(Webkul\Shop\Services\Scenes\SceneOrderRepository::class)->create($data);
        same($type, $order->order_type);
    }
    same(2, DB::table('orders')->count());
    same(0, DB::table('skill_entitlements')->count());
}));

test('SC3 即使 worker 停止，已晚归且未核实返库的实物不能确认下一个档期', fn () => sceneSandbox(function () {
    $first = sc3Quote();
    $result = sc3Convert($first);
    // 独立 QA 构造已超原返库时限的历史占用；不伪造客户的真实返库事实。
    DB::table('scene_reservations')->where('quote_id', $first['id'])->update(['occupies_from' => '2026-10-19 00:00:00', 'occupies_until' => '2026-10-19 10:00:00']);
    $next = sc3Quote(false, 2, true, false);
    error('SCENE_RESOURCE_RETURN_PENDING', fn () => app(SceneReservationService::class)->hold($next['id'], ['resource_ids' => [$GLOBALS['sc3Resource']]], sc3Key(), 2, 1));
    same(false, (bool) DB::table('scene_projects')->find($result['project_id'])->returned);
}));

test('SC3 假设已付款状态不能替代收款事实；待退款、争议和技能版本变化阻止新授权', fn () => sceneSandbox(function () {
    $f = sc3Quote(false, 1, true, true, true);
    $result = sc3Convert($f);
    DB::table('scene_projects')->where('id', $result['project_id'])->update(['payment_state' => 'offline_verified']);
    $order = Webkul\Sales\Models\Order::with('items')->find($result['skill_order_id']);
    same(false, app(Webkul\Shop\Services\Scenes\SceneSkillOrderGate::class)->allows($order));
    same(0, DB::table('skill_entitlements')->count());
    $q = DB::table('scene_quotes')->find($f['id']);
    $c = app(Webkul\Shop\Services\Scenes\SceneProjectService::class)->recordCommercial($result['project_id'], 1, ['kind' => 'payment_receipt', 'amount_minor' => (int) $q->total_minor, 'reference' => sc3Key(), 'evidence_ids' => [$f['proof']]], 1);
    app(Webkul\Shop\Services\Scenes\SceneProjectService::class)->reviewCommercial($result['project_id'], $c['id'], 2, 2);
    same(true, app(Webkul\Shop\Services\Scenes\SceneSkillOrderGate::class)->allows($order));
    $s = app(Webkul\Shop\Services\Scenes\SceneProjectService::class);
    $refund = $s->recordCommercial($result['project_id'], 3, ['kind' => 'refund_due', 'amount_minor' => 1, 'reference' => sc3Key(), 'evidence_ids' => [$f['proof']]], 1);
    $s->reviewCommercial($result['project_id'], $refund['id'], 4, 2);
    same(false, app(Webkul\Shop\Services\Scenes\SceneSkillOrderGate::class)->allows($order));
    app(Webkul\Shop\Services\Scenes\SceneSkillFulfillmentService::class)->fulfill($result['project_id']);
    same(0, DB::table('skill_entitlements')->count());
}));

foreach (['inventory', 'listener_after_grant'] as $phase) {
    test('SC3 真实 Bagisto 库存与授权监听器故障回滚：'.$phase, fn () => sceneSandbox(function () use ($phase) {
        $f = sc3Quote(false, 1, true, false, true);
        $orders = app(SceneOrderWriter::class)->prepare(DB::table('scene_quotes')->find($f['id']), DB::table('scene_requests')->find($f['request_id']), 1);
        $data = $orders['skill'];
        foreach ($data['items'] as &$item) {
            unset($item['additional']['scene']);
        } unset($item);
        $hits = 0;
        if ($phase === 'inventory') {
            Webkul\Product\Models\ProductOrderedInventory::created(function () use (&$hits) {
                $hits++;
                throw new RuntimeException('SC3_INVENTORY_FAILURE');
            });
        } else {
            Event::listen('checkout.order.save.after', function () use (&$hits) {
                $hits++;
                same(1, DB::table('skill_entitlements')->count());
                throw new RuntimeException('SC3_AFTER_GRANT_FAILURE');
            });
        }
        try {
            try {
                app(Webkul\Shop\Services\Scenes\SceneOrderRepository::class)->create($data);
                throw new LogicException('库存/授权故障未注入');
            } catch (RuntimeException $e) {
                same($phase === 'inventory' ? 'SC3_INVENTORY_FAILURE' : 'SC3_AFTER_GRANT_FAILURE', $e->getMessage());
            }
            same(1, $hits);
            same(0, DB::table('orders')->count());
            same(0, DB::table('order_items')->count());
            same(0, DB::table('order_payment')->count());
            same(0, DB::table('addresses')->count());
            same(0, DB::table('product_ordered_inventories')->count());
            same(0, DB::table('skill_entitlements')->count());
        } finally {
            if ($phase === 'inventory') {
                Webkul\Product\Models\ProductOrderedInventory::flushEventListeners();
            } else {
                Event::forget('checkout.order.save.after');
                Event::listen('checkout.order.save.after', [Webkul\Shop\Listeners\Order::class, 'afterCreated']);
                Event::listen('checkout.order.save.after', [Webkul\Shop\Listeners\SkillDelivery::class, 'afterOrderCreated']);
            }
        }
    }));
}

test('SC3 DST 回拨两种 offset 表达不同真实时刻；跨日和无效本地时间不默许纠正', function () {
    $s = Webkul\Shop\Services\Scenes\SceneTime::schedule(['timezone' => 'America/New_York', 'starts_at' => '2026-11-01T01:30:00-04:00', 'ends_at' => '2026-11-01T01:30:00-05:00', 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]);
    same('2026-11-01 05:30:00', $s['service_starts_at']);
    same('2026-11-01 06:30:00', $s['service_ends_at']);
    error('SCENE_LOCAL_TIME_INVALID', fn () => Webkul\Shop\Services\Scenes\SceneTime::schedule(['timezone' => 'Asia/Shanghai', 'starts_at' => '2026-02-30T10:00:00+08:00', 'ends_at' => '2026-03-01T10:00:00+08:00', 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0]));
});

test('SC3 真实订单取消/支付创建/支付回调入口识别场景关联，普通订单入口不能改变履约或收款', fn () => sceneSandbox(function () {
    $f = sc3Quote();
    $result = sc3Convert($f);
    $linked = app(Webkul\Shop\Services\Scenes\SceneLinkedOrderService::class)->context($result['order_id']);
    same($result['project_id'], $linked['project_id']);
    same(false, $linked['online_payment']);
    $request = Illuminate\Http\Request::create('/orders/'.$result['order_id'].'/cancel', 'POST');
    $response = app(Webkul\Shop\Http\Controllers\API\OrderController::class)->cancel($request, $result['order_id']);
    same(409, $response->getStatusCode());
    same('SCENE_CHANGE_REQUIRED', json_decode($response->getContent(), true)['code']);
    $response = app(Webkul\Shop\Http\Controllers\API\PaymentController::class)->create(
        $result['order_id'], Illuminate\Http\Request::create('/api/payment/orders/'.$result['order_id'], 'POST')
    );
    same(409, $response->getStatusCode());
    same('SCENE_OFFLINE_ONLY', json_decode($response->getContent(), true)['code']);
    $trade = Webkul\Shop\Services\Payment\MockGateway::makeOutTradeNo(now(), $result['order_id']);
    $callback = Illuminate\Http\Request::create('/api/callback/payment', 'POST', ['out_trade_no' => $trade, 'mock_paid' => 1, 'amount' => DB::table('orders')->find($result['order_id'])->grand_total]);
    $response = app(Webkul\Shop\Http\Controllers\API\PaymentCallbackController::class)->handle($callback);
    same(409, $response->getStatusCode());
    same('SCENE_OFFLINE_ONLY', json_decode($response->getContent(), true)['code']);
    same('pending', DB::table('orders')->find($result['order_id'])->status);
    same('unpaid', DB::table('scene_projects')->find($result['project_id'])->payment_state);
    same(1, DB::table('scene_reservations')->where('quote_id', $f['id'])->where('state', 'confirmed')->count());
    try {
        app(Webkul\Shop\Services\Scenes\SceneOrderRepository::class)->cancel(Webkul\Sales\Models\Order::find($result['order_id']));
        throw new LogicException('后台取消绕过项目');
    } catch (Illuminate\Validation\ValidationException $e) {
        same(true, isset($e->errors()['scene']));
    }
}));

test('场景租用直下订单经由真实仓储与交易守卫：服务端锁价、生成 plan 单并隔离 SC3 正式报价协议', fn () => sceneSandbox(function () {
    if (! Illuminate\Http\Request::hasMacro('validate')) {
        Illuminate\Http\Request::macro('validate', function (array $rules, array $messages = [], array $customAttributes = []) {
            /** @var Illuminate\Http\Request $this */
            return app('validator')->validate($this->all(), $rules, $messages, $customAttributes);
        });
    }
    $prevCore = Webkul\Core\Facades\Core::getFacadeRoot();
    $hadRequest = app()->bound('request');
    $prevRequest = $hadRequest ? app('request') : null;
    $coreStub = new class($prevCore) {
        public function __construct(private $inner) {}
        public function getGuestCustomerGroup() { return (object) ['id' => 1]; }
        public function getAllLocales() { return collect([(object) ['code' => 'en', 'name' => 'English']]); }
        public function getCurrentLocale() { return (object) ['code' => 'en', 'name' => 'English']; }
        public function formatPrice($price) { return '¥'.number_format((float) $price, 2); }
        public function getConfigData($key) { return str_contains((string) $key, 'class') ? '' : null; }
        public function __call($name, $args) { return $this->inner->$name(...$args); }
    };
    Webkul\Core\Facades\Core::swap($coreStub);
    app()->instance('core', $coreStub);
    app()->instance(Webkul\Core\Core::class, $coreStub);
    app()->instance(Webkul\Customer\Repositories\CustomerRepository::class, new class extends Webkul\Customer\Repositories\CustomerRepository {
        public function __construct() {}
        public function getCurrentGroup() { return (object) ['id' => 1]; }
    });
    $createdPriceIdx = false;
    $schema = DB::connection()->getSchemaBuilder();
    if (! $schema->hasTable('product_price_indices')) {
        $schema->create('product_price_indices', function (Illuminate\Database\Schema\Blueprint $t) {
            $t->increments('id');
            $t->unsignedInteger('product_id');
            $t->unsignedInteger('customer_group_id')->nullable();
            $t->unsignedInteger('channel_id')->nullable();
            $t->decimal('min_price', 12, 4)->default(0);
            $t->decimal('regular_min_price', 12, 4)->default(0);
        });
        $createdPriceIdx = true;
    }
    try {
        DB::table('channels')->where('id', 1)->update(['name' => 'Default']);
        DB::table('product_flat')->where('product_id', 11)->update(['name' => 'G1 租用机器人', 'locale' => 'en', 'price' => 2800.00]);
        DB::table('product_price_indices')->insert(['product_id' => 11, 'customer_group_id' => 1, 'channel_id' => 1, 'min_price' => 2800.00, 'regular_min_price' => 2800.00]);
        DB::table('product_inventories')->insert(['product_id' => 11, 'channel_id' => 1, 'inventory_source_id' => 1, 'qty' => 5]);
        $GLOBALS['sc3AuthenticatedCustomer'] = 1;
        $realOrderRepo = app(Webkul\Sales\Repositories\OrderRepository::class);
        app()->instance(Webkul\Sales\Repositories\OrderRepository::class, new class($realOrderRepo) extends Webkul\Sales\Repositories\OrderRepository {
            private $innerRepo;
            public function __construct($r) { $this->innerRepo = $r; }
            public function create(array $data) {
                try { return $this->innerRepo->create($data); }
                catch (Throwable $e) {
                    $GLOBALS['__tobOrderInnerErr'] = get_class($e).': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine();
                    throw $e;
                }
            }
        });
        $ctrl = app(Webkul\Shop\Http\Controllers\API\TobOrderController::class);

        // 1) 正常场景机器直租（带场景租期与被篡改的低价 1 元），服务端必须按目录价 2800 锁价，生成 plan 单并写入 scene_rental
        $okReq = Illuminate\Http\Request::create('/api/tob-order', 'POST', [
            'from' => 'scene',
            'scene_id' => 1,
            'type' => 'rent',
            'rent_days' => 5,
            'startDate' => '2026-12-01',
            'name' => '王五',
            'phone' => '13800001111',
            'city' => '上海',
            'address' => '张江科学城',
            'items' => [
                ['product_id' => 11, 'qty' => 2, 'price' => 1, 'rent_days' => 5],
            ],
        ]);
        $tobLogs = [];
        Illuminate\Support\Facades\Log::swap(new class($tobLogs) extends Psr\Log\AbstractLogger {
            private $buf;
            public function __construct(&$buf) { $this->buf = &$buf; }
            public function log($level, $message, array $context = []): void { $this->buf[] = [$level, $message, $context]; }
        });
        $resp = $ctrl->store($okReq);
        if ($resp->getStatusCode() !== 200) {
            throw new RuntimeException('HTTP '.$resp->getStatusCode().': '.json_encode($tobLogs, JSON_UNESCAPED_UNICODE));
        }
        $body = json_decode($resp->getContent(), true);
        same(true, $body['success']);
        same('plan', $body['order_type']);
        same(28000.0, (float) $body['grand_total']);
        same(1, (int) ($body['scene_rental']['scene_id'] ?? 0));
        same(5, (int) ($body['scene_rental']['rent_days'] ?? 0));
        same('2026-12-01', $body['scene_rental']['start_date'] ?? null);
        same('2026-12-06', $body['scene_rental']['end_date'] ?? null);

        // OrderController::show 暴露 scene_rental 且不触发 SC3 scene_workflow
        $orderRes = app(Webkul\Shop\Http\Controllers\API\OrderController::class)->show((int) $body['order_id'])->toArray($okReq);
        $orderPayload = $orderRes['data'] ?? $orderRes;
        same(1, (int) ($orderPayload['scene_rental']['scene_id'] ?? 0));
        same(null, $orderPayload['scene_workflow'] ?? null);

        // 2) SC3 正式报价协议（quoteId / additional.scene / service SKU）继续被 409 SCENE_QUOTE_REQUIRED 拦截
        foreach ([
            ['scene_quote_id' => 9, 'type' => 'rent', 'product_id' => 11, 'qty' => 1, 'price' => 2800, 'name' => 'A', 'phone' => '13800001111', 'city' => '上海', 'address' => 'X'],
            ['additional' => ['scene' => ['quote_id' => 9]], 'type' => 'rent', 'product_id' => 11, 'qty' => 1, 'price' => 2800, 'name' => 'A', 'phone' => '13800001111', 'city' => '上海', 'address' => 'X'],
        ] as $blockedPayload) {
            $blocked = $ctrl->store(Illuminate\Http\Request::create('/api/tob-order', 'POST', $blockedPayload));
            same(409, $blocked->getStatusCode());
            same('SCENE_QUOTE_REQUIRED', json_decode($blocked->getContent(), true)['code']);
        }

        // 3) 商户库存联动闭环 + 登录前 X-Guest-Key 订单在登录后仍可看详情/取消 + 发货状态同步与发货后拦截买家自取消
        if ($schema->hasTable('merchant_product_exts') && $schema->hasTable('merchant_orders')) {
            $shopId = DB::table('merchant_shops')->insertGetId([
                'seller_id' => 1,
                'name' => '直营商户',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('merchant_product_exts')->insert([
                'product_id' => 11,
                'seller_id' => 1,
                'shop_id' => $shopId,
                'fulfillment_type' => 'rent',
                'daily_rent_cents' => 280000,
                'deposit_cents' => 500000,
                'min_rent_days' => 3,
                'rentable_stock' => 4,
                'locked_stock' => 0,
                'shelf_status' => 'on_shelf',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 3a) 登录前以 X-Guest-Key 下单
            $GLOBALS['sc3AuthenticatedCustomer'] = null;
            $guestKey = 'guest-bridge-key-001';
            $gReq = Illuminate\Http\Request::create('/api/tob-order', 'POST', [
                'type' => 'rent',
                'product_id' => 11,
                'qty' => 2,
                'rent_days' => 3,
                'startDate' => '2026-12-10',
                'name' => '赵六',
                'phone' => '13900002222',
                'city' => '杭州',
                'address' => '滨江区',
            ], [], [], ['HTTP_X_GUEST_KEY' => $guestKey]);
            $gResp = $ctrl->store($gReq);
            same(200, $gResp->getStatusCode());
            $gBody = json_decode($gResp->getContent(), true);
            $gOrderId = (int) $gBody['order_id'];

            // 锁定商户库存（4->2，locked 0->2）并生成关联 merchant_orders
            $extAfterOrder = DB::table('merchant_product_exts')->where('product_id', 11)->first();
            same(2, (int) $extAfterOrder->rentable_stock);
            same(2, (int) $extAfterOrder->locked_stock);
            $mOrder = DB::table('merchant_orders')->where('bagisto_order_id', $gOrderId)->first();
            same(true, $mOrder !== null);
            same('pending_shipment', $mOrder->status);

            // 3b) 登录后凭同个 X-Guest-Key 可在 OrderController::show / guestIndex 查到该游客单含履约详情
            $GLOBALS['sc3AuthenticatedCustomer'] = 1;
            app()->instance('request', Illuminate\Http\Request::create('/api/customer/orders/'.$gOrderId, 'GET', [], [], [], ['HTTP_X_GUEST_KEY' => $guestKey]));
            $showAuthGuest = app(Webkul\Shop\Http\Controllers\API\OrderController::class)->show($gOrderId);
            same(200, $showAuthGuest->response()->getStatusCode());
            $guestListResp = app(Webkul\Shop\Http\Controllers\API\OrderController::class)->guestIndex(
                Illuminate\Http\Request::create('/api/guest-orders?id='.$gOrderId, 'GET', ['id' => $gOrderId], [], [], ['HTTP_X_GUEST_KEY' => $guestKey])
            );
            $guestListData = json_decode($guestListResp->getContent(), true);
            same('pending_shipment', $guestListData['detail']['fulfillment']['status'] ?? null);

            // 3c) 未发货时买家取消 -> 关联商户单同步取消且库存释放（2->4, locked 2->0）
            $cancelReq = Illuminate\Http\Request::create('/api/customer/orders/'.$gOrderId.'/cancel', 'POST', [], [], [], ['HTTP_X_GUEST_KEY' => $guestKey]);
            $cancelResp = app(Webkul\Shop\Http\Controllers\API\OrderController::class)->cancel($cancelReq, $gOrderId);
            same(200, $cancelResp->getStatusCode());
            same('canceled', DB::table('orders')->find($gOrderId)->status);
            same('cancelled', DB::table('merchant_orders')->find($mOrder->id)->status);
            $extAfterCancel = DB::table('merchant_product_exts')->where('product_id', 11)->first();
            same(4, (int) $extAfterCancel->rentable_stock);
            same(0, (int) $extAfterCancel->locked_stock);

            // 3d) 再次下单并在商户发货后 -> 同步 Bagisto 为 processing 且禁止买家自取消
            $gResp2 = $ctrl->store($gReq);
            same(200, $gResp2->getStatusCode());
            $gOrderId2 = (int) json_decode($gResp2->getContent(), true)['order_id'];
            $mOrder2 = DB::table('merchant_orders')->where('bagisto_order_id', $gOrderId2)->first();
            app(Webkul\Shop\Services\Merchant\MerchantTenantService::class)->shipOrder(1, (int) $mOrder2->id, [
                'carrier' => '顺丰重货',
                'tracking_no' => 'SF123456',
                'device_sn' => 'SN-G1-009',
            ]);
            same('processing', DB::table('orders')->find($gOrderId2)->status);
            $cancelBlocked = app(Webkul\Shop\Http\Controllers\API\OrderController::class)->cancel($cancelReq, $gOrderId2);
            same('ORDER_NOT_CANCELABLE', json_decode($cancelBlocked->getContent(), true)['code']);
        }
    } finally {
        Webkul\Core\Facades\Core::swap($prevCore);
        if ($hadRequest) {
            app()->instance('request', $prevRequest);
        } elseif (app()->bound('request')) {
            app()->forgetInstance('request');
        }
        if ($createdPriceIdx) {
            $schema->dropIfExists('product_price_indices');
        }
    }
}));

if (SCENE_SC3_MODE === 'mysql') {
    require __DIR__.'/scene-sc3-concurrency.php';
}
