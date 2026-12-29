<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Http\Request;
use Webkul\Shop\Services\Region\StaffInternal;

require __DIR__.'/laravel.php';

try {
    demand(PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1', 'LOCAL_HTTP');
    $app = launch();
    demand(target()['role'] === 'staff' && getenv('APP_ENV', true) === 'testing', 'STAFF_ONLY');
    StaffInternal::handle($app, Request::capture())->send();
} catch (\Throwable $e) {
    http_response_code(503);
    reportFailure($e, 'internal');
}
