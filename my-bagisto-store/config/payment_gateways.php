<?php

/**
 * 支付网关注册表(v3.4 步骤 4 + 微信支付 APIv3 小程序 JSAPI + 线下对公转账)。
 *
 * ⚠ 生产安全守卫：凡未显式满足 `production_safe => true` 的网关，
 *   `PaymentManager::assertUsableHere()` 在生产环境一律拒绝解析。
 *   wechat 网关仅在 `WECHAT_PAY_ENABLED=true` 且全部 APIv3 凭证与验签公钥/平台证书
 *   均已配置齐全时才自动标为 `production_safe => true`；未配置时仍为 false。
 */
$wechatAppId = trim((string) (env('WECHAT_MINI_APP_ID') ?: env('WECHAT_PAY_APP_ID', '')));
$wechatMchId = trim((string) env('WECHAT_PAY_MCH_ID', ''));
$wechatSerialNo = trim((string) env('WECHAT_PAY_SERIAL_NO', ''));
$wechatApiV3Key = trim((string) env('WECHAT_PAY_APIV3_KEY', ''));
$wechatPrivateKey = trim((string) env('WECHAT_PAY_PRIVATE_KEY', ''));
$wechatPrivateKeyPath = trim((string) env('WECHAT_PAY_PRIVATE_KEY_PATH', ''));
$wechatPublicKey = trim((string) env('WECHAT_PAY_PUBLIC_KEY', ''));
$wechatPublicKeyPath = trim((string) env('WECHAT_PAY_PUBLIC_KEY_PATH', ''));
$wechatPlatformCertPath = trim((string) env('WECHAT_PAY_PLATFORM_CERT_PATH', ''));
$wechatPayEnabled = filter_var(env('WECHAT_PAY_ENABLED', false), FILTER_VALIDATE_BOOL);

$wechatConfigured = $wechatPayEnabled
    && $wechatAppId !== ''
    && $wechatMchId !== ''
    && $wechatSerialNo !== ''
    && strlen($wechatApiV3Key) === 32
    && ($wechatPrivateKey !== '' || $wechatPrivateKeyPath !== '')
    && ($wechatPublicKey !== '' || $wechatPublicKeyPath !== '' || $wechatPlatformCertPath !== '');

$defaultNotifyUrl = rtrim((string) env('APP_URL', ''), '/');
$defaultNotifyUrl = $defaultNotifyUrl !== '' ? $defaultNotifyUrl.'/api/callback/payment' : '';

return [
    'default' => env('PAYMENT_GATEWAY', 'mock'),

    // 全站下单强制登录开关（租/买/配件/技能均需登录）
    'require_login_for_order' => filter_var(env('ORDER_REQUIRE_LOGIN', true), FILTER_VALIDATE_BOOL),

    'gateways' => [
        'mock' => [
            'class' => Webkul\Shop\Services\Payment\MockGateway::class,

            // 不做真实扣款、回调无验签(mock_paid=1 即成功)。只能本地/联调。
            'production_safe' => false,
        ],

        'wechat' => [
            'class' => Webkul\Shop\Services\Payment\WechatGateway::class,

            // 仅在显式开启 WECHAT_PAY_ENABLED 且 APIv3 商户私钥/公钥/32位密钥齐全时为 true。
            'production_safe' => $wechatConfigured,
        ],
    ],

    // 微信小程序登录 + 微信支付 APIv3 参数
    'wechat' => [
        'enabled'            => $wechatPayEnabled,
        'app_id'             => $wechatAppId,
        'app_secret'         => trim((string) env('WECHAT_MINI_APP_SECRET', '')),
        'mch_id'             => $wechatMchId,
        'serial_no'          => $wechatSerialNo,
        'apiv3_key'          => $wechatApiV3Key,
        'private_key'        => $wechatPrivateKey,
        'private_key_path'   => $wechatPrivateKeyPath,
        'public_key_id'      => trim((string) env('WECHAT_PAY_PUBLIC_KEY_ID', '')),
        'public_key'         => $wechatPublicKey,
        'public_key_path'    => $wechatPublicKeyPath,
        'platform_cert_path' => $wechatPlatformCertPath,
        'notify_url'         => trim((string) env('WECHAT_PAY_NOTIFY_URL', $defaultNotifyUrl)),
        'api_base'           => rtrim((string) env('WECHAT_PAY_API_BASE', 'https://api.mch.weixin.qq.com'), '/'),
    ],

    // 线下对公转账展示信息（公开只读，财务双人核销后方推进订单状态）
    'corporate' => [
        'enabled'      => filter_var(env('CORPORATE_PAY_ENABLED', true), FILTER_VALIDATE_BOOL),
        'account_name' => trim((string) env('CORPORATE_PAY_ACCOUNT_NAME', '')),
        'bank_name'    => trim((string) env('CORPORATE_PAY_BANK_NAME', '')),
        'account_no'   => trim((string) env('CORPORATE_PAY_ACCOUNT_NO', '')),
        'tax_id'       => trim((string) env('CORPORATE_PAY_TAX_ID', '')),
        'notice'       => trim((string) env('CORPORATE_PAY_NOTICE', '转账时请务必备注订单号，转账后可在此登记银行流水号，财务核销后即刻安排发货。')),
    ],
];
