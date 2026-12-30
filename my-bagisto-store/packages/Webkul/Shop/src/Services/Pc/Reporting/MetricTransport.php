<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Reporting;

use Illuminate\Support\Facades\Http;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

class MetricTransport
{
    public function send(string $host, string $path, array $command, array $headers): array
    {
        Guard::check($path === MetricChannel::FEED);
        $url = 'https://'.$host.$path;
        $client = Http::connectTimeout(1)->timeout(3)->withOptions([
            'allow_redirects' => false, 'verify' => true, 'cookies' => false, 'proxy' => '',
        ])->acceptJson()->withHeaders($headers);
        $result = $client->get($url, $command);
        Guard::check($result->ok() && strlen($result->body()) <= 1048576 && is_array($result->json()),
            503, 'DEPENDENCY_UNAVAILABLE');

        return $result->json();
    }
}
