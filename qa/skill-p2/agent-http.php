<?php
// Local test router. Every request uses the real API kernel inside a rolled-back transaction.
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'testing' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1'
    || $_SERVER['REQUEST_URI'] !== '/api/agent/entitlement/check' || ! getenv('P2_TEST_TOKEN')
    || ! hash_equals(getenv('P2_TEST_TOKEN'), $_SERVER['HTTP_X_AGENT_KEY'] ?? '')) {
    http_response_code(404);
    exit;
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::capture();
$app->instance('request', $request);
$kernel->bootstrap();
if (! app()->environment('testing') || DB::selectOne('select database() db')->db !== 'summon_mecha_step10_test'
    || (int) DB::selectOne('select @@port p')->p !== 33427) {
    abort(403);
}
config(['deploy_gateways.agent_key' => getenv('P2_TEST_TOKEN'), 'queue.default' => 'array']);
DB::beginTransaction();
try {
    $owner = Webkul\Customer\Models\Customer::factory()->create()->id;
    $device = Webkul\Shop\Models\Device::create(['sn' => 'QA-local-'.uniqid(), 'customer_id' => $owner, 'bind_status' => 'bound']);
    $b = Webkul\Shop\Models\DeviceBinding::create(['did' => 'QA-local-P2', 'sn' => $device->sn, 'source' => 'agent',
        'owner_customer_id' => $owner, 'devices_id' => $device->id, 'bind_status' => 'bound', 'bound_at' => now()]);
    $device->binding_id = $b->id;
    $device->save();
    foreach ([101, 102, 103] as $id) {
        $start = now()->subSeconds($id === 102 ? 1200 : 10);
        DB::table('skill_entitlements')->insert(['id' => $id, 'customer_id' => $owner, 'product_id' => 901,
            'device_id' => $device->id, 'skill_version_id' => 19, 'delivery_channel' => 'agent',
            'granted_at' => $start, 'expires_at' => $start->copy()->addMinutes(20), 'status' => 'active',
            'revoked_at' => $id === 103 ? now() : null, 'meta' => json_encode(['trial' => true, 'bound_did' => $b->did])]);
    }
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
} finally {
    DB::rollBack();
}
$response->send();
