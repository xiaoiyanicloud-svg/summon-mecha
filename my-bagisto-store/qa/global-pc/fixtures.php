<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Webkul\Customer\Models\Customer;
use Webkul\Faker\Helpers\Product;

require __DIR__.'/laravel.php';

$step = 'open';
try {
    demand(target()['role'] === 'app', 'APP_ROLE');
    $app = launch();
    $app->make(Kernel::class)->bootstrap();
    $identity = verifyApp();
    $args = json_decode(stream_get_contents(STDIN) ?: '{}', true, 8, JSON_THROW_ON_ERROR);
    $step = $argv[1] ?? 'counts';
    if ($step === 'fixtures') {
        demand(DB::table('orders')->count() === 0 && ! DB::table('customers')->exists(), 'NONEMPTY');
        demand(config('payment_gateways.require_login_for_order') === true, 'LOGIN_BASELINE');
        $step = 'customer';
        $customer = Customer::create([
            'first_name' => '合成', 'last_name' => '甲', 'email' => 'case01@example.invalid',
            'password' => bcrypt($args['password']), 'channel_id' => 1, 'customer_group_id' => 1,
            'status' => 1, 'is_verified' => 1,
        ]);
        $step = 'product';
        fake()->seed(8101);
        $product = (new Product(['attribute_value' => [
            'name' => ['text_value' => '合成测试机甲', 'locale' => app()->getLocale()],
            'price' => ['float_value' => 125], 'sku' => ['text_value' => 'QA-BASE-501'],
            'url_key' => ['text_value' => 'qa-base-501', 'locale' => app()->getLocale()],
        ]]))->getSimpleProductFactory()->create(['sku' => 'QA-BASE-501']);
        DB::table('product_inventories')->where('product_id', $product->id)->update(['qty' => 8]);
        $step = 'guest';
        $guest = DB::table('orders')->insertGetId([
            'increment_id' => 'QA-HIST-01', 'customer_id' => null, 'is_guest' => 1,
            'guest_key' => $args['guest'], 'status' => 'pending', 'grand_total' => 199,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $values = ['product' => $product->id, 'customer' => $customer->id, 'guestOrder' => $guest];
    } elseif ($step === 'counts') {
        $values = [];
        foreach (['orders', 'order_submissions', 'payment_transaction', 'cooperation_applications',
            'skill_entitlements', 'device_binding', 'deploy_task', 'scene_requests', 'jobs'] as $table) {
            if (DB::getSchemaBuilder()->hasTable($table)) {
                $values[$table] = DB::table($table)->count();
            }
        }
        $values['stock'] = (int) DB::table('product_inventories')->sum('qty');
        $values['reserved'] = (int) DB::table('product_ordered_inventories')->sum('qty');
        $values['statuses'] = DB::table('orders')->orderBy('id')->pluck('status')->all();
    } else {
        demand(false, 'UNKNOWN_TASK');
    }
    echo json_encode(['ok' => true, 'identity' => $identity, 'values' => $values], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    reportFailure($e, $step);
}
