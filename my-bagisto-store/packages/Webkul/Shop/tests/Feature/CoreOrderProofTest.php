<?php

namespace Webkul\Shop\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\User\Models\Admin;
use Webkul\Shop\Models\MerchantProductExt;
use Webkul\Shop\Services\Merchant\OrderFunds;
use Webkul\Shop\Services\Merchant\MerchantTenantService;

class CoreOrderProofTest extends TestCase
{
    protected function createTestCustomer(string $prefix = 'user'): Customer
    {
        $uniq = uniqid($prefix.'_', true);

        return Customer::query()->create([
            'first_name'        => '测试',
            'last_name'         => $prefix,
            'email'             => $uniq.'@example.com',
            'password'          => Hash::make('Secret123!'),
            'status'            => 1,
            'is_verified'       => 1,
            'customer_group_id' => 1,
            'channel_id'        => 1,
        ]);
    }

    public function test_buyer_merchant_and_cashier_share_the_same_order(): void
    {
        $this->assertSame('summon_mecha_step10_test', DB::connection()->getDatabaseName());
        $tenant = app(MerchantTenantService::class);
        $buyer = $this->createTestCustomer('p0_buyer');
        foreach ([1, 2] as $n) {
            $owner = $owners[$n] = $this->createTestCustomer("p0_owner$n");
            $shop = $shops[$n] = $tenant->onboard($owner->id, [
                'company_name' => "核对测试$n", 'shop_name' => "核对测试店$n",
                'contact_name' => '测试', 'contact_phone' => "1370000888$n",
                'business_types' => ['sale_robot', 'rental_robot'], 'timezone' => 'Asia/Shanghai',
            ])['shop'];
            $product = $this->actingAs($owner, 'customer')->postJson('/api/merchant/products', [
                'name' => "测试设备$n", 'sku' => 'P0-TEST-'.$n, 'product_type' => 'sale_robot',
                'fulfillment_type' => 'sale', 'price_cents' => 10000, 'sellable_stock' => 4,
            ]);
            $product->assertOk();
            $pid = $ids[$n] = $product->json('data.product_id');
            $this->postJson("/api/merchant/products/$pid/submit-review", ['auto_approve' => false])->assertOk();
            $this->postJson("/api/merchant/products/$pid/review-decision", ['decision' => 'approve'])->assertOk();
            $this->postJson("/api/merchant/products/$pid/on-shelf")->assertOk();
        }
        $this->actingAs($buyer, 'customer');
        $input = ['type' => 'buy', 'name' => '测试客户', 'phone' => '13800001111', 'city' => '杭州', 'address' => '测试地址',
            'submission_key' => 'checkout-p0-001'];
        $this->postJson('/api/tob-order', ['submission_key' => null, 'product_id' => $pid, 'qty' => 1] + $input)
            ->assertStatus(422);
        $this->postJson('/api/tob-order', $input + ['product_id' => $pid, 'qty' => 1, 'price' => 1])
            ->assertStatus(409)->assertJsonPath('code', 'PRICE_CHANGED')->assertJsonPath('unit_price', 100);
        $input['items'] = [['product_id' => $ids[1], 'qty' => 1], ['product_id' => $ids[2], 'qty' => 1]];
        $stock = fn () => (int) DB::table('merchant_product_exts')->whereIn('product_id', $ids)->sum('locked_stock');
        $fail = true;
        \Webkul\Shop\Models\MerchantOrder::creating(function ($order) use (&$fail, $ids) {
            if ($fail && $order->product_id == $ids[2]) {
                throw new \RuntimeException('P0 failure after first line');
            }
        });
        $this->postJson('/api/tob-order', $input)->assertStatus(500);
        $this->assertSame(0, $stock());
        $this->assertSame(0, DB::table('orders')->where('customer_id', $buyer->id)->count());
        $fail = false;
        $created = $this->postJson('/api/tob-order', $input)->assertOk();
        $oid = $created->json('order_id');
        $this->assertSame(200.0, (float) $created->json('grand_total'));
        $this->postJson('/api/tob-order', $input)->assertOk()->assertJsonPath('order_id', $oid);
        $this->postJson('/api/tob-order', ['address' => '其他地址'] + $input)->assertStatus(409);
        $this->assertSame(2, $stock());
        $lines = DB::table('merchant_orders')->where('bagisto_order_id', $oid)->get()->keyBy('product_id');
        $this->assertCount(2, $lines);
        $first = $lines[$ids[1]]->id;
        $second = $lines[$ids[2]]->id;
        $this->actingAs($owners[1], 'customer')->postJson("/api/merchant/orders/$first/complete")->assertStatus(409);
        $admin = Admin::firstOrFail();
        $reviewer = $admin->replicate(['api_token', 'remember_token']);
        $reviewer->email = 'review-p0@example.com';
        $reviewer->save();
        $url = route('admin.sales.orders.confirm_payment', $oid);
        $cash = ['amount_cents' => 20000, 'occurred_at' => now()->subMinute()->toDateTimeString(), 'payment_ref' => 'RECEIPT-P0'];
        $this->actingAs($admin, 'admin');
        $this->postJson($url, [])->assertStatus(422);
        $this->postJson($url, ['amount_cents' => 1] + $cash)->assertStatus(422);
        $id = $this->postJson($url, $cash)->assertOk()->assertJsonPath('data.state', 'pending')->json('data.id');
        $review = route('admin.sales.orders.review', $id);
        $this->postJson($review, ['decision' => 'approve'])->assertStatus(422);
        $this->assertSame('pending', DB::table('orders')->find($oid)->status);
        $this->actingAs($buyer, 'customer')->postJson(route('shop.api.customers.orders.cancel', $oid))->assertJsonPath('code', 'ORDER_NOT_CANCELABLE');
        $this->getJson(route('shop.api.customers.orders.show', $oid))->assertOk()
            ->assertJsonPath('data.payment_reviewing', true)->assertJsonPath('data.payment_confirmed', false);
        $this->actingAs($reviewer, 'admin')->postJson($review, ['decision' => 'approve'])->assertOk();
        $this->postJson(route('admin.sales.orders.cancel', $oid))->assertStatus(422);
        $this->assertSame('processing', DB::table('orders')->find($oid)->status);
        foreach ([1 => $first, 2 => $second] as $n => $line) {
            $this->actingAs($owners[$n], 'customer')->postJson("/api/merchant/orders/$line/ship", ['tracking_no' => "TEST-$n"])->assertOk();
            $this->postJson("/api/merchant/orders/$line/complete")->assertStatus(409);
            $this->postJson("/api/merchant/orders/$line/handover", ['handover_ref' => "SIGN-$n"])->assertOk();
            $this->postJson("/api/merchant/orders/$line/complete")->assertOk();
            $this->assertSame(2 - $n, $stock());
            $bucket = $n === 1 ? 'active' : 'completed';
            $this->actingAs($buyer, 'customer')->getJson(route('shop.api.customers.orders.index', ['status' => $bucket]))
                ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('counts.'.$bucket, 1)
                ->assertJsonPath('data.0.fulfillment_status', $n === 1 ? 'partial' : 'completed');
            $this->getJson(route('shop.api.customers.orders.show', $oid))->assertOk()
                ->assertJsonPath('data.payment_confirmed', true)->assertJsonCount(2, 'data.fulfillment_lines')
                ->assertJsonPath('data.fulfillment.status', $n === 1 ? 'partial' : 'completed');
            $this->assertSame($n === 1 ? 'processing' : 'completed', DB::table('orders')->find($oid)->status);
        }
        $items = DB::table('order_items')->where('order_id', $oid)->pluck('id', 'product_id');
        $request = ['order_id' => $oid, 'reason_category' => '质量', 'detail' => '申请部分退款', 'type' => 'refund'];
        $this->actingAs($buyer, 'customer')->postJson('/api/after-sale', $request)->assertStatus(422);
        $this->postJson('/api/after-sale', $request + ['order_item_id' => $items[$ids[1]], 'qty' => 2])->assertStatus(422);
        foreach ([2, 1] as $n) {
            $this->postJson('/api/after-sale', $request + ['order_item_id' => $items[$ids[$n]]])->assertSuccessful();
        }
        $ticket = DB::table('merchant_after_sales_tickets')->where('merchant_order_id', $second)->first();
        $this->assertSame($items[$ids[2]], DB::table('after_sale')->find($ticket->after_sale_id)->order_item_id);
        $this->actingAs($owners[2], 'customer')->postJson("/api/merchant/after-sales/$ticket->id/resolve", [
            'status' => 'resolved', 'refund_cents' => 2000, 'resolution_notes' => '同意退二十元',
        ])->assertOk();
        $this->actingAs($buyer, 'customer')->getJson('/api/after-sale')->assertOk()
            ->assertJsonFragment(['status' => 'approved', 'refund_amount' => 20, 'refunded_amount' => 0]);
        $refund = ['kind' => 'refund', 'subject_id' => $ticket->id, 'amount_cents' => 2000, 'payment_ref' => 'REFUND-P0'] + $cash;
        $record = $this->actingAs($admin, 'admin')->postJson(route('admin.sales.orders.record'), $refund)->assertOk()->json('data.id');
        $this->actingAs($reviewer, 'admin')->postJson(route('admin.sales.orders.review', $record), ['decision' => 'approve'])->assertOk();
        $this->actingAs($buyer, 'customer')->getJson('/api/after-sale')->assertJsonFragment(['status' => 'refunded', 'refunded_amount' => 20]);
        $bill = $tenant->createSettlement($shops[2], $owners[2]);
        $this->assertSame(7500, $bill->net_amount_cents);
        $this->assertSame(7500, $bill->items->sum('net_cents'));
        $tenant->confirmSettlement($shops[2], $owners[2], $bill->id);
        $late = $tenant->createAfterSalesTicket($shops[2], $owners[2], [
            'product_id' => $ids[2], 'merchant_order_id' => $second, 'reason' => '出账后追加退款',
            'ticket_type' => 'return_refund',
        ]);
        $resolve = "/api/merchant/after-sales/$late->id/resolve";
        $this->actingAs($owners[2], 'customer')->postJson($resolve, ['status' => 'resolved', 'refund_cents' => 8001])->assertStatus(409);
        $this->postJson($resolve, ['status' => 'resolved', 'refund_cents' => 500])->assertOk();
        $this->actingAs($admin, 'admin')->postJson(route('admin.sales.orders.record'), [
            'kind' => 'refund', 'subject_id' => $late->id, 'amount_cents' => 500,
        ] + $cash)->assertStatus(422);
        $funds = app(OrderFunds::class);
        $rid = $funds->record('refund', $late->id, ['amount_cents' => 500, 'payment_ref' => 'LATE'] + $cash, $admin->id);
        $funds->review($rid, true, $reviewer->id);
        $funds->review($rid, true, $reviewer->id);
        $this->assertSame(-500, (int) DB::table('merchant_settlement_adjustments')->where('settlement_id', $bill->id)->sum('amount_cents'));
        $this->postJson(route('admin.sales.orders.record'), [
            'kind' => 'payout', 'subject_id' => $bill->id, 'amount_cents' => 7500, 'payment_ref' => 'BAD-PAYOUT',
        ] + $cash)->assertStatus(422);
        $payout = $funds->record('payout', $bill->id, ['amount_cents' => 7000, 'payment_ref' => 'PAYOUT'] + $cash, $admin->id);
        $funds->review($payout, true, $reviewer->id);
        $this->assertSame('paid', $bill->refresh()->status);
        $this->actingAs($owners[2], 'merchant')->get('/merchant/settlements')
            ->assertOk()->assertSee('已核销付款')->assertSee('70.00');
        $this->assertSame('75.00', $tenant->dashboardMetrics($shops[2])['net_sales']['value']);
        $this->assertSame(0, $tenant->dashboardMetrics($shops[2])['settlement_pending_cents']['value']);

        $approval = ['approval_ref' => 'TEST-NEGOTIATED', 'customer_id' => $buyer->id,
            'sku_id' => $lines[$pid]->sku_id, 'mode' => 'buy', 'qty' => 1, 'days' => 1,
            'unit_cents' => 8800, 'expires_at' => now()->addDay()->toDateTimeString()];
        $this->actingAs($admin, 'admin')->postJson(route('admin.sales.orders.price'), $approval)->assertOk();
        unset($input['items']);
        $input = ['product_id' => $pid, 'price' => 88, 'qty' => 1, 'approval_ref' => $approval['approval_ref'],
            'submission_key' => 'new-quote-order-001'] + $input;
        $this->actingAs($owners[1], 'customer')->postJson('/api/tob-order', $input)->assertStatus(409);
        $this->actingAs($buyer, 'customer')->postJson('/api/tob-order', ['qty' => 2] + $input)->assertStatus(409);
        $this->travel(2)->days();
        $this->postJson('/api/tob-order', $input)->assertStatus(409);
        $this->travelBack();
        $negotiated = $this->postJson('/api/tob-order', $input)->assertOk()->assertJsonPath('grand_total', 88)->json('order_id');
        $this->postJson('/api/tob-order', ['submission_key' => 'new-quote-order-002'] + $input)->assertStatus(409);
        $this->postJson(route('shop.api.customers.orders.cancel', $negotiated))->assertJsonPath('success', true);
        $this->assertSame(0, $stock());
        $this->actingAs($admin, 'admin')->postJson(route('admin.sales.orders.confirm_payment', $negotiated), [
            'amount_cents' => 8800, 'payment_ref' => 'LATE-RECEIPT',
        ] + $cash)->assertOk()->assertJsonPath('data.state', 'exception');
        $this->assertSame('canceled', DB::table('orders')->find($negotiated)->status);
        $this->assertSame(0, $stock());
    }

