<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Catalog;

use Illuminate\Support\Facades\Http;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;

class CatalogTransport
{
    public function send(string $host, string $path, array $command, array $headers): array
    {
        Guard::check(in_array($path, [CatalogChannel::FEED, CatalogChannel::RECEIPTS], true));
        $url = 'https://'.$host.$path;
        $client = Http::connectTimeout(1)->timeout(3)->withOptions([
            'allow_redirects' => false, 'verify' => true, 'cookies' => false, 'proxy' => '',
        ])->acceptJson()->withHeaders($headers);
        $result = $path === CatalogChannel::FEED ? $client->get($url, $command) : $client->asJson()->post($url, $command);
        Guard::check($result->ok() && strlen($result->body()) <= 1048576 && is_array($result->json()),
            503, 'DEPENDENCY_UNAVAILABLE');

        return $result->json();
    }
}
