<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\International;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;

/**
 * 固定版本的本区签约适配层。当前仅有隔离签约协议。生产服务商须在 F11 后另登记。
 * 请求、同步查询答复及回调使用分开的签名用途。禁止用户指定地址或覆盖回跳结果。
 */
final class GatewayTransport
{
    public static function enabled(object $market, object $account): bool
    {
        if ($account->provider !== 'sandbox' || app(Deployment::class)->value('environment') !== 'testing'
            || ! class_exists(GatewayInbox::class) || ! RegionalModules::installed('intl.gateway')) {
            return false;
        }
        $config = json_decode((string) getenv('PC_GATEWAY_POLICIES', true), true, 10)[$account->account_ref] ?? null;

        return ($config['region'] ?? '') === 'INTL' && ($config['market'] ?? '') === $market->code
            && ($config['approval_ref'] ?? null) === $account->approval_ref && ($config['accept_new'] ?? false) === true
            && ($config['protocol'] ?? '') === 'sandbox.v1' && $account->accept_callbacks;
    }

    public static function key(object $market, object $account): array
    {
        Guard::check($market->runtime_region === 'INTL' && $account->provider === 'sandbox'
            && app(Deployment::class)->value('environment') === 'testing', 403, 'GATEWAY_DISABLED');
        $values = json_decode((string) getenv('PC_GATEWAY_KEYS', true), true, 8);
        $key = $values[$account->credentials_ref] ?? [];
        Guard::check(($key['region'] ?? '') === 'INTL' && ($key['account'] ?? '') === $account->account_ref
            && ($key['market'] ?? '') === $market->code && ($key['protocol'] ?? '') === 'sandbox.v1'
            && is_string($key['key'] ?? null) && strlen($key['key']) >= 32 && is_int($key['port'] ?? null)
            && $key['port'] >= 1024 && $key['port'] <= 65535, 503, 'GATEWAY_DISABLED');

        return $key;
    }

    public static function signature(string $key, string $purpose, string $account, int $ts, string $nonce, string $body): string
    {
        return hash_hmac('sha256', implode("\n", ['sandbox.v1', 'INTL', $purpose, $account, $ts, $nonce, $body]), $key);
    }

    /** 超时或协议不明只能保留原外部单号查账。无活动事务时才允许调用。 */
    public static function exchange(object $market, object $account, array $payload, string $operation): array
    {
        Guard::check(DB::transactionLevel() === 0 && function_exists('curl_init')
            && in_array($operation, ['create', 'query', 'refund'], true), 503, 'GATEWAY_DISABLED');
        $key = self::key($market, $account);
        $body = Shape::encode($payload);
        $timestamp = time();
        $nonce = (string) Str::uuid();
        $signature = self::signature($key['key'], $operation, $account->account_ref, $timestamp, $nonce, $body);
        $curl = curl_init('http://127.0.0.1:'.$key['port'].'/sandbox/v1/'.$operation);
        $bytes = '';
        $headers = [];
        try {
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_PROXY => '',
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_CONNECTTIMEOUT_MS => 1000,
                CURLOPT_TIMEOUT_MS => 5000, CURLOPT_HTTPHEADER => ['Content-Type: application/json',
                    'X-Settlement-Time: '.$timestamp, 'X-Settlement-Nonce: '.$nonce, 'X-Settlement-Signature: '.$signature],
                CURLOPT_WRITEFUNCTION => static function ($channel, $part) use (&$bytes) {
                    if (strlen($bytes) + strlen($part) > 16384) {
                        return 0;
                    }
                    $bytes .= $part;

                    return strlen($part);
                },
                CURLOPT_HEADERFUNCTION => static function ($channel, $line) use (&$headers) {
                    if (preg_match('/^X-Settlement-(Time|Signature|Nonce):\s*(\S+)\s*$/iD', $line, $m)) {
                        $k = strtolower($m[1]);
                        if (isset($headers[$k])) {
                            return 0;
                        }
                        $headers[$k] = $m[2];
                    }

                    return strlen($line);
                }]);
            Guard::check(curl_exec($curl) === true && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200
                && ($headers['nonce'] ?? null) === $nonce && $bytes !== '', 503, 'GATEWAY_UNKNOWN');

            return [$bytes, $headers];
        } finally {
            curl_close($curl);
        }
    }
}
