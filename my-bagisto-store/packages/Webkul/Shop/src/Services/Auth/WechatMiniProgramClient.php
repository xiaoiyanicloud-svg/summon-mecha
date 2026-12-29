<?php

namespace Webkul\Shop\Services\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * 微信小程序登录与手机号快速验证客户端。
 */
class WechatMiniProgramClient
{
    public function appId(): string
    {
        return trim((string) (config('payment_gateways.wechat.app_id') ?: env('WECHAT_MINI_APP_ID', '')));
    }

    public function appSecret(): string
    {
        return trim((string) (config('payment_gateways.wechat.app_secret') ?: env('WECHAT_MINI_APP_SECRET', '')));
    }

    public function isConfigured(): bool
    {
        return $this->appId() !== '' && $this->appSecret() !== '';
    }

    /**
     * 通过 wx.login 临时 code 换取 openid / unionid / session_key。
     *
     * @return array{openid: string, unionid: ?string, session_key: ?string}
     */
    public function code2Session(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new \RuntimeException('缺少微信登录凭证 code。');
        }
        if (! $this->isConfigured()) {
            throw new \RuntimeException('微信小程序登录尚未配置（WECHAT_MINI_APP_ID / WECHAT_MINI_APP_SECRET）。');
        }

        $resp = Http::timeout(10)->get('https://api.weixin.qq.com/sns/jscode2session', [
            'appid'      => $this->appId(),
            'secret'     => $this->appSecret(),
            'js_code'    => $code,
            'grant_type' => 'authorization_code',
        ]);

        if (! $resp->successful()) {
            throw new \RuntimeException('微信登录服务暂时不可用（HTTP '.$resp->status().'）。');
        }

        $body = $resp->json();
        if (! is_array($body)) {
            throw new \RuntimeException('微信登录返回格式异常。');
        }

        $errCode = (int) ($body['errcode'] ?? 0);
        if ($errCode !== 0 || empty($body['openid'])) {
            $errMsg = (string) ($body['errmsg'] ?? 'code 无效或已过期');
            throw new \RuntimeException("微信登录失败（{$errCode}）：{$errMsg}");
        }

        return [
            'openid'      => (string) $body['openid'],
            'unionid'     => ! empty($body['unionid']) ? (string) $body['unionid'] : null,
            'session_key' => ! empty($body['session_key']) ? (string) $body['session_key'] : null,
        ];
    }

    /**
     * 通过手机号快速验证组件 getPhoneNumber 返回的 code 换取手机号。
     */
    public function getPhoneNumber(string $phoneCode): ?string
    {
        $phoneCode = trim($phoneCode);
        if ($phoneCode === '') {
            return null;
        }
        if (! $this->isConfigured()) {
            throw new \RuntimeException('微信小程序手机号授权尚未配置。');
        }

        $accessToken = $this->accessToken();
        $resp = Http::timeout(10)->post(
            'https://api.weixin.qq.com/wxa/business/getuserphonenumber?access_token='.urlencode($accessToken),
            ['code' => $phoneCode]
        );

        if (! $resp->successful()) {
            throw new \RuntimeException('获取微信手机号失败（HTTP '.$resp->status().'）。');
        }

        $body = $resp->json();
        if (! is_array($body) || (int) ($body['errcode'] ?? 0) !== 0) {
            $errCode = (int) ($body['errcode'] ?? -1);
            $errMsg = (string) ($body['errmsg'] ?? '手机号授权码无效或已过期');
            throw new \RuntimeException("获取微信手机号失败（{$errCode}）：{$errMsg}");
        }

        $info = $body['phone_info'] ?? [];
        $phone = trim((string) ($info['purePhoneNumber'] ?? $info['phoneNumber'] ?? ''));

        return $phone !== '' ? $phone : null;
    }

    protected function accessToken(): string
    {
        $appId = $this->appId();
        $cacheKey = 'wechat_mp:access_token:'.sha1($appId);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $resp = Http::timeout(10)->get('https://api.weixin.qq.com/cgi-bin/token', [
            'grant_type' => 'client_credential',
            'appid'      => $appId,
            'secret'     => $this->appSecret(),
        ]);

        if (! $resp->successful()) {
            throw new \RuntimeException('获取微信 access_token 失败（HTTP '.$resp->status().'）。');
        }

        $body = $resp->json();
        if (! is_array($body) || empty($body['access_token'])) {
            $errCode = (int) ($body['errcode'] ?? -1);
            $errMsg = (string) ($body['errmsg'] ?? '未知错误');
            throw new \RuntimeException("获取微信 access_token 失败（{$errCode}）：{$errMsg}");
        }

        $token = (string) $body['access_token'];
        $ttl = max(300, min(6600, ((int) ($body['expires_in'] ?? 7200)) - 300));
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }
}
