<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

final class PcCursor
{
    private string $scope;

    public function __construct(Request $request, string $audience, string $revision, ?string $verifiedRegion = null)
    {
        $query = $request->query();
        unset($query['cursor']);
        ksort($query);
        $this->scope = hash('sha256', json_encode([
            $verifiedRegion ?? app(RegionRuntime::class)->region, $request->path(), $request->attributes->get('pc.locale'),
            $request->attributes->get('pc.market')?->code, $query, $audience, $revision,
        ], JSON_THROW_ON_ERROR));
    }

    public function issue(int $last): string
    {
        return Crypt::encryptString(json_encode([$this->scope, time() + 900, $last], JSON_THROW_ON_ERROR));
    }

    public function read(?string $token): ?int
    {
        if ($token === null) {
            return 0;
        }
        if (strlen($token) > 2048) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($token), true, 3, JSON_THROW_ON_ERROR);

            return ($data[0] ?? '') === $this->scope && $data[1] > time() && is_int($data[2]) ? $data[2] : null;
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException) {
            return null;
        }
    }
}
