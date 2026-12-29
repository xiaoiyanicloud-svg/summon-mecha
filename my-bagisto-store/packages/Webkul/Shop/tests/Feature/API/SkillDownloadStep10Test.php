<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Webkul\Customer\Models\Customer;
use Webkul\Shop\Http\Controllers\API\ApiErrorCode;
use Webkul\Shop\Models\OperationLog;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Models\SkillBlocklist;
use Webkul\Shop\Models\SkillEntitlement;
use Webkul\Shop\Models\SkillVersion;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;

beforeEach(function () {
    if (DB::connection()->getDatabaseName() !== 'summon_mecha_step10_test') {
        throw new LogicException('Step 10 tests require the dedicated summon_mecha_step10_test database.');
    }
    config(['skill_delivery.asset_disk' => 'step10_download_regression']);
    Storage::fake('step10_download_regression');
});

/** Standalone fixtures: no other test file needs to be loaded. */
function step10DownloadFixture(): array
{
    $token = bin2hex(random_bytes(8));
    $customer = Customer::create([
        'first_name' => 'Step10', 'last_name' => 'Download',
        'email'      => 'step10-download-'.$token.'@example.com',
        'password'   => bcrypt('step10-isolated-test'),
        'channel_id' => core()->getDefaultChannel()->id, 'status' => 1, 'is_verified' => 1,
    ]);
    $familyId = DB::table('attribute_families')->value('id');
    if (! $familyId) {
        throw new LogicException('The isolated test database must contain an attribute family.');
    }
    $productId = DB::table('products')->insertGetId([
        'sku'        => 'S10-D-'.$token, 'type' => 'simple', 'attribute_family_id' => $familyId,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $version = SkillVersion::create([
        'product_id' => $productId, 'version' => '1.0.0',
        'status'     => SkillVersion::STATUS_PUBLISHED, 'released_at' => now(),
    ]);
    $orderId = DB::table('orders')->insertGetId([
        'increment_id' => 'S10D'.$token, 'customer_id' => $customer->id,
        'status'       => 'processing', 'grand_total' => 100,
        'created_at'   => now(), 'updated_at' => now(),
    ]);
    $itemId = DB::table('order_items')->insertGetId([
        'order_id'    => $orderId, 'product_id' => $productId, 'type' => 'simple',
        'name'        => 'Step 10 download package', 'sku' => 'S10-DI-'.$token,
        'qty_ordered' => 1, 'price' => 100, 'total' => 100,
        'created_at'  => now(), 'updated_at' => now(),
    ]);
    \Webkul\Shop\Models\PaymentTransaction::create(['order_id' => $orderId, 'out_trade_no' => testUniqueNo('PAY'),
        'transaction_id' => testUniqueNo('TX'), 'gateway' => 'wechat', 'amount' => 100,
        'status' => 'paid', 'paid_at' => now()]);
    $ledger = [
        'cycle_id'      => 'step10-download-cycle', 'state' => 'pending', 'attempts' => 2,
        'lease_token'   => 'keep-this-token', 'lease_until' => now()->addMinute()->timestamp,
        'next_retry_at' => now()->addMinutes(5)->timestamp, 'reason_code' => 'TECHNICAL_EXCEPTION',
    ];
    $entitlement = SkillEntitlement::create([
        'customer_id'      => $customer->id, 'order_id' => $orderId, 'order_item_id' => $itemId,
        'product_id'       => $productId, 'skill_version_id' => $version->id,
        'delivery_channel' => 'app', 'status' => SkillEntitlement::STATUS_GRANTED,
        'license_key'      => SkillEntitlement::newLicenseKey(), 'activations' => 2, 'max_activations' => 5,
        'granted_at'       => now(),
        'meta'             => ['download_count' => 4, 'delivery_retry' => $ledger, 'unrelated' => ['keep' => true]],
    ]);
    $payload = "Step 10 private package\n".$token;
    $asset = SkillAsset::create([
        'skill_version_id' => $version->id, 'carrier_type' => SkillAsset::CARRIER_FILE,
        'file_path'        => 'step10/'.$token.'.zip', 'file_name' => 'step10.zip',
        'file_hash' => hash('sha256', $payload), 'file_size' => strlen($payload), 'sort_order' => 0,
    ]);
    Storage::disk(SkillAsset::disk())->put($asset->file_path, $payload);

    return compact('customer', 'version', 'entitlement', 'asset', 'payload');
}

it('Step 10 streams the private package and changes only download statistics', function () {
    $fixture = step10DownloadFixture();
    $entitlement = $fixture['entitlement'];
    $before = $entitlement->fresh();
    actingAs($fixture['customer'], 'customer');

    getJson(route('shop.api.skills.download', [$entitlement->id, $fixture['asset']->id]))
        ->assertOk()->assertStreamedContent($fixture['payload']);

    $after = $entitlement->fresh();
    expect($after->meta['download_count'])->toBe(5)
        ->and($after->meta['last_download_asset'])->toBe($fixture['asset']->id)
        ->and($after->meta['last_download_at'])->not->toBeEmpty()
        ->and($after->meta['delivery_retry'])->toEqual($before->meta['delivery_retry'])
        ->and($after->meta['unrelated'])->toEqual($before->meta['unrelated'])
        ->and($after->activations)->toBe(2)
        ->and($after->max_activations)->toBe(5)
        ->and($after->status)->toBe($before->status)
        ->and(OperationLog::where('action', 'skill.download')->where('target_id', $after->id)->count())->toBe(1);
});

it('Step 10 rejects invalid downloads without changing metadata or activation usage', function ($scenario, $status, $code) {
    $fixture = step10DownloadFixture();
    $entitlement = $fixture['entitlement'];
    $asset = $fixture['asset'];
    $assetId = $asset->id;
    switch ($scenario) {
        case 'revoked':
            $entitlement->update(['status' => SkillEntitlement::STATUS_REVOKED]);
            break;
        case 'expired':
            $entitlement->update(['expires_at' => now()->subMinute()]);
            break;
        case 'unpaid':
            DB::table('orders')->where('id', $entitlement->order_id)->update(['status' => 'pending']);
            break;
        case 'closed':
            DB::table('orders')->where('id', $entitlement->order_id)->update(['status' => 'closed']);
            break;
        case 'trial without order':
            $entitlement->update(['order_id' => null, 'order_item_id' => null,
                'meta'                       => array_merge($entitlement->meta, ['trial' => true]), 'expires_at' => now()->addMinutes(20)]);
            break;
        case 'missing asset':
            $assetId = 0;
            break;
        case 'non-file asset':
            $asset->update(['carrier_type' => SkillAsset::CARRIER_CLOUD_CONFIG]);
            break;
        case 'missing file':
            Storage::disk(SkillAsset::disk())->delete($asset->file_path);
            break;
        case 'another version':
            $other = SkillVersion::create(['product_id' => $entitlement->product_id, 'version' => '2.0.0']);
            $asset->update(['skill_version_id' => $other->id]);
            break;
        case 'another customer':
            $other = Customer::create([
                'first_name' => 'Other', 'last_name' => 'Download owner',
                'email'      => 'step10-other-download-'.bin2hex(random_bytes(8)).'@example.com',
                'password'   => bcrypt('step10-isolated-test'),
                'channel_id' => core()->getDefaultChannel()->id, 'status' => 1, 'is_verified' => 1,
            ]);
            $entitlement->update(['customer_id' => $other->id]);
            break;
    }
    $before = $entitlement->fresh();
    actingAs($fixture['customer'], 'customer');

    getJson(route('shop.api.skills.download', [$entitlement->id, $assetId]))
        ->assertStatus($status)->assertJsonPath('success', false)->assertJsonPath('code', $code);

    $after = $entitlement->fresh();
    expect($after->meta)->toEqual($before->meta)
        ->and($after->activations)->toBe($before->activations)
        ->and($after->status)->toBe($before->status)
        ->and(OperationLog::where('action', 'skill.download')->where('target_id', $after->id)->count())->toBe(0);
})->with([
    ['revoked', 403, ApiErrorCode::ENTITLEMENT_REVOKED],
    ['expired', 403, ApiErrorCode::ENTITLEMENT_REVOKED],
    ['unpaid', 409, ApiErrorCode::ENTITLEMENT_UNPAID],
    ['closed', 409, ApiErrorCode::ENTITLEMENT_UNPAID],
    ['trial without order', 409, ApiErrorCode::ENTITLEMENT_UNPAID],
    ['missing asset', 404, ApiErrorCode::SKILL_ASSET_NOT_FOUND],
    ['non-file asset', 404, ApiErrorCode::SKILL_ASSET_NOT_FOUND],
    ['missing file', 404, ApiErrorCode::SKILL_ASSET_FILE_MISSING],
    ['another version', 404, ApiErrorCode::SKILL_ASSET_NOT_FOUND],
    ['another customer', 404, ApiErrorCode::ENTITLEMENT_NOT_FOUND],
]);

it('Step 10 preserves download kill-switch strength semantics', function ($action, $blocked) {
    $fixture = step10DownloadFixture();
    $entitlement = $fixture['entitlement'];
    SkillBlocklist::create([
        'skill_id'   => $entitlement->product_id, 'action' => $action,
        'status'     => SkillBlocklist::STATUS_ACTIVE, 'reason' => 'Step 10 isolated regression',
        'created_by' => 'step10-test',
    ]);
    $before = $entitlement->fresh();
    actingAs($fixture['customer'], 'customer');

    $response = getJson(route('shop.api.skills.download', [$entitlement->id, $fixture['asset']->id]));
    if ($blocked) {
        $response->assertStatus(409)->assertJsonPath('code', ApiErrorCode::SKILL_BLOCKED);
        expect($entitlement->fresh()->meta)->toEqual($before->meta);
    } else {
        $response->assertOk()->assertStreamedContent($fixture['payload']);
        expect($entitlement->fresh()->meta['download_count'])->toBe(5);
    }
    expect($entitlement->fresh()->meta['delivery_retry'])->toEqual($before->meta['delivery_retry']);
})->with([
    [SkillBlocklist::ACTION_BLOCK_NEW, false],
    [SkillBlocklist::ACTION_BLOCK_ALL, true],
    [SkillBlocklist::ACTION_FORCE_UNINSTALL, true],
    [SkillBlocklist::ACTION_FORCE_ROLLBACK, true],
]);

it('P2 checks actual payment, customer report, per-item acceptance, replay, rectification and refund', function (string $result) {
    ['customer' => $customer, 'entitlement' => $e, 'asset' => $asset] = step10DownloadFixture();
    $device = \Webkul\Shop\Models\Device::create([
        'customer_id' => $customer->id, 'sn' => uniqid('P2'), 'model_code' => 'QA-model', 'bind_status' => 'bound', 'bound_at' => now(),
    ]);
    $e->update(['meta' => []]);
    $payment = DB::table('payment_transaction')->where('order_id', $e->order_id);
    $payment->update(['status' => 'pending']);
    actingAs($customer, 'customer');
    $download = route('shop.api.skills.download', [$e->id, $asset->id]);
    $confirm = route('shop.api.skills.confirm-install', $e->id);
    $bind = route('shop.api.skills.bind', $e->id);
    $accept = route('shop.api.skills.acceptance', $e->id);
    $mine = route('shop.api.skills.mine');
    getJson($mine)->assertOk()->assertJsonPath('data.0.license_key', null)->assertJsonPath('data.0.usable', false);
    getJson($download)->assertStatus(409);
    $this->putJson($bind, ['device_id' => $device->id])->assertStatus(409);
    $this->postJson($confirm)->assertStatus(409);
    $this->postJson(route('shop.api.skills.executions.trigger', $e->id))->assertStatus(409);
    expect($e->fresh()->meta)->toBe([])->and($e->fresh()->device_id)->toBeNull();

    $ticket = ['entitlement_id' => $e->id, 'reason_category' => 'unable_to_install', 'detail' => 'QA only'];
    $apply = route('shop.api.after-sale.store');
    $this->postJson($apply, $ticket)->assertStatus(422);
    $this->postJson(route('shop.api.skill-reviews.store'), ['skill_id' => $e->product_id, 'rating' => 4,
        'title' => 'QA', 'content' => 'QA only'])->assertJsonPath('code', 'SKILL_NOT_OWNED');
    $payment->update(['status' => 'paid']);
    $this->putJson($bind, ['device_id' => $device->id])->assertOk();
    $bytes = Storage::disk(SkillAsset::disk())->get($asset->file_path);
    Storage::disk(SkillAsset::disk())->put($asset->file_path, 'tampered');
    getJson($download)->assertStatus(404);
    Storage::disk(SkillAsset::disk())->put($asset->file_path, $bytes);
    getJson($download)->assertOk();
    $this->postJson($confirm)->assertOk();
    $this->postJson($confirm)->assertOk()->assertJsonPath('data.idempotent', true);
    $e->refresh();
    expect($e->activations)->toBe(3)->and($e->meta['installed_by'])->toBe('user_reported')
        ->and($e->meta['installation']['hash'])->toBe(hash('sha256', $bytes));
    $admin = \Webkul\User\Models\Admin::factory()->create(['role_id' => 1, 'status' => 1]);
    actingAs($admin, 'admin');
    $task = ['entitlement_id' => $e->id, 'criteria' => "安装包一致\n静态示例运行"];
    $this->postJson(route('admin.catalog.skills.acceptance', $e->skill_version_id), $task)->assertOk();
    $this->postJson(route('admin.catalog.skills.acceptance', $e->skill_version_id), $task)->assertStatus(422);
    actingAs($customer, 'customer');
    getJson($mine)->assertOk()->assertJsonPath('data.0.acceptance.status', 'pending');
    $payload = ['revision' => 0, 'items' => [['result' => 'pass', 'evidence' => 'QA-file']]];
    $this->postJson($accept, $payload)->assertStatus(422);
    $payload['items'][] = ['result' => 'rectify', 'evidence' => 'QA-run-1'];
    $this->postJson($accept, $payload)->assertOk()->assertJsonPath('data.status', 'rectify');
    $this->postJson($accept, $payload)->assertOk()->assertJsonCount(1, 'data.reports');
    $payload['items'][1] = ['result' => $result, 'evidence' => 'QA-run-2'];
    $this->postJson($accept, $payload)->assertStatus(422);
    $payload['revision'] = 1;
    $this->postJson($accept, $payload)->assertOk()->assertJsonPath('data.status', $result)->assertJsonCount(2, 'data.reports');
    expect($e->fresh()->meta['acceptance']['reports'][1]['customer_id'])->toBe($customer->id)
        ->and(DB::table('orders')->find($e->order_id)->status)->toBe('processing')
        ->and($payment->value('status'))->toBe('paid')
        ->and(DB::table('refund_items')->where('order_item_id', $e->order_item_id)->count())->toBe(0);
    if ($result === 'reject') {
        $this->postJson($apply, $ticket)->assertStatus(201)->assertJsonPath('data.policy_basis', 'activated')
            ->assertJsonPath('data.status', \Webkul\Shop\Models\AfterSale::STATUS_REVIEWING);
        $this->postJson($apply, $ticket)->assertStatus(422);
        $case = \Webkul\Shop\Models\AfterSale::where('entitlement_id', $e->id)->sole();
        expect((int) $case->order_item_id)->toBe((int) $e->order_item_id)->and($payment->value('status'))->toBe('paid');
    }
    DB::table('order_items')->where('id', $e->order_item_id)->update(['qty_refunded' => 1]);
    getJson($download)->assertStatus(409);
    $this->postJson($confirm)->assertStatus(409);
    $this->postJson($accept, $payload)->assertStatus(422);
})->with(['pass', 'reject']);

it('P2 HTTP 内部登记到管理员复核再到客户查验，换包失效', function () {
    ['customer' => $customer, 'version' => $v, 'asset' => $asset] = step10DownloadFixture();
    $code = uniqid('QA-model-');
    $model = DB::table('device_model')->insertGetId(['model_code' => $code, 'model_name' => 'QA only', 'brand' => 'QA']);
    $v->update(['compatibility' => ['models' => [['model' => $code, 'min_firmware' => '1.0']]],
        'delivery_channels' => ['manual']]);
    $device = \Webkul\Shop\Models\Device::create(['customer_id' => $customer->id, 'sn' => uniqid('QA'),
        'model_code' => $code, 'firmware_version' => '1.0', 'bind_status' => 'bound', 'bound_at' => now()]);
    $b = \Webkul\Shop\Models\DeviceBinding::create(['did' => uniqid('did_p2_'), 'sn' => $device->sn,
        'source' => 'agent', 'model_id' => $model, 'owner_customer_id' => $customer->id,
        'devices_id' => $device->id, 'bind_status' => 'bound', 'bound_at' => now(),
        'meta' => ['capability_snapshot' => ['model_code' => $code, 'firmware_version' => '1.0', 'sdk_version' => '1.0']]]);
    $device->binding_id = $b->id;
    $device->save();
    config(['skill_delivery.upload_key' => 'isolated-qa-key']);
    $headers = ['X-Internal-Key' => 'isolated-qa-key'];
    $url = route('shop.api.skill-supply.compatibility-evidence.store', $v->id);
    $input = ['asset_id' => $asset->id, 'model_code' => $code, 'source' => 'device',
        'device_did' => $b->did, 'result' => 'match', 'evidence_type' => 'install',
        'firmware_version' => '1.0', 'sdk_version' => '1.0'];
    $this->postJson($url, $input)->assertStatus(401);
    $this->postJson($url, $input + ['verified_by' => 'admin:1'], $headers)->assertStatus(422);
    $this->postJson($url, $input, $headers)->assertStatus(201);
    $proof = \Webkul\Shop\Models\SkillCompatibilityEvidence::where('asset_id', $asset->id)->sole();
    expect($proof->verified_by)->toBe('internal:key');
    actingAs($customer, 'customer');
    $check = route('shop.api.skills.compatibility', ['productId' => $v->product_id, 'device_id' => $device->id]);
    getJson($check)->assertOk()->assertJsonPath('data.adaptation_status', 'needs_confirmation');
    $admin = \Webkul\User\Models\Admin::factory()->create(['role_id' => 1, 'status' => 1]);
    actingAs($admin, 'admin');
    $review = route('admin.catalog.skills.evidence.review', $proof->id);
    $body = ['task_no' => 'ISOLATED-QA', 'scope' => '软件测试', 'reference' => 'QA-only',
        'expires_at' => now()->addDay()->toDateTimeString(), 'distribution_confirmed' => true];
    $this->postJson($review, $body)->assertStatus(422);
    $this->postJson($review, $body + ['independent_install' => true])->assertOk();
    actingAs($customer, 'customer');
    getJson($check)->assertOk()->assertJsonPath('data.adaptation_status', 'verified_match');
    // A seller's self-test requires the actual original request and a separate reviewer.
    $v->forceFill(['seller_id' => 7])->save();
    $proof->delete();
    $proof = $proof->replicate();
    $proof->forceFill(['verified_by' => 'seller:7', 'independent_review' => null,
        'test_context' => ['origin' => 'developer', 'steps' => 'QA steps', 'limits' => 'QA only', 'request_no' => 'SR-P2-QA']])->save();
    $review = route('admin.catalog.skills.evidence.review', $proof->id);
    actingAs($admin, 'admin');
    $this->postJson($review, $body + ['independent_install' => true])->assertStatus(422);
    $requestId = DB::table('scene_requests')->insertGetId(['request_no' => 'SR-P2-QA',
        'source' => 'robot', 'revision_no' => 1, 'consent_version' => 'qa', 'customer_id' => $customer->id]);
    $this->postJson($review, $body + ['independent_install' => true])->assertOk();
    expect($proof->fresh()->independent_review['request_id'])->toBe($requestId);
    actingAs($customer, 'customer');
    getJson($check)->assertOk()->assertJsonPath('data.adaptation_status', 'verified_match');
    DB::table('scene_requests')->where('id', $requestId)->update(['revision_no' => 2]);
    getJson($check)->assertOk()->assertJsonPath('data.adaptation_status', 'needs_confirmation');
    DB::table('scene_requests')->where('id', $requestId)->update(['revision_no' => 1]);
    Storage::disk(SkillAsset::disk())->put($asset->file_path, 'changed');
    getJson($check)->assertOk()->assertJsonPath('data.adaptation_status', 'needs_confirmation');
});
