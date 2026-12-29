<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Webkul\Customer\Models\Customer;
use Webkul\Shop\Models\CustomerInvoiceHeader;
use Webkul\Shop\Models\OrderCorporatePayment;
use Webkul\Shop\Models\PaymentTransaction;
use Webkul\Shop\Services\Catalog\CatalogBrandService;
use Webkul\Shop\Services\Merchant\MerchantTenantService;
use Webkul\Shop\Services\Merchant\OrderFunds;
use Webkul\Shop\Services\Payment\PaymentManager;
use Webkul\Shop\Services\Payment\WechatGateway;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

function cwCustomer(array $extra = []): Customer
{
    return Customer::create(array_merge([
        'first_name'        => '闭环',
        'last_name'         => '测试',
        'email'             => 'cw_'.uniqid().'@example.com',
        'password'          => bcrypt('Secret123!'),
        'channel_id'        => core()->getDefaultChannel()->id,
        'customer_group_id' => 1,
        'status'            => 1,
        'is_verified'       => 1,
    ], $extra));
}

function cwGenerateRsaPair(): array
{
    $cfg = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $activeCfg = $cfg;
    $res = openssl_pkey_new($cfg);
    if ($res === false) {
        $cnfCandidates = [
            dirname(PHP_BINARY).'/extras/ssl/openssl.cnf',
            'D:/extras/ssl/openssl.cnf',
            'C:/php/extras/ssl/openssl.cnf',
        ];
        foreach ($cnfCandidates as $cnf) {
            if (is_file($cnf)) {
                $activeCfg = $cfg + ['config' => $cnf];
                $res = openssl_pkey_new($activeCfg);
                if ($res !== false) {
                    break;
                }
            }
        }
    }
    if ($res === false) {
        throw new RuntimeException('Unable to generate RSA keypair: '.(openssl_error_string() ?: 'unknown'));
    }
    $priv = '';
    if (! openssl_pkey_export($res, $priv, null, $activeCfg) || $priv === '') {
        throw new RuntimeException('Unable to export RSA private key: '.(openssl_error_string() ?: 'unknown'));
    }
    $pub = openssl_pkey_get_details($res)['key'];

    return ['private' => $priv, 'public' => $pub];
}

