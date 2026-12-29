<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PcResponse
{
    public static function data(Request $request, array $data, int $status = 200, array $meta = []): JsonResponse
    {
        return self::send($request, ['data' => $data], $status, $meta);
    }

    public static function error(Request $request, int $status, string $code, array $fields = []): JsonResponse
    {
        return self::send($request, ['error' => [
            'code' => $code, 'message' => $code, 'fields' => (object) $fields,
            'retryable' => $status === 429 || $status === 503, 'action' => null,
        ]], $status);
    }

    private static function send(Request $request, array $body, int $status, array $meta = []): JsonResponse
    {
        $market = $request->attributes->get('pc.market');
        $body['meta'] = ['request_id' => $request->attributes->get('pc.request_id') ?? (string) Str::uuid(), 'market' => $market?->code] + $meta;

        return new JsonResponse($body, $status, ['Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
