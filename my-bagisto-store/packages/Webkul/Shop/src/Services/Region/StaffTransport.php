<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Support\Facades\Http;

/** 仅允许发往登记的 HTTPS 内网服务。禁止传递当前浏览器的头和 Cookie。 */
class StaffTransport
{
    public function post(string $url, array $envelope): array
    {
        $response = Http::connectTimeout(1)->timeout(3)->withOptions([
            'allow_redirects' => false, 'verify' => true, 'cookies' => false, 'proxy' => '',
        ])->acceptJson()->asJson()->post($url, $envelope);
        RegionalFailure::check($response->ok() && strlen($response->body()) <= 8192 && is_array($response->json()),
            503, 'DEPENDENCY_UNAVAILABLE');

        return $response->json();
    }
}