    public function test_admin_finance_page(): void
    {
        $admin = Admin::firstOrFail();
        $this->actingAs($admin, 'admin')->get(route('admin.sales.orders.funds'))->assertOk()->assertSee('线下收支核对');
    }

    public function test_two_unit_tiered_rental_with_separate_returns_and_repair(): void
    {
        $owner = $this->createTestCustomer('units');
        $service = app(MerchantTenantService::class);
        $shop = $service->onboard($owner->id, [
            'company_name' => '分批测试', 'shop_name' => '分批测试店', 'contact_name' => '测试',
            'contact_phone' => '13700008884', 'business_types' => ['rental_robot'], 'timezone' => 'Asia/Shanghai',
        ])['shop'];
        $pid = $this->actingAs($owner, 'customer')->postJson('/api/merchant/products', [
            'name' => '两台租赁', 'sku' => 'UNIT-R', 'product_type' => 'rental_robot',
            'fulfillment_type' => 'rental', 'price_cents' => 10000, 'daily_rent_cents' => 10000,
            'deposit_cents' => 2000, 'rentable_stock' => 2,
        ])->assertOk()->json('data.product_id');
        $plan = $service->upsertRentalPlan($shop, $owner, [
            'product_id' => $pid, 'name' => '七日阶梯', 'period_unit' => 'day', 'min_days' => 2, 'max_days' => 30,
            'price_tiers' => [['min_days' => 7, 'daily_cents' => 8500]], 'base_price_cents' => 10000,
            'deposit_rule' => ['mode' => 'full', 'deposit_cents' => 2000],
        ]);
        $order = $service->createOrder($shop, $owner, [
            'product_id' => $pid, 'qty' => 2, 'rental_days' => 7, 'rental_plan_id' => $plan->id,
            'buyer_name' => '测试', 'fulfillment_type' => 'rental',
        ]);
        $this->assertSame(119000, $order->subtotal_cents);
        $this->assertSame(4000, $order->deposit_cents);
        $this->actingAs(Admin::firstOrFail(), 'admin')->postJson(route('admin.sales.orders.contract'), [
            'line_id' => $order->id, 'contract_no' => 'TEST-SIGNED', 'signed_at' => now()->subMinute()->toDateTimeString(),
        ])->assertOk();
        $this->assertSame('signed', $order->refresh()->contract_status);
        $this->assertFalse($service->formatOrderItem($order)['payment_confirmed']);
        $funds = app(OrderFunds::class);
        foreach (['merchant' => 119000, 'deposit' => 4000] as $kind => $amount) {
            $id = $funds->record($kind, $order->id, ['payment_ref' => "UNIT-$kind", 'amount_cents' => $amount, 'occurred_at' => now()], 11);
            $funds->review($id, true, 12);
        }
        $uri = "/api/merchant/orders/$order->id";
        $this->postJson("$uri/ship", ['tracking_no' => 'X', 'device_sn' => 'A01,A01'])->assertStatus(422);
        $this->postJson("$uri/ship", ['tracking_no' => 'X', 'device_sn' => 'A01,B02'])->assertOk();
        $this->postJson("$uri/handover", ['handover_ref' => 'SIGNED-2'])->assertOk();
        $this->postJson("$uri/return", ['serials' => 'A01', 'return_tracking_no' => 'R1'])->assertOk();
        $this->postJson("$uri/inspect", ['serials' => 'B02', 'inspection_result' => 'passed'])->assertStatus(409);
        $this->postJson("$uri/inspect", ['serials' => 'A01', 'inspection_result' => 'passed'])->assertOk()->assertJsonPath('data.status', 'in_use');
        $this->postJson("$uri/return", ['serials' => 'A01'])->assertStatus(409);
        $stock = function (int $available, int $locked, int $repair) use ($pid) {
            foreach (['merchant_product_exts', 'merchant_product_skus'] as $table) {
                $row = DB::table($table)->where('product_id', $pid)->first();
                $this->assertSame([$available, $locked, $repair], [$row->rentable_stock, $row->locked_stock, $row->maintenance_stock]);
            }
        };
        $stock(1, 1, 0);
        $this->postJson("$uri/return", ['serials' => 'B02', 'return_tracking_no' => 'R2'])->assertOk();
        $this->postJson("$uri/inspect", ['serials' => 'B02', 'inspection_result' => 'major_damage', 'damage_deduct_cents' => 500])
            ->assertOk()->assertJsonPath('data.refund_deposit_cents', 3500);
        $stock(1, 0, 1);
        $this->putJson("/api/merchant/inventory/$pid", ['action_type' => 'maintenance_release', 'qty' => 1])->assertStatus(409);
        $ticket = DB::table('merchant_after_sales_tickets')->where('merchant_order_id', $order->id)->sole();
        $this->assertSame('B02', $ticket->device_sn);
        for ($i = 0; $i < 2; ++$i) {
            $service->resolveAfterSalesTicket($shop, $owner, $ticket->id, ['status' => 'resolved', 'release_maintenance_stock' => true]);
            $stock(2, 0, 0);
        }
        $this->assertSame(0, DB::table('merchant_order_devices')->where('merchant_order_id', $order->id)->whereNotNull('occupied_serial')->count());
        $this->actingAs(Admin::firstOrFail(), 'admin')->postJson(route('admin.sales.orders.record'), [
            'kind' => 'deposit_return', 'subject_id' => $order->id, 'amount_cents' => 3500,
            'payment_ref' => 'EARLY-RETURN', 'occurred_at' => now()->subMinute()->toDateTimeString(),
        ])->assertStatus(422);
        foreach (['deduction' => 500, 'deposit_return' => 3500] as $kind => $amount) {
            $id = $funds->record($kind, $order->id, ['payment_ref' => 'CLOSE-'.$kind, 'amount_cents' => $amount, 'occurred_at' => now()], 11);
            $funds->review($id, true, 12);
        }
        $service->completeOrder($shop, $owner, $order->id);
        $this->assertSame(0, $service->dashboardMetrics($shop)['deposit_in_custody']['cents']);
        $this->assertSame(113525, $service->createSettlement($shop, $owner)->net_amount_cents);
    }

