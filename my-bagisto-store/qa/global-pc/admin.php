<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

require __DIR__.'/laravel.php';

$step = 'admin';
try {
    demand(target()['role'] === 'app', 'APP_ROLE');
    $app = launch();
    $app->make(Kernel::class)->bootstrap();
    $identity = verifyApp();
    $args = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    if (isset($args['password'])) {
        demand(! Admin::exists(), 'EXISTING_ADMIN');
        $roles = [
            'all' => Role::query()->where('permission_type', 'all')->sole(),
            'ordinary' => Role::create(['name' => '合成普通岗位', 'description' => '隔离验证',
                'permission_type' => 'custom', 'permissions' => ['dashboard']]),
        ];
        foreach ($roles as $type => $role) {
            Admin::create(['name' => 'QA '.$type, 'email' => $type.'@example.invalid',
                'password' => bcrypt($args['password']), 'role_id' => $role->id, 'status' => 1]);
        }
    }
    if (isset($args['guestOrder'])) {
        // 原订单表格取基准币金额。移动凭据样本只设置了订单币金额。
        $count = DB::table('orders')->where('id', $args['guestOrder'])->where('increment_id', 'QA-HIST-01')
            ->where('is_guest', 1)->where('grand_total', 199)->update([
                'base_grand_total' => 199, 'base_sub_total' => 199, 'sub_total' => 199,
                'base_currency_code' => 'CNY', 'channel_currency_code' => 'CNY',
                'order_currency_code' => 'CNY', 'channel_id' => 1, 'channel_name' => 'QA',
            ]);
        demand($count === 1, 'ADMIN_GUEST_FIXTURE');
        DB::table('order_payment')->insert([
            'order_id' => $args['guestOrder'], 'method' => 'cashondelivery', 'method_title' => 'Cash on Delivery',
        ]);
        $field = DB::getSchemaBuilder()->hasColumn('addresses', 'address') ? 'address' : 'address1';
        foreach (['order_billing', 'order_shipping'] as $type) {
            DB::table('addresses')->insert([
                'order_id' => $args['guestOrder'], 'address_type' => $type, 'first_name' => '合成',
                'last_name' => '访客', $field => '隔离地址', 'city' => '合成城市', 'country' => 'CN',
                'phone' => '10000000001', 'email' => 'guest@example.invalid',
            ]);
        }
    }
    $keys = ['admin.dashboard.index', 'admin.sales.orders.index', 'admin.customers.customers.index',
        'admin.reporting.sales.index', 'admin.reporting.sales.export', 'admin.account.update'];
    $map = array_replace(acl()->getRoles()->all(), config('admin_route_permissions.route_permissions', []));
    echo json_encode([
        'ok' => true, 'identity' => $identity, 'prefix' => config('app.admin_url'),
        'permissions' => array_intersect_key($map, array_flip($keys)),
        'actors' => Admin::query()->count(), 'edited' => Admin::where('name', 'QA Updated')->count(),
        'customers' => DB::table('customers')->count(),
    ], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    reportFailure($e, $step);
}
