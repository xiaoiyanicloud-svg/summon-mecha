<?php

namespace Webkul\Shop\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Webkul\Sales\Models\OrderProxy;
use Webkul\Shop\Models\OperationLog;
use Webkul\Shop\Models\OrderCorporatePayment;
use Webkul\Shop\Services\Auth\WechatMiniProgramClient;
use Webkul\Shop\Services\Ops\OperationLogger;
use Webkul\Shop\Services\Payment\PaymentManager;

/**
 * 支付下单与线下对公付款登记控制器（v3.4 步骤 4 + APIv3 JSAPI + 对公转账）。
 */
class PaymentController extends APIController
{
    public function __construct(
        protected PaymentManager $payments,
        protected OperationLogger $oplog,
    ) {}

    /**
     * GET /api/payment/config —— 公开只读支付能力配置（严禁泄漏任何密钥）。
     */
    public function config(): JsonResponse
    {
        $corp = (array) config('payment_gateways.corporate', []);

        return response()->json([
            'data' => [
                'default_gateway'         => (string) config('payment_gateways.default', 'mock'),
                'require_login_for_order' => (bool) config('payment_gateways.require_login_for_order', true),
                'wechat_pay_enabled'      => config('payment_gateways.gateways.wechat.production_safe') === true,
                'wechat_login_enabled'    => app(WechatMiniProgramClient::class)->isConfigured(),
                'corporate_pay_enabled'   => (bool) ($corp['enabled'] ?? true),
                'corporate_account'       => [
                    'account_name' => (string) ($corp['account_name'] ?? ''),
                    'bank_name'    => (string) ($corp['bank_name'] ?? ''),
                    'account_no'   => (string) ($corp['account_no'] ?? ''),
                    'tax_id'       => (string) ($corp['tax_id'] ?? ''),
                    'notice'       => (string) ($corp['notice'] ?? ''),
                ],
            ],
        ]);
    }

    /**
     * POST /api/payment/orders/{orderId} —— 为本人待支付订单创建支付单。
     */
    public function create(int $orderId, Request $request): JsonResponse
    {
        $customer = auth()->guard('customer')->user();
        $guestKey = $this->guestKey($request);

        $order = $this->findOwnedOrder($orderId, $customer, $guestKey);

        if (! $order) {
            return $this->fail(ApiErrorCode::ORDER_NOT_FOUND, '订单不存在。', 404);
        }
        if (app(\Webkul\Shop\Services\Scenes\SceneLinkedOrderService::class)->context((int) $order->id)) {
            return response()->json(['code' => 'SCENE_OFFLINE_ONLY', 'message' => '场景服务使用已约定的线下商务流程，请在交付项目查看款项记录。'], 409);
        }
        if (! in_array($order->status, ['pending', 'pending_payment'], true)) {
            return $this->fail(ApiErrorCode::CONFLICT, '当前订单状态不可发起支付。', 409);
        }

        // 若前端附带 wx.login 的临时 code 且当前账号尚未绑定 openid，现场换取并绑定
        if ($request->filled('code') && $customer && Schema::hasColumn('customers', 'wechat_openid')) {
            $currentOpenid = DB::table('customers')->where('id', $customer->id)->value('wechat_openid');
            if (! $currentOpenid) {
                $wechatClient = app(WechatMiniProgramClient::class);
                if ($wechatClient->isConfigured()) {
                    try {
                        $session = $wechatClient->code2Session((string) $request->input('code'));
                        $conflict = DB::table('customers')
                            ->where('wechat_openid', $session['openid'])
                            ->where('id', '!=', $customer->id)
                            ->exists();
                        if ($conflict) {
                            return $this->fail(ApiErrorCode::CONFLICT, '该微信号已绑定其他账号。', 409);
                        }
                        $patch = ['wechat_openid' => $session['openid'], 'updated_at' => now()];
                        if (! empty($session['unionid']) && Schema::hasColumn('customers', 'wechat_unionid')) {
                            $patch['wechat_unionid'] = $session['unionid'];
                        }
                        DB::table('customers')->where('id', $customer->id)->update($patch);
                        $order->setAttribute('wechat_payer_openid', $session['openid']);
                    } catch (\Throwable $e) {
                        return $this->fail(ApiErrorCode::WECHAT_LOGIN_FAILED, $e->getMessage(), 422);
                    }
                }
            }
        }

        try {
            $payload = $this->payments->gateway()->createPayment($order);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'WECHAT_OPENID_REQUIRED:')) {
                return $this->fail(ApiErrorCode::WECHAT_OPENID_REQUIRED, substr($msg, strlen('WECHAT_OPENID_REQUIRED:')), 422);
            }

