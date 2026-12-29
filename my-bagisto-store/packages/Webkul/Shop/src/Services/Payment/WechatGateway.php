<?php

namespace Webkul\Shop\Services\Payment;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Webkul\Shop\Models\PaymentTransaction;

/**
 * 微信支付 APIv3 小程序 JSAPI 网关实现。
 *
 * 严格遵循微信支付 APIv3 官方规范：
 *   - 下单：POST /v3/pay/transactions/jsapi（Authorization: WECHATPAY2-SHA256-RSA2048）
 *   - 调起参数：RSA-SHA256 对 appId\ntimeStamp\nnonceStr\nprepay_id=...\n 二次签名
 *   - 回调：验证 Wechatpay-Timestamp / Nonce / Signature（微信支付公钥或平台证书）
 *           + AEAD_AES_256_GCM 解密 resource，严格校验 appid / mchid / trade_state=SUCCESS
 *   - 退款：POST /v3/refund/domestic/refunds
 */
class WechatGateway implements PaymentGateway
{
    public const API_JSAPI_PATH = '/v3/pay/transactions/jsapi';

    public const API_REFUND_PATH = '/v3/refund/domestic/refunds';

    public const CALLBACK_MAX_SKEW_SECONDS = 300;

    public function key(): string
    {
        return 'wechat';
    }

    public function config(string $key, mixed $default = null): mixed
    {
        return config('payment_gateways.wechat.'.$key, $default);
    }

    public function isConfigured(): bool
    {
        $appId = trim((string) $this->config('app_id', ''));
        $mchId = trim((string) $this->config('mch_id', ''));
        $serialNo = trim((string) $this->config('serial_no', ''));
        $apiV3Key = (string) $this->config('apiv3_key', '');
        $notifyUrl = trim((string) $this->config('notify_url', ''));

        return $appId !== ''
            && $mchId !== ''
            && $serialNo !== ''
            && strlen($apiV3Key) === 32
            && $notifyUrl !== ''
            && $this->loadPrivateKeyPem() !== null
            && $this->loadVerifyPublicKeyPem() !== null;
    }

    /**
     * 生成符合微信支付规范的商户订单号（<= 32 位，仅字母数字下划线短横线）。
     */
    public static function makeOutTradeNo(\DateTimeInterface $at, int $orderId): string
    {
        $rand = strtoupper(Str::random(4));
        $no = 'WX'.$at->format('YmdHis').$orderId.'R'.$rand;

        return substr($no, 0, 32);
    }

