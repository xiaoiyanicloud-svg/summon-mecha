<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Http\Request;
use Webkul\Shop\Services\Region\RegionHttp;

require __DIR__.'/laravel.php';

try {
    demand(PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1', 'LOCAL_HTTP');
    demand(target()['role'] === 'region', 'REGION_ROLE');
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
    $app = launch();
    RegionHttp::handle($app, Request::capture())->send();
} catch (\Throwable $e) {
    http_response_code(503);
    reportFailure($e, 'region-http');
}
