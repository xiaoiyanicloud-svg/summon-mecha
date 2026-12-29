<?php

namespace Webkul\Shop\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\Sales\Models\Order;
use Webkul\Shop\Models\AfterSale;
use Webkul\Shop\Models\MerchantAfterSalesTicket;
use Webkul\Shop\Models\MerchantOrder;
use Webkul\Shop\Models\MerchantProductExt;
use Webkul\Shop\Models\MerchantProfile;
use Webkul\Shop\Models\MerchantShop;
use Webkul\Shop\Services\Merchant\MerchantTenantService;
use Webkul\User\Models\Admin;

class P0ClosureFixesTest extends TestCase
{
    private function createMerchantAndProduct(): array
    {
        $seller = Customer::factory()->create(['status' => 1]);
        $buyer = Customer::factory()->create(['status' => 1]);

        /** @var MerchantTenantService $svc */
        $svc = app(MerchantTenantService::class);
        $onboarded = $svc->onboard($seller, [
            'company_name'  => 'P0 Test Robotics',
            'contact_name'  => 'Tester',
            'contact_phone' => '13800001111',
            'shop_name'     => 'P0 Test Shop',
        ]);
        $shop = $onboarded['shop'];

        $ext = $svc->createProduct($shop, $seller, [
            'name'             => 'P0 Test Humanoid',
            'sku'              => 'P0-SKU-' . strtoupper(Str::random(6)),
            'fulfillment_type' => 'sale',
            'price_cents'      => 100000,
            'sellable_stock'   => 10,
        ]);
        $svc->submitForReview($shop, $seller, (int) $ext->product_id);
        $svc->reviewDecision($shop, $seller, (int) $ext->product_id, 'approve');
        $svc->putOnShelf($shop, $seller, (int) $ext->product_id);

        return [$seller, $buyer, (int) $ext->product_id];
    }