    public function createPayment($order): array
    {
        if (! $this->isConfigured()) {
            throw new \RuntimeException('微信支付商户参数未配置完整，请先配置商户号、APIv3密钥与证书，或使用对公转账。');
        }

        $appId = trim((string) $this->config('app_id'));
        $mchId = trim((string) $this->config('mch_id'));
        $notifyUrl = trim((string) $this->config('notify_url'));
        $apiBase = rtrim((string) $this->config('api_base', 'https://api.mch.weixin.qq.com'), '/');

        $openid = $this->resolvePayerOpenid($order);
        if (! $openid) {
            throw new \RuntimeException('WECHAT_OPENID_REQUIRED:请先完成微信授权登录再发起微信支付。');
        }

        $totalFen = (int) round(((float) $order->grand_total) * 100);
        if ($totalFen <= 0) {
            throw new \RuntimeException('订单应付金额必须大于 0 才可发起微信支付。');
        }

        $outTradeNo = self::makeOutTradeNo(now(), (int) $order->id);
        $description = mb_substr('召唤机甲订单 #'.($order->increment_id ?: $order->id), 0, 40);

        $body = [
            'appid'        => $appId,
            'mchid'        => $mchId,
            'description'  => $description,
            'out_trade_no' => $outTradeNo,
            'notify_url'   => $notifyUrl,
            'amount'       => [
                'total'    => $totalFen,
                'currency' => 'CNY',
            ],
            'payer' => [
                'openid' => $openid,
            ],
        ];
        $bodyJson = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $authorization = $this->buildAuthorizationHeader('POST', self::API_JSAPI_PATH, $bodyJson);

        $resp = Http::withHeaders([
            'Authorization' => $authorization,
            'Accept'        => 'application/json',
            'User-Agent'    => 'SummonMecha-WechatPayV3/1.0',
        ])
            ->timeout(15)
            ->withBody($bodyJson, 'application/json')
            ->post($apiBase.self::API_JSAPI_PATH);

        if (! $resp->successful()) {
            $err = $resp->json();
            $code = is_array($err) ? (string) ($err['code'] ?? 'HTTP_'.$resp->status()) : 'HTTP_'.$resp->status();
            $msg = is_array($err) ? (string) ($err['message'] ?? '微信下单失败') : '微信下单失败';
            throw new \RuntimeException("微信下单失败（{$code}）：{$msg}");
        }

        $data = $resp->json();
        $prepayId = is_array($data) ? trim((string) ($data['prepay_id'] ?? '')) : '';
        if ($prepayId === '') {
            throw new \RuntimeException('微信下单响应缺少 prepay_id。');
        }

        if (Schema::hasTable('payment_transaction')) {
            PaymentTransaction::create([
                'order_id'     => (int) $order->id,
                'out_trade_no' => $outTradeNo,
                'gateway'      => $this->key(),
                'amount'       => (float) $order->grand_total,
                'status'       => PaymentTransaction::STATUS_PENDING,
                'raw'          => ['prepay_id' => $prepayId],
            ]);
        }

        $timeStamp = (string) time();
        $nonceStr = Str::random(32);
        $package = "prepay_id={$prepayId}";
        $paySign = $this->sign("{$appId}\n{$timeStamp}\n{$nonceStr}\n{$package}\n");

        return [
            'out_trade_no' => $outTradeNo,
            'mock'         => false,
            'params'       => [
                'appId'     => $appId,
                'timeStamp' => $timeStamp,
                'nonceStr'  => $nonceStr,
                'package'   => $package,
                'signType'  => 'RSA',
                'paySign'   => $paySign,
                'amount'    => (float) $order->grand_total,
            ],
        ];
    }

    /**
     * 微信支付 APIv3 异步回调验签 + AEAD_AES_256_GCM 解密。
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, array<int, string>|string>  $headers
     */
    public function handleCallback(array $payload, array $headers = [], ?string $rawBody = null): PaymentResult
    {
        if (! $this->isConfigured()) {
            return PaymentResult::failed('', '微信支付商户参数未配置完整', []);
        }

        $timestamp = $this->header($headers, 'Wechatpay-Timestamp');
        $nonce = $this->header($headers, 'Wechatpay-Nonce');
        $signature = $this->header($headers, 'Wechatpay-Signature');
        $serial = $this->header($headers, 'Wechatpay-Serial');

        if ($timestamp === '' || $nonce === '' || $signature === '' || $serial === '') {
            return PaymentResult::failed('', '缺少微信支付回调签名头', []);
        }

        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::CALLBACK_MAX_SKEW_SECONDS) {
            return PaymentResult::failed('', '回调时间戳超期', []);
        }

        $expectedSerial = trim((string) $this->config('public_key_id', ''));
        if ($expectedSerial !== '' && ! hash_equals($expectedSerial, $serial)) {
            return PaymentResult::failed('', '微信支付公钥/证书序列号不匹配', []);
        }

        $bodyStr = $rawBody !== null ? $rawBody : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sigBin = base64_decode($signature, true);
        if ($sigBin === false || ! $this->verify("{$timestamp}\n{$nonce}\n{$bodyStr}\n", $sigBin)) {
            return PaymentResult::failed('', '微信支付回调验签失败', []);
        }

        $resource = $payload['resource'] ?? null;
        if (! is_array($resource) || ($resource['algorithm'] ?? '') !== 'AEAD_AES_256_GCM') {
            return PaymentResult::failed('', '回调加密资源格式无效', []);
        }