    public function test_scene_protocol_never_enters_ordinary_payment(): void
    {
        $customer = $this->createTestCustomer('scene-guard');
        $oid = DB::table('orders')->insertGetId([
            'customer_id' => $customer->id, 'increment_id' => uniqid('SC'), 'status' => 'pending',
            'order_type' => 'plan', 'grand_total' => 100, 'order_currency_code' => 'CNY',
        ]);
        $this->actingAs($customer, 'customer')->postJson(route('shop.api.payment.create', $oid))->assertOk();
        DB::table('order_items')->insert(['order_id' => $oid, 'sku' => 'QA-SC3', 'name' => 'QA', 'type' => 'simple',
            'additional' => json_encode(['scene' => ['protocol' => 'scene-sc3-v1']])]);
        $this->postJson(route('shop.api.payment.create', $oid))->assertStatus(409)->assertJsonPath('code', 'SCENE_OFFLINE_ONLY');
        $this->actingAs(Admin::firstOrFail(), 'admin')->postJson(route('admin.sales.orders.confirm_payment', $oid), [
            'amount_cents' => 10000, 'payment_ref' => 'SCENE-DENY', 'occurred_at' => now()->subMinute()->toDateTimeString(),
        ])->assertStatus(422);
        $this->assertSame('pending', DB::table('orders')->find($oid)->status);
    }
}
