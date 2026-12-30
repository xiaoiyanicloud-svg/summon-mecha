<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Orders;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Pc\PcIdentity;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

/** 凭据只能在同一浏览器身份、市场及区域使用。缓存丢失时重新核价。 */
final class PreviewBook
{
    private static function slot(Request $request, ?object $customer, string $ref): string
    {
        $market = $request->attributes->get('pc.market');

        return 'pc:preview:'.PcIdentity::fingerprint(Shape::encode([app(RegionRuntime::class)->region,
            $market->code, $customer?->id, PcIdentity::subject($request), $ref]));
    }

    public static function issue(Request $request, ?object $customer, array $input, array $result): array
    {
        $ref = (string) Str::uuid();
        $key = self::slot($request, $customer, $ref);
        $deadline = $result['expires'];
        $hash = PcIdentity::fingerprint(Shape::encode([$key, $deadline, $result['digest']]));
        $seconds = strtotime($deadline) - time();
        Guard::check($seconds > 0 && $seconds <= 300, 409, 'RECONFIRM_REQUIRED');
        $record = compact('input', 'hash', 'deadline') + ['digest' => $result['digest']];
        Guard::check(Cache::put($key, Crypt::encryptString(Shape::encode($record)), $seconds), 503, 'REGION_UNAVAILABLE');

        return $result['public'] + ['preview_ref' => $ref, 'terms_hash' => $hash, 'expires_at' => $deadline,
            'requires_login' => ! $customer];
    }

    public static function read(Request $request, object $customer, string $ref, string $hash): array
    {
        Shape::valid(Shape::uuid($ref) && preg_match('/^[a-f0-9]{64}$/D', $hash));
        $key = self::slot($request, $customer, $ref);
        $entry = Cache::get($key);
        Guard::check(is_string($entry), 409, 'RECONFIRM_REQUIRED');
        try {
            $data = json_decode(Crypt::decryptString($entry), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
            throw new Guard(409, 'RECONFIRM_REQUIRED');
        }
        Guard::check(is_array($data) && hash_equals($data['hash'], $hash) && strtotime($data['deadline']) > time()
            && hash_equals(PcIdentity::fingerprint(Shape::encode([$key, $data['deadline'], $data['digest']])), $hash),
            409, 'RECONFIRM_REQUIRED');

        return $data;
    }
}
