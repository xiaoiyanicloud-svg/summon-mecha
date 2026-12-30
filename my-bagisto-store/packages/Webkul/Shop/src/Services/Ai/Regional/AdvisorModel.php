<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Ai\Regional;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Region\RegionRuntime;

/** 单一同区回环适配器，只做候选字段提取。无自由回答、无工具调用、无跨区备用端点。 */
final class AdvisorModel
{
    private static function profile(object $market): ?array
    {
        $config = json_decode((string) getenv('PC_ADVISOR_MODELS', true), true, 8);
        $p = $config[$market->code] ?? null;
        $region = app(RegionRuntime::class)->region;
        if (! is_array($p) || ($p['zone'] ?? '') !== $region || ($p['processing'] ?? '') !== 'local_extract'
            || ! Shape::uuid($p['approval_ref'] ?? null) || ! is_int($p['port'] ?? null) || $p['port'] < 1024 || $p['port'] > 65535
            || ! is_string($p['credential'] ?? null) || ! preg_match('/^[A-Za-z0-9._~-]{32,256}$/D', $p['credential'])
            || ! is_string($p['consent_rev'] ?? null) || ! preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $p['consent_rev'])
            || ! is_int($p['until'] ?? null) || $p['until'] <= time() || ! function_exists('curl_init')) {
            return null;
        }

        return $p;
    }

    public static function consent(object $market): ?string
    {
        return (RegionalAdvisor::policy($market)['model'] ?? false) === true ? (self::profile($market)['consent_rev'] ?? null) : null;
    }

    private static function origin(Request $request, object $market, array $profile, array $input): bool
    {
        if ($profile['zone'] === 'CN') {
            return true;
        }
        // 国际模型需由可信接入层对本次请求及境外访问结论单独签注，HTTP 头、语言、IP、所选市场都不能替代。
        $assertion = $request->server->get('PC_ADVISOR_ACCESS_PROOF');
        $key = getenv('PC_ADVISOR_ACCESS_KEY', true);
        if (! is_string($key) || strlen($key) < 32 || ! is_string($assertion)
            || ! preg_match('/^([0-9]{10})\.([a-f0-9]{64})$/D', $assertion, $parts)
            || abs((int) $parts[1] - time()) > 45) {
            return false;
        }
        $message = implode('|', ['outside-cn-v1', $market->code, $input['turn_ref'], hash('sha256', $request->getContent()),
            $profile['approval_ref'], $parts[1]]);

        return hash_equals(hash_hmac('sha256', $message, $key), $parts[2]);
    }

    public static function extract(Request $request, object $market, string $subject, array $grants, array $input, array $state): array
    {
        $off = ['mode' => 'local', 'candidates' => [], 'consent' => null];
        $text = trim($input['utterance'] ?? '');
        if (! isset($grants['model.extract']) || $state['handoff'] || $state['location_required']
            || isset($input['answer']) || $text === '' || mb_strlen($text) > 600 || ! is_array($input['model_consent'] ?? null)
            || ($input['model_consent']['given'] ?? false) !== true || ! ($p = self::profile($market))
            || ($input['model_consent']['revision'] ?? '') !== $p['consent_rev'] || ! self::origin($request, $market, $p, $input)) {
            return $off;
        }
        $fields = ['quantity', 'model', 'firmware', 'durationDays', 'ownership', 'sdkAccess', 'hardwareTest'];
        // 仅发送不含联系人、地址、指令原文与业务前缀的设备及数量片段。
        preg_match_all('/(?:型号|机型|型番|固件|model|firmware)\s*[:：]?\s*[a-z0-9_.-]{1,32}|(?<!\d)[0-9]{1,3}\s*(?:天|日間|台|robots?\b|units?\b|days?\b)|(?:自有|已有设备|レンタル|所有済み|租赁|购买|購入|rent|buy|owned|no sdk|no hardware)/iu',
            $text, $found);
        $parts = array_slice(array_values(array_unique($found[0])), 0, 16);
        if (! $parts || preg_match('/@|https?:|(?:\d[- .]?){7,}|password|token|secret|密码|手机|電話/iu', $text)) {
            return $off;
        }
        $fallback = ['mode' => 'degraded', 'candidates' => [], 'consent' => $p['consent_rev']];
        if (RateLimiter::increment('advisor-model:'.$market->code.':'.$subject, 3600) > 8) {
            return $fallback;
        }
        $handle = null;
        try {
            $body = Shape::encode(['schema' => 1, 'turn' => $input['turn_ref'], 'locale' => $input['locale'],
                'flow' => $input['flow'], 'fragments' => $parts, 'fields' => $fields]);
            $handle = curl_init('http://127.0.0.1:'.$p['port'].'/v1/extract');
            $raw = '';
            curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_PROXY => '',
                CURLOPT_TIMEOUT_MS => 1600, CURLOPT_CONNECTTIMEOUT_MS => 250, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_HTTPHEADER => ['Content-Type: application/json',
                    'Authorization: Bearer '.$p['credential'], 'Idempotency-Key: '.$input['turn_ref']],
                CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$raw) {
                    if (strlen($raw) + strlen($chunk) > 8192) {
                        return 0;
                    }
                    $raw .= $chunk;

                    return strlen($chunk);
                }]);
            if (! curl_exec($handle) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                return $fallback;
            }
            $parsed = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            Shape::fields($parsed, ['candidates']);
            Shape::valid(is_array($parsed['candidates']) && array_is_list($parsed['candidates']) && count($parsed['candidates']) <= 5);
            $safe = [];
            foreach ($parsed['candidates'] as $candidate) {
                Shape::fields($candidate, ['field', 'value', 'fragment']);
                $name = $candidate['field'];
                $evidence = $candidate['fragment'];
                Shape::valid(in_array($name, $fields, true) && is_int($evidence) && isset($parts[$evidence]) && ! isset($safe[$name]));
                $value = AdvisorFacts::value($name, $candidate['value']);
                if (in_array($name, ['quantity', 'durationDays', 'model', 'firmware'], true)) {
                    Shape::valid(mb_stripos($parts[$evidence], (string) $value) !== false
                        && (bool) preg_match('/^[a-zA-Z0-9_.-]{1,32}$/D', (string) $value));
                }
                $safe[$name] = ['field' => $name, 'value' => $value, 'evidence' => $parts[$evidence]];
            }

            return ['mode' => 'assisted', 'candidates' => array_values($safe), 'consent' => $p['consent_rev']];
        } catch (\Throwable) {
            return $fallback;
        } finally {
            if ($handle) {
                curl_close($handle);
            }
        }
    }
}