    public function test_p0_1_and_p0_2_unpaid_order_cannot_ship_until_admin_confirms_offline_payment(): void
    {
        [$seller, $buyer, $productId] = $this->createMerchantAndProduct();

        // 1. 买家下单（此时未支付，orders.status = pending）
        $orderRes = $this->actingAs($buyer, 'customer')
            ->postJson('/api/tob-order', [
                'submission_key' => (string) Str::uuid(),
                'product_id'   => $productId,
                'product_name' => 'P0 Test Humanoid',
                'price'        => 1000,
                'name'         => '张三',
                'phone'        => '13911112222',
                'city'         => '北京市 朝阳区',
                'address'      => '建国路 88 号',
                'qty'          => 1,
                'type'         => 'buy',
            ]);

        $this->assertSame(200, $orderRes->status(), (string) $orderRes->getContent());
        $orderRes->assertJsonPath('success', true);
        $bagistoOrderId = (int) $orderRes->json('order_id');
        $mOrder = MerchantOrder::query()->where('bagisto_order_id', $bagistoOrderId)->firstOrFail();

        // 2. P0-1: 未付款状态下商家强行发货必须被拦截（409 UNPAID_ORDER），主单保持 pending
        $this->actingAs($seller, 'customer')
            ->postJson("/api/merchant/orders/{$mOrder->id}/ship", [
                'carrier'     => 'SF',
                'tracking_no' => 'SF0001',
                'device_sn'   => 'SN-UNPAID-1',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'CONFLICT');

        $this->assertSame('pending', Order::query()->findOrFail($bagistoOrderId)->status);
        $this->assertSame(MerchantOrder::STATUS_PENDING_SHIPMENT, $mOrder->fresh()->status);

        // 3. P0-2: 管理员核销线下收款 -> 主单转为 processing -> 商家可正常发货
        $this->confirmReceipt($bagistoOrderId);
        $this->actingAs($seller, 'customer')
            ->postJson("/api/merchant/orders/{$mOrder->id}/ship", [
                'carrier' => 'SF', 'tracking_no' => 'SF0002', 'device_sn' => 'SN-PAID-1',
            ])->assertOk()->assertJsonPath('data.status', MerchantOrder::STATUS_SHIPPED);
    }

    private function confirmReceipt(int $orderId): void
    {
        $admin = Admin::firstOrFail();
        $reviewer = $admin->replicate(['api_token', 'remember_token']);
        $reviewer->email = 'p0-second@example.com';
        $reviewer->save();
        $id = $this->actingAs($admin, 'admin')
            ->postJson(route('admin.sales.orders.confirm_payment', $orderId), [
                'payment_ref' => 'BANK-'.$orderId, 'amount_cents' => 100000, 'occurred_at' => now()->subMinute()->toDateTimeString(),
            ])->assertOk()->assertJsonPath('data.state', 'pending')->json('data.id');
        $this->assertSame('pending', Order::findOrFail($orderId)->status);
        $this->actingAs($reviewer, 'admin')->postJson(route('admin.sales.orders.review', $id), ['decision' => 'approve'])->assertOk();
        $this->assertSame('processing', Order::findOrFail($orderId)->status);
    }

    public function test_p0_4_order_after_sale_deduplicates_and_syncs_merchant_resolution(): void
    {
        [$seller, $buyer, $productId] = $this->createMerchantAndProduct();

        $orderRes = $this->actingAs($buyer, 'customer')
            ->postJson('/api/tob-order', [
                'submission_key' => (string) Str::uuid(),
                'product_id'   => $productId,
                'product_name' => 'P0 Test Humanoid',
                'price'        => 1000,
                'name'         => '李四',
                'phone'        => '13933334444',
                'city'         => '上海市 浦东新区',
                'address'      => '张江高科 1 号',
                'qty'          => 1,
                'type'         => 'buy',
            ])->assertOk();

        $bagistoOrderId = (int) $orderRes->json('order_id');
        $this->confirmReceipt($bagistoOrderId);

        // 买家发起订单售后
        $asRes = $this->actingAs($buyer, 'customer')
            ->postJson('/api/after-sale', [
                'order_id'        => $bagistoOrderId,
                'type'            => 'repair',
                'reason_category' => 'hardware_fault',
                'detail'          => '关节电机通电后异响',
            ]);

        $asRes->assertStatus(201);
        $afterSaleId = (int) $asRes->json('data.id');

        // 应关联同一 after_sale_id
        $ticket = MerchantAfterSalesTicket::query()->where('after_sale_id', $afterSaleId)->firstOrFail();

        // P0-4 去重：买家列表只能看到 1 条记录，而不是 platform + merchant 两条重复卡
        $listRes = $this->actingAs($buyer, 'customer')->getJson('/api/after-sale')->assertOk();
        $items = $listRes->json('data');
        $forThisOrder = array_values(array_filter($items, fn ($x) => (int) ($x['order_id'] ?? 0) === $bagistoOrderId));
        $this->assertCount(1, $forThisOrder);

        // 商家核定 500 元，待财务复核后才显示实退
        $this->actingAs($seller, 'customer')
            ->postJson("/api/merchant/after-sales/{$ticket->id}/resolve", [
                'status'           => 'resolved',
                'resolution_notes' => '已更换关节模组并部分退款',
                'refund_cents'     => 50000,
            ])
            ->assertOk();

        $freshAs = AfterSale::query()->findOrFail($afterSaleId);
        $this->assertSame(AfterSale::STATUS_APPROVED, $freshAs->status);
        $funds = app(\Webkul\Shop\Services\Merchant\OrderFunds::class);
        $id = $funds->record('refund', $ticket->id, ['amount_cents' => 50000, 'payment_ref' => 'P0-REF', 'occurred_at' => now()], 5);
        $funds->review($id, true, 6);
        $this->assertSame(AfterSale::STATUS_REFUNDED, $freshAs->refresh()->status);
        $this->assertSame('已更换关节模组并部分退款', $freshAs->review_note);
    }
}