function cwEncryptV3Resource(array $plain, string $apiV3Key, string $nonce, string $aad = 'transaction'): array
{
    $tag = '';
    $cipher = openssl_encrypt(
        json_encode($plain, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'aes-256-gcm',
        $apiV3Key,
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        $aad
    );

    return [
        'algorithm'       => 'AEAD_AES_256_GCM',
        'original_type'   => 'transaction',
        'ciphertext'      => base64_encode($cipher.$tag),
        'associated_data' => $aad,
        'nonce'           => $nonce,
    ];
}

function cwSignV3(string $message, string $privatePem): string
{
    $sig = '';
    openssl_sign($message, $sig, $privatePem, OPENSSL_ALGO_SHA256);

    return base64_encode($sig);
}

// ==================== 1. 微信小程序一键登录与绑定 ====================

it('微信小程序登录未配置时返回 503', function () {
    config([
        'payment_gateways.wechat.app_id'     => '',
        'payment_gateways.wechat.app_secret' => '',
    ]);

    postJson('/api/customer/wechat-login', ['code' => 'wx_code_unconf'])
        ->assertStatus(503)
        ->assertJsonPath('code', 'WECHAT_LOGIN_UNAVAILABLE');
});

it('微信小程序一键登录：新用户自动建号、重复登录同一账号、手机号合并旧账号与绑定冲突拦截', function () {
    config([
        'payment_gateways.wechat.app_id'     => 'wx820288e432318469',
        'payment_gateways.wechat.app_secret' => 'test_secret_123456',
    ]);

    $openidA = 'oTest_'.Str::random(12);
    $openidB = 'oTest_'.Str::random(12);
    $existingPhone = '139'.random_int(10000000, 99999999);
    $existing = cwCustomer(['phone' => $existingPhone]);

    Http::fake([
        'https://api.weixin.qq.com/sns/jscode2session*' => function ($request) use ($openidA, $openidB) {
            $code = $request['js_code'] ?? '';
            if ($code === 'code_a') {
                return Http::response(['openid' => $openidA, 'unionid' => 'u_a_1', 'session_key' => 'sk_a']);
            }
            if ($code === 'code_b') {
                return Http::response(['openid' => $openidB, 'unionid' => 'u_b_1', 'session_key' => 'sk_b']);
            }

            return Http::response(['errcode' => 40029, 'errmsg' => 'invalid code']);
        },
        'https://api.weixin.qq.com/cgi-bin/token*' => Http::response([
            'access_token' => 'mock_wx_token_abc',
            'expires_in'   => 7200,
        ]),
        'https://api.weixin.qq.com/wxa/business/getuserphonenumber*' => Http::response([
            'errcode'    => 0,
            'phone_info' => ['purePhoneNumber' => $existingPhone],
        ]),
    ]);

    // 新微信用户登录
    $r1 = postJson('/api/customer/wechat-login', ['code' => 'code_a', 'nickname' => '机甲测试号'])
        ->assertOk()
        ->assertJsonPath('data.wechat_bound', true)
        ->assertJsonPath('data.is_new_user', true);
    $newId = $r1->json('data.customer.id');
    expect($r1->json('data.token'))->not->toBeEmpty();

    // 同一微信再次登录返回同一客户
    postJson('/api/customer/wechat-login', ['code' => 'code_a'])
        ->assertOk()
        ->assertJsonPath('data.is_new_user', false)
        ->assertJsonPath('data.customer.id', $newId);

    // 手机号快速验证合并已有邮箱客户
    postJson('/api/customer/wechat-login', ['code' => 'code_b', 'phone_code' => 'phone_code_ok'])
        ->assertOk()
        ->assertJsonPath('data.is_new_user', false)
        ->assertJsonPath('data.customer.id', $existing->id)
        ->assertJsonPath('data.customer.wechat_bound', true);

    // 其他账号试图绑定已被占用的 openid 被 409 拦截
    $other = cwCustomer();
    actingAs($other, 'customer')
        ->postJson('/api/customer/wechat-bind', ['code' => 'code_a'])
        ->assertStatus(409);

    // 无效 code 返回 422
    postJson('/api/customer/wechat-login', ['code' => 'code_bad'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'WECHAT_LOGIN_FAILED');
});

// ==================== 2. 微信支付 APIv3 JSAPI + 验签解密 + 幂等 ====================

it('微信支付 APIv3：JSAPI 下单签名、AES-256-GCM 回调验签解密、伪造拒签、重放幂等', function () {
    $mchKeys = cwGenerateRsaPair();
    $wxKeys = cwGenerateRsaPair();
    $apiV3Key = str_repeat('K', 32);
    $appId = 'wx820288e432318469';
    $mchId = '1900009999';
    $mchSerial = 'MCH_SERIAL_TEST_01';
    $wxPubId = 'PUB_KEY_ID_TEST_01';

    config([
        'payment_gateways.default'                       => 'wechat',
        'payment_gateways.gateways.wechat.production_safe' => true,
        'payment_gateways.wechat.enabled'                => true,
        'payment_gateways.wechat.app_id'                 => $appId,
        'payment_gateways.wechat.mch_id'                 => $mchId,
        'payment_gateways.wechat.serial_no'              => $mchSerial,
        'payment_gateways.wechat.apiv3_key'              => $apiV3Key,
        'payment_gateways.wechat.private_key'            => $mchKeys['private'],
        'payment_gateways.wechat.public_key_id'          => $wxPubId,
        'payment_gateways.wechat.public_key'             => $wxKeys['public'],
        'payment_gateways.wechat.notify_url'             => 'https://api.summonmecha.example/api/callback/payment',
        'payment_gateways.wechat.api_base'               => 'https://api.mch.weixin.qq.com',
    ]);

    $buyer = cwCustomer();
    $openid = 'oPay_'.Str::random(10);
    DB::table('customers')->where('id', $buyer->id)->update(['wechat_openid' => $openid]);

    $orderId = DB::table('orders')->insertGetId([
        'increment_id'        => 'WXTEST'.uniqid(),
        'customer_id'         => $buyer->id,
        'status'              => 'pending',
        'order_currency_code' => 'CNY',
        'grand_total'         => 199.00,
        'sub_total'           => 199.00,
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);

    $capturedAuth = '';
    $capturedOutTradeNo = '';
    Http::fake([
        'https://api.mch.weixin.qq.com/v3/pay/transactions/jsapi' => function ($req) use (&$capturedAuth, &$capturedOutTradeNo) {
            $capturedAuth = (string) $req->header('Authorization')[0];
            $payload = $req->data();
            $capturedOutTradeNo = (string) ($payload['out_trade_no'] ?? '');

            return Http::response(['prepay_id' => 'wx29140000prepaytest001'], 200);
        },
        'https://api.mch.weixin.qq.com/v3/refund/domestic/refunds' => Http::response([
            'refund_id' => '5030000000REFUND1',
        ], 200),
    ]);

    actingAs($buyer, 'customer');
    $payRes = postJson("/api/payment/orders/{$orderId}");
    expect($payRes->status())->toBe(200, (string) $payRes->getContent());
    $payRes
        ->assertJsonPath('data.mock', false)
        ->assertJsonPath('data.params.signType', 'RSA')
        ->assertJsonPath('data.params.package', 'prepay_id=wx29140000prepaytest001');

    expect($capturedAuth)->toContain('WECHATPAY2-SHA256-RSA2048')
        ->and($capturedAuth)->toContain('mchid="'.$mchId.'"')
        ->and($capturedAuth)->toContain('serial_no="'.$mchSerial.'"');

    // 验证小程序调起支付 paySign 能用商户公钥验签通过
    $params = $payRes->json('data.params');
    $signMsg = "{$params['appId']}\n{$params['timeStamp']}\n{$params['nonceStr']}\n{$params['package']}\n";
    expect(openssl_verify($signMsg, base64_decode($params['paySign']), $mchKeys['public'], OPENSSL_ALGO_SHA256))->toBe(1);

    // 验证落库了 pending 流水
    $pendingTxn = PaymentTransaction::query()->where('out_trade_no', $capturedOutTradeNo)->first();
    expect($pendingTxn)->not->toBeNull()
        ->and($pendingTxn->status)->toBe(PaymentTransaction::STATUS_PENDING)
        ->and($pendingTxn->gateway)->toBe('wechat');

    // 构造真实加密 + 微信公钥对应的私钥签名的回调报文
    $plain = [
        'appid'          => $appId,
        'mchid'          => $mchId,
        'out_trade_no'   => $capturedOutTradeNo,
        'transaction_id' => '420000999920261229001',
        'trade_state'    => 'SUCCESS',
        'amount'         => ['total' => 19900, 'currency' => 'CNY'],
    ];
    $callbackBody = [
        'id'            => 'EV-'.Str::random(10),
        'event_type'    => 'TRANSACTION.SUCCESS',
        'resource_type' => 'encrypt-resource',
        'resource'      => cwEncryptV3Resource($plain, $apiV3Key, 'NONCE1234567', 'transaction'),
    ];
    $rawBody = json_encode($callbackBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ts = (string) time();
    $nonce = 'cb_nonce_'.Str::random(8);
    $badSig = base64_encode('tampered_signature');
    $goodSig = cwSignV3("{$ts}\n{$nonce}\n{$rawBody}\n", $wxKeys['private']);

    // 伪造签名必须拒绝
    $this->call('POST', '/api/callback/payment', [], [], [], [
        'CONTENT_TYPE'           => 'application/json',
        'HTTP_Wechatpay-Timestamp' => $ts,
        'HTTP_Wechatpay-Nonce'     => $nonce,
        'HTTP_Wechatpay-Signature' => $badSig,
        'HTTP_Wechatpay-Serial'    => $wxPubId,
    ], $rawBody)->assertStatus(422);
    expect(DB::table('orders')->where('id', $orderId)->value('status'))->toBe('pending');

    // 真实合法回调必须成功、升级流水为 paid 并推进订单为 processing
    $this->call('POST', '/api/callback/payment', [], [], [], [
        'CONTENT_TYPE'             => 'application/json',
        'HTTP_Wechatpay-Timestamp' => $ts,
        'HTTP_Wechatpay-Nonce'     => $nonce,
        'HTTP_Wechatpay-Signature' => $goodSig,
        'HTTP_Wechatpay-Serial'    => $wxPubId,
    ], $rawBody)->assertOk()->assertJsonPath('code', 'SUCCESS');

    $paidTxn = PaymentTransaction::query()->where('out_trade_no', $capturedOutTradeNo)->first();
    expect($paidTxn->status)->toBe(PaymentTransaction::STATUS_PAID)
        ->and($paidTxn->transaction_id)->toBe('420000999920261229001');

    $freshOrder = DB::table('orders')->where('id', $orderId)->first();
    expect($freshOrder->status)->toBe('processing')
        ->and(OrderFunds::paid($freshOrder))->toBeTrue();

    // 重复回调幂等返回 SUCCESS
    $this->call('POST', '/api/callback/payment', [], [], [], [
        'CONTENT_TYPE'             => 'application/json',
        'HTTP_Wechatpay-Timestamp' => $ts,
        'HTTP_Wechatpay-Nonce'     => $nonce,
        'HTTP_Wechatpay-Signature' => $goodSig,
        'HTTP_Wechatpay-Serial'    => $wxPubId,
    ], $rawBody)->assertOk()->assertJsonPath('code', 'SUCCESS');
    expect(PaymentTransaction::query()->where('out_trade_no', $capturedOutTradeNo)->count())->toBe(1);

    // 退款请求也能正确签名返回
    $orderModel = \Webkul\Sales\Models\Order::findOrFail($orderId);
    $refund = app(PaymentManager::class)->gateway('wechat')->refund($orderModel, 199.00, 'REF-'.Str::random(8));
    expect($refund['ok'])->toBeTrue()->and($refund['refund_no'])->toBe('5030000000REFUND1');
});

// ==================== 3. 对公付款配置与凭证登记 ====================

it('对公付款：公开配置可读、凭证金额校验与不绕过双人财务复核', function () {
    config([
        'payment_gateways.corporate.enabled'      => true,
        'payment_gateways.corporate.account_name' => '召唤机甲（上海）科技有限公司',
        'payment_gateways.corporate.bank_name'    => '招商银行上海分行',
        'payment_gateways.corporate.account_no'   => '121900000010001',
        'payment_gateways.corporate.tax_id'       => '91310000TEST00001X',
    ]);

    getJson('/api/payment/config')
        ->assertOk()
        ->assertJsonPath('data.corporate_pay_enabled', true)
        ->assertJsonPath('data.corporate_account.account_name', '召唤机甲（上海）科技有限公司')
        ->assertJsonPath('data.require_login_for_order', true);

    $buyer = cwCustomer();
    $orderId = DB::table('orders')->insertGetId([
        'increment_id'        => 'CORP'.uniqid(),
        'customer_id'         => $buyer->id,
        'status'              => 'pending',
        'order_currency_code' => 'CNY',
        'grand_total'         => 500.00,
        'sub_total'           => 500.00,
        'created_at'          => now(),
        'updated_at'          => now(),
    ]);

    actingAs($buyer, 'customer');

    // 金额不一致必须拒绝
    postJson("/api/payment/orders/{$orderId}/corporate-notice", [
        'payer_name'     => '测试企业',
        'bank_reference' => 'BANK-ERR-1',
        'amount_yuan'    => 100.00,
    ])->assertStatus(422)->assertJsonPath('code', 'CORPORATE_PAYMENT_INVALID');

    // 正确凭证落库，但订单状态仍为 pending（不可绕过财务核销）
    postJson("/api/payment/orders/{$orderId}/corporate-notice", [
        'payer_name'     => '测试企业有限公司',
        'bank_reference' => 'BANK-OK-20261229',
        'amount_yuan'    => 500.00,
        'remark'         => '已网银转账',
    ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.status', OrderCorporatePayment::STATUS_SUBMITTED);

    expect(DB::table('orders')->where('id', $orderId)->value('status'))->toBe('pending');
    expect(OrderCorporatePayment::query()->where('order_id', $orderId)->count())->toBe(1);

    // 订单详情可见对公账户和已登记凭证
    getJson("/api/customer/orders/{$orderId}")
        ->assertOk()
        ->assertJsonPath('data.corporate_account.account_no', '121900000010001')
        ->assertJsonPath('data.corporate_payment_notice.bank_reference', 'BANK-OK-20261229');
});

// ==================== 4. 强制登录、SKU/阶梯套餐、Preview 核价与备注/发票抬头 ====================

it('强制登录、SKU/阶梯套餐透出、preview 与建单分毫不差、备注与抬头归属校验、禁选过去起租日', function () {
    $seller = cwCustomer();
    $buyer = cwCustomer();
    $other = cwCustomer();
    $tenant = app(MerchantTenantService::class);
    $shop = $tenant->onboard($seller->id, [
        'company_name'   => '核价测试机甲公司',
        'shop_name'      => '核价测试店',
        'contact_name'   => '卖家',
        'contact_phone'  => '137'.random_int(10000000, 99999999),
        'business_types' => ['sale_robot', 'rental_robot'],
        'timezone'       => 'Asia/Shanghai',
    ])['shop'];

    $prodRes = actingAs($seller, 'customer')->postJson('/api/merchant/products', [
        'name'             => 'G1 闭环租赁机',
        'sku'              => 'CW-G1-'.strtoupper(Str::random(4)),
        'product_type'     => 'rental_robot',
        'fulfillment_type' => 'rental',
        'price_cents'      => 100000,
        'daily_rent_cents' => 100000,
        'deposit_cents'    => 200000,
        'rentable_stock'   => 10,
        'min_rent_days'    => 1,
    ])->assertOk();
    $pid = (int) $prodRes->json('data.product_id');
    postJson("/api/merchant/products/{$pid}/submit-review", ['auto_approve' => false])->assertOk();
    postJson("/api/merchant/products/{$pid}/review-decision", ['decision' => 'approve'])->assertOk();
    postJson("/api/merchant/products/{$pid}/on-shelf")->assertOk();

    // 插入一条 SKU 与一条阶梯租赁套餐（使用商品关联的真实 merchant_profiles.id 作为 seller_id）
    $sellerProfileId = (int) DB::table('merchant_product_exts')->where('product_id', $pid)->value('seller_id');
    $skuId = DB::table('merchant_product_skus')->insertGetId([
        'product_id'       => $pid,
        'seller_id'        => $sellerProfileId,
        'shop_id'          => $shop->id,
        'sku_code'         => 'SKU-LONG-'.strtoupper(Str::random(4)),
        'name'             => '长续航双电版',
        'spec_json'        => json_encode(['电池' => '双电长续航'], JSON_UNESCAPED_UNICODE),
        'price_cents'      => 120000,
        'daily_rent_cents' => 120000,
        'deposit_cents'    => 250000,
        'sellable_stock'   => 0,
        'rentable_stock'   => 6,
        'status'           => 'active',
        'created_at'       => now(),
        'updated_at'       => now(),
    ]);
    $planId = DB::table('merchant_rental_plans')->insertGetId([
        'product_id'       => $pid,
        'seller_id'        => $sellerProfileId,
        'shop_id'          => $shop->id,
        'plan_code'        => 'WEEK-TIER-'.strtoupper(Str::random(4)),
        'name'             => '商业周租特惠',
        'period_unit'      => 'day',
        'min_days'         => 3,
        'max_days'         => 30,
        'base_price_cents' => 95000,
        'price_tiers'      => json_encode([
            ['min_days' => 3, 'daily_cents' => 90000],
            ['min_days' => 7, 'daily_cents' => 80000],
        ]),
        'deposit_rule'     => json_encode(['deposit_cents' => 180000]),
        'enabled'          => 1,
        'created_at'       => now(),
        'updated_at'       => now(),
    ]);

    // 目录元数据应包含 skus 与完整 rental_plans
    $productModel = app(\Webkul\Product\Repositories\ProductRepository::class)->findOrFail($pid);
    app(CatalogBrandService::class)->attachCatalogMeta([$productModel]);
    $raas = $productModel->getAttribute('resolved_raas_meta');
    $matchedSku = collect($raas['skus'])->firstWhere('id', $skuId);
    $matchedPlan = collect($raas['rental_plans'])->firstWhere('id', $planId);
    expect($matchedSku)->not->toBeNull()
        ->and($matchedSku['name'])->toBe('长续航双电版')
        ->and($matchedPlan)->not->toBeNull()
        ->and($matchedPlan['price_tiers'])->toHaveCount(2);

    // 未登录禁止直接下单（401 UNAUTHENTICATED）
    auth()->guard('customer')->forgetUser();
    $this->app['auth']->forgetGuards();
    $tomorrow = now()->addDay()->format('Y-m-d');
    postJson('/api/tob-order', [
        'type'           => 'rent',
        'product_id'     => $pid,
        'sku_id'         => $skuId,
        'rental_plan_id' => $planId,
        'qty'            => 1,
        'rent_days'      => 7,
        'startDate'      => $tomorrow,
        'price'          => 800,
        'name'           => '游客',
        'phone'          => '13800000000',
        'city'           => '上海',
        'address'        => '测试路 1 号',
        'submission_key' => 'guest-blocked-'.Str::random(8),
    ])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');

    // 登录用户 preview 命中 7 天阶梯价（¥800/天 × 7 天 × 2 台 = ¥11,200，押金 ¥3,600）
    actingAs($buyer, 'customer');
    $preview = postJson('/api/tob-order/preview', [
        'type'           => 'rent',
        'product_id'     => $pid,
        'sku_id'         => $skuId,
        'rental_plan_id' => $planId,
        'qty'            => 2,
        'rent_days'      => 7,
        'startDate'      => $tomorrow,
    ])->assertOk();
    expect((float) $preview->json('data.grand_total'))->toBe(11200.0)
        ->and($preview->json('data.deposit_yuan'))->toBe('3600.00')
        ->and($preview->json('data.lines.0.sku_name'))->toBe('长续航双电版')
        ->and($preview->json('data.lines.0.plan_name'))->toBe('商业周租特惠');

    // 过去起租日必须拒绝
    postJson('/api/tob-order', [
        'type'           => 'rent',
        'product_id'     => $pid,
        'qty'            => 1,
        'rent_days'      => 3,
        'startDate'      => now()->subDay()->format('Y-m-d'),
        'price'          => 1000,
        'name'           => '买家',
        'phone'          => '13800001234',
        'city'           => '上海',
        'address'        => '浦东大道 100 号',
        'submission_key' => 'past-date-'.Str::random(10),
    ])->assertStatus(422);

    // 他人发票抬头禁止越权使用
    $foreignHeader = CustomerInvoiceHeader::create([
        'customer_id'  => $other->id,
        'type'         => 'company',
        'invoice_kind' => 'ordinary',
        'title'        => '他人公司',
        'tax_no'       => '91310000OTHER0001',
    ]);
    $myHeader = CustomerInvoiceHeader::create([
        'customer_id'   => $buyer->id,
        'type'          => 'company',
        'invoice_kind'  => 'ordinary',
        'title'         => '买家科技有限公司',
        'tax_no'        => '91310000BUYER0001',
        'receive_email' => 'fin@buyer.example',
    ]);

    postJson('/api/tob-order', [
        'type'              => 'rent',
        'product_id'        => $pid,
        'sku_id'            => $skuId,
        'rental_plan_id'    => $planId,
        'qty'               => 2,
        'rent_days'         => 7,
        'startDate'         => $tomorrow,
        'price'             => 800,
        'name'              => '买家',
        'phone'             => '13800001234',
        'city'              => '上海',
        'address'           => '浦东大道 100 号',
        'invoice_header_id' => $foreignHeader->id,
        'submission_key'    => 'foreign-hdr-'.Str::random(10),
    ])->assertStatus(422);

    // 正式建单与 preview 分毫不差，且备注和抬头快照出现在订单详情
    $created = postJson('/api/tob-order', [
        'type'              => 'rent',
        'product_id'        => $pid,
        'sku_id'            => $skuId,
        'rental_plan_id'    => $planId,
        'qty'               => 2,
        'rent_days'         => 7,
        'startDate'         => $tomorrow,
        'price'             => 800,
        'name'              => '买家',
        'phone'             => '13800001234',
        'city'              => '上海',
        'address'           => '浦东大道 100 号',
        'buyer_remark'      => '需走货梯入场',
        'invoice_header_id' => $myHeader->id,
        'submission_key'    => 'valid-order-'.Str::random(10),
    ])->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('buyer_remark', '需走货梯入场')
        ->assertJsonPath('deposit_yuan', '3600.00');

    expect((float) $created->json('grand_total'))->toBe((float) $preview->json('data.grand_total'));

    $oid = (int) $created->json('order_id');
    getJson("/api/customer/orders/{$oid}")
        ->assertOk()
        ->assertJsonPath('data.buyer_remark', '需走货梯入场')
        ->assertJsonPath('data.invoice_preference.title', '买家科技有限公司')
        ->assertJsonPath('data.items.0.sku_name', '长续航双电版')
        ->assertJsonPath('data.items.0.plan_name', '商业周租特惠');
});
