<?php

namespace Webkul\Shop\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\Customer\Models\Customer;
use Webkul\Shop\Services\Merchant\MerchantTenantService;

class P1ClosureFixesTest extends TestCase
{
    public function test_p1_3_logged_in_customer_can_attach_guest_order_to_support_ticket(): void
    {
        config(['payment_gateways.require_login_for_order' => false]);
        $seller = Customer::factory()->create(['status' => 1]);
        $buyer = Customer::factory()->create(['status' => 1]);

        /** @var MerchantTenantService $svc */
        $svc = app(MerchantTenantService::class);
        $onboarded = $svc->onboard($seller, [
            'company_name'  => 'P1 Test Robotics',
            'contact_name'  => 'Tester',
            'contact_phone' => '13800002222',
            'shop_name'     => 'P1 Test Shop',
        ]);
        $shop = $onboarded['shop'];

        $ext = $svc->createProduct($shop, $seller, [
            'name'             => 'P1 Test Robot',
            'sku'              => 'P1-SKU-' . strtoupper(Str::random(6)),
            'fulfillment_type' => 'sale',
            'price_cents'      => 200000,
            'sellable_stock'   => 5,
        ]);
        $svc->submitForReview($shop, $seller, (int) $ext->product_id);
        $svc->reviewDecision($shop, $seller, (int) $ext->product_id, 'approve');
        $svc->putOnShelf($shop, $seller, (int) $ext->product_id);

        $guestKey = 'guest_' . Str::random(24);

        // 1. 游客下单（未登录，仅带 X-Guest-Key）
        $orderRes = $this->withHeader('X-Guest-Key', $guestKey)
            ->postJson('/api/tob-order', [
                'submission_key' => (string) Str::uuid(),
                'product_id'   => $ext->product_id,
                'product_name' => 'P1 Test Robot',
                'price'        => 2000,
                'name'         => '游客用户',
                'phone'        => '13955556666',
                'city'         => '深圳市 南山区',
                'address'      => '科技园 1 号',
                'qty'          => 1,
                'type'         => 'buy',
            ])
            ->assertOk();

        $guestOrderId = (int) $orderRes->json('order_id');

        // 2. 用户登录后携带同一 X-Guest-Key 对该游客单发起客服工单，不应被 422 拒绝
        $ticketRes = $this->actingAs($buyer, 'customer')
            ->withHeader('X-Guest-Key', $guestKey)
            ->postJson('/api/tickets', [
                'category'    => 'payment',
                'content'     => '咨询这笔游客订单的线下对公付款流程',
                'attachments' => [
                    [
                        'type'         => 'order',
                        'order_id'     => $guestOrderId,
                        'increment_id' => (string) $orderRes->json('increment_id'),
                        'name'         => 'P1 Test Robot',
                        'price'        => '2000',
                        'status_label' => '待付款',
                    ],
                ],
            ]);

        $ticketRes->assertStatus(201);

        // 3. 验证另一个不持有该 guest_key 的账号仍然无法越权关联该订单
        $otherUser = Customer::factory()->create(['status' => 1]);
        $this->actingAs($otherUser, 'customer')
            ->withHeader('X-Guest-Key', 'guest_other_' . Str::random(16))
            ->postJson('/api/tickets', [
                'category'    => 'payment',
                'content'     => '尝试越权关联他人订单',
                'attachments' => [
                    [
                        'type'     => 'order',
                        'order_id' => $guestOrderId,
                        'name'     => 'P1 Test Robot',
                    ],
                ],
            ])
            ->assertStatus(422);
    }
}