        $decrypted = $this->decryptResource($resource);
        if (! is_array($decrypted)) {
            return PaymentResult::failed('', '回调报文解密失败', []);
        }

        $outTradeNo = trim((string) ($decrypted['out_trade_no'] ?? ''));
        $transactionId = trim((string) ($decrypted['transaction_id'] ?? ''));
        $appId = trim((string) ($decrypted['appid'] ?? ''));
        $mchId = trim((string) ($decrypted['mchid'] ?? ''));
        $tradeState = trim((string) ($decrypted['trade_state'] ?? ''));
        $totalFen = (int) ($decrypted['amount']['total'] ?? 0);

        if ($appId !== trim((string) $this->config('app_id')) || $mchId !== trim((string) $this->config('mch_id'))) {
            return PaymentResult::failed($outTradeNo, '回调商户号或 AppID 不匹配', []);
        }

        if ($tradeState !== 'SUCCESS') {
            return PaymentResult::failed($outTradeNo, '交易状态非成功：'.$tradeState, $decrypted);
        }

        if ($outTradeNo === '' || $transactionId === '' || $totalFen <= 0) {
            return PaymentResult::failed($outTradeNo, '回调关键交易字段缺失', $decrypted);
        }

        return PaymentResult::paid($outTradeNo, round($totalFen / 100, 2), $transactionId, $decrypted);
    }

    public function refund($order, float $amount, string $outRefundNo): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'refund_no' => null, 'message' => '微信支付商户参数未配置完整'];
        }

        $txn = PaymentTransaction::query()
            ->where('order_id', (int) $order->id)
            ->where('gateway', $this->key())
            ->where('status', PaymentTransaction::STATUS_PAID)
            ->orderByDesc('id')
            ->first();

        if (! $txn) {
            return ['ok' => false, 'refund_no' => null, 'message' => '未找到对应的已支付微信流水'];
        }

        $refundFen = (int) round($amount * 100);
        $totalFen = (int) round(((float) $txn->amount) * 100);
        if ($refundFen <= 0 || $refundFen > $totalFen) {
            return ['ok' => false, 'refund_no' => null, 'message' => '退款金额无效'];
        }

        $body = [
            'out_trade_no'  => $txn->out_trade_no,
            'out_refund_no' => $outRefundNo,
            'amount'        => [
                'refund'   => $refundFen,
                'total'    => $totalFen,
                'currency' => 'CNY',
            ],
        ];
        $bodyJson = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $authorization = $this->buildAuthorizationHeader('POST', self::API_REFUND_PATH, $bodyJson);
        $apiBase = rtrim((string) $this->config('api_base', 'https://api.mch.weixin.qq.com'), '/');

        $resp = Http::withHeaders([
            'Authorization' => $authorization,
            'Accept'        => 'application/json',
            'User-Agent'    => 'SummonMecha-WechatPayV3/1.0',
        ])
            ->timeout(15)
            ->withBody($bodyJson, 'application/json')
            ->post($apiBase.self::API_REFUND_PATH);

        if (! $resp->successful()) {
            $err = $resp->json();
            $msg = is_array($err) ? (string) ($err['message'] ?? '微信退款请求失败') : '微信退款请求失败';

            return ['ok' => false, 'refund_no' => null, 'message' => $msg];
        }

        $data = $resp->json();
        $refundId = is_array($data) ? (string) ($data['refund_id'] ?? $outRefundNo) : $outRefundNo;

        return ['ok' => true, 'refund_no' => $refundId, 'message' => '退款申请已提交'];
    }

    public function buildAuthorizationHeader(string $method, string $canonicalUrl, string $bodyJson): string
    {
        $mchId = trim((string) $this->config('mch_id'));
        $serialNo = trim((string) $this->config('serial_no'));
        $timestamp = (string) time();
        $nonce = Str::random(32);
        $message = strtoupper($method)."\n{$canonicalUrl}\n{$timestamp}\n{$nonce}\n{$bodyJson}\n";
        $signature = $this->sign($message);

        return sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
            $mchId,
            $nonce,
            $timestamp,
            $serialNo,
            $signature
        );
    }

    public function sign(string $message): string
    {
        $pem = $this->loadPrivateKeyPem();
        if (! $pem) {
            throw new \RuntimeException('微信支付商户私钥未配置。');
        }
        $pkey = openssl_pkey_get_private($pem);
        if (! $pkey) {
            throw new \RuntimeException('微信支付商户私钥格式无效。');
        }
        $signature = '';
        if (! openssl_sign($message, $signature, $pkey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('微信支付 RSA-SHA256 签名失败。');
        }

        return base64_encode($signature);
    }

    public function verify(string $message, string $signatureBinary): bool
    {
        $pem = $this->loadVerifyPublicKeyPem();
        if (! $pem) {
            return false;
        }
        $pubKey = openssl_pkey_get_public($pem);
        if (! $pubKey) {
            return false;
        }

        return openssl_verify($message, $signatureBinary, $pubKey, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * 解密微信支付 APIv3 AEAD_AES_256_GCM 加密报文。
     */
    public function decryptResource(array $resource): ?array
    {
        $apiV3Key = (string) $this->config('apiv3_key', '');
        $ciphertextB64 = (string) ($resource['ciphertext'] ?? '');
        $nonce = (string) ($resource['nonce'] ?? '');
        $aad = (string) ($resource['associated_data'] ?? '');

        if (strlen($apiV3Key) !== 32 || $ciphertextB64 === '' || $nonce === '') {
            return null;
        }

        $ciphertext = base64_decode($ciphertextB64, true);
        if ($ciphertext === false || strlen($ciphertext) <= 16) {
            return null;
        }

        $tag = substr($ciphertext, -16);
        $cipher = substr($ciphertext, 0, -16);

        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        if ($plain === false) {
            return null;
        }

        $decoded = json_decode($plain, true);

        return is_array($decoded) ? $decoded : null;
    }

    protected function resolvePayerOpenid($order): ?string
    {
        if (! empty($order->wechat_payer_openid)) {
            return trim((string) $order->wechat_payer_openid);
        }
        if (! empty($order->customer_id) && Schema::hasTable('customers') && Schema::hasColumn('customers', 'wechat_openid')) {
            $openid = DB::table('customers')->where('id', (int) $order->customer_id)->value('wechat_openid');

            return $openid ? trim((string) $openid) : null;
        }

        return null;
    }

    protected function loadPrivateKeyPem(): ?string
    {
        $inline = trim((string) $this->config('private_key', ''));
        if ($inline !== '') {
            return str_replace('\n', "\n", $inline);
        }
        $path = trim((string) $this->config('private_key_path', ''));
        if ($path !== '' && is_file($path)) {
            $content = @file_get_contents($path);

            return $content !== false && trim($content) !== '' ? $content : null;
        }

        return null;
    }

    protected function loadVerifyPublicKeyPem(): ?string
    {
        $inline = trim((string) $this->config('public_key', ''));
        if ($inline !== '') {
            return str_replace('\n', "\n", $inline);
        }
        foreach (['public_key_path', 'platform_cert_path'] as $key) {
            $path = trim((string) $this->config($key, ''));
            if ($path !== '' && is_file($path)) {
                $content = @file_get_contents($path);
                if ($content !== false && trim($content) !== '') {
                    return $content;
                }
            }
        }

        return null;
    }

    /**
     * 大小写无关读取 HTTP 请求头。
     *
     * @param  array<string, array<int, string>|string>  $headers
     */
    protected function header(array $headers, string $name): string
    {
        $needle = strtolower($name);
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === $needle) {
                $val = is_array($v) ? ($v[0] ?? '') : $v;

                return trim((string) $val);
            }
        }

        return '';
    }
}
