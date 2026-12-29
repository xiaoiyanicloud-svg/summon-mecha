<?php

namespace Webkul\Shop\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webkul\Sales\Models\OrderProxy;
use Webkul\Shop\Services\Payment\PaymentManager;

/**
 * 支付下单(v3.4 步骤 4)。
 *
 * ⚠ 资质未就绪:默认网关 = mock(见 config/payment_gateways.php)。
 *   **不是"改一行 default 就活"**:`WechatGateway` 三个方法仍是抛异常的占位,
 *   切成 wechat 后这里每次都会走到下面的 catch 返回 503。生产环境更是直接拒绝解析
 *   (mock 与 wechat 的 `production_safe` 目前都是 false,见 `PaymentManager`)。
 * 业务口径:为"本人订单"创建支付单,返回前端发起支付所需参数。
 */
class PaymentController extends APIController
{
    public function __construct(protected PaymentManager $payments) {}

    /**
     * 为一个订单创建支付单。
     */
    public function create(int $orderId, Request $request): JsonResponse
    {
        $customer = auth()->guard('customer')->user();
        $guestKey = $this->guestKey($request);

        $order = OrderProxy::modelClass()::query()
            ->where('id', $orderId)
            ->where(function ($q) use ($customer, $guestKey) {
                $q->where('customer_id', $customer->id);
                if ($guestKey) {
                    $q->orWhere(function ($gq) use ($guestKey) {
                        $gq->whereNull('customer_id')->where('guest_key', $guestKey);
                    });
                }
            })
            ->first();

        if (! $order) {
            return $this->fail(ApiErrorCode::ORDER_NOT_FOUND, '订单不存在。', 404);
        }
        if (app(\Webkul\Shop\Services\Scenes\SceneLinkedOrderService::class)->context((int) $order->id)) {
            return response()->json(['code' => 'SCENE_OFFLINE_ONLY', 'message' => '场景服务使用已约定的线下商务流程，请在交付项目查看款项记录。'], 409);
        }

        try {
            $payload = $this->payments->gateway()->createPayment($order);
        } catch (\Throwable $e) {
            return $this->fail(ApiErrorCode::PAYMENT_GATEWAY_UNAVAILABLE, $e->getMessage(), 503);
        }

        return response()->json([
            'message' => '支付单已创建。',
            'data' => $payload,
        ]);
    }
}