            return $this->fail(ApiErrorCode::PAYMENT_GATEWAY_UNAVAILABLE, $msg, 503);
        }

        return response()->json([
            'message' => '支付单已创建。',
            'data'    => $payload,
        ]);
    }

    /**
     * POST /api/payment/orders/{orderId}/corporate-notice —— 买家登记对公转账凭证。
     *
     * ⚠ 安全红线：此接口绝不直接将订单状态改为 processing/paid，
     *   仅落入 order_corporate_payments 待财务双人核销（OrderFunds）。
     */
    public function submitCorporateNotice(int $orderId, Request $request): JsonResponse
    {
        $customer = auth()->guard('customer')->user();
        $guestKey = $this->guestKey($request);
        $order = $this->findOwnedOrder($orderId, $customer, $guestKey);

        if (! $order) {
            return $this->fail(ApiErrorCode::ORDER_NOT_FOUND, '订单不存在。', 404);
        }
        if (app(\Webkul\Shop\Services\Scenes\SceneLinkedOrderService::class)->context((int) $order->id)) {
            return response()->json(['code' => 'SCENE_OFFLINE_ONLY', 'message' => '场景服务请在交付项目核对线下商务款项记录。'], 409);
        }
        if (! in_array($order->status, ['pending', 'pending_payment'], true)) {
            return $this->fail(ApiErrorCode::CONFLICT, '仅待付款订单可登记对公转账凭证。', 409);
        }

        $validated = $request->validate([
            'payer_name'     => ['required', 'string', 'max:120'],
            'bank_reference' => ['required', 'string', 'max:120'],
            'amount_yuan'    => ['required', 'numeric', 'min:0.01', 'max:100000000'],
            'transferred_at' => ['nullable', 'date'],
            'remark'         => ['nullable', 'string', 'max:500'],
        ]);

        $amountYuan = (float) $validated['amount_yuan'];
        if (abs($amountYuan - (float) $order->grand_total) >= 0.005) {
            return $this->fail(
                ApiErrorCode::CORPORATE_PAYMENT_INVALID,
                sprintf('转账金额（¥%.2f）与订单应付（¥%.2f）不一致。', $amountYuan, (float) $order->grand_total),
                422
            );
        }

        $bankRef = trim((string) $validated['bank_reference']);
        $notice = OrderCorporatePayment::query()
            ->where('order_id', (int) $order->id)
            ->where('bank_reference', $bankRef)
            ->first();

        if (! $notice) {
            $notice = OrderCorporatePayment::create([
                'order_id'       => (int) $order->id,
                'customer_id'    => $customer?->id,
                'payer_name'     => trim((string) $validated['payer_name']),
                'bank_reference' => $bankRef,
                'amount_cents'   => (int) round($amountYuan * 100),
                'transferred_at' => ! empty($validated['transferred_at']) ? $validated['transferred_at'] : null,
                'remark'         => isset($validated['remark']) ? trim((string) $validated['remark']) : null,
                'status'         => OrderCorporatePayment::STATUS_SUBMITTED,
            ]);

            $this->oplog->log(
                OperationLog::ACTOR_CUSTOMER,
                $customer?->id,
                'order.corporate_payment.submitted',
                'order',
                (int) $order->id,
                [
                    'corporate_payment_id' => $notice->id,
                    'bank_reference'       => $bankRef,
                    'amount_cents'         => $notice->amount_cents,
                ],
                $request->ip()
            );
        }

        return response()->json([
            'success' => true,
            'message' => '对公转账凭证已登记，财务核销后将安排发货或授权。',
            'data'    => [
                'id'             => $notice->id,
                'order_id'       => $notice->order_id,
                'payer_name'     => $notice->payer_name,
                'bank_reference' => $notice->bank_reference,
                'amount_yuan'    => number_format($notice->amount_cents / 100, 2, '.', ''),
                'transferred_at' => $notice->transferred_at?->format('Y-m-d H:i:s'),
                'remark'         => $notice->remark,
                'status'         => $notice->status,
                'created_at'     => $notice->created_at?->format('Y-m-d H:i:s'),
            ],
        ]);
    }

    protected function findOwnedOrder(int $orderId, $customer, ?string $guestKey)
    {
        return OrderProxy::modelClass()::query()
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
    }
}
