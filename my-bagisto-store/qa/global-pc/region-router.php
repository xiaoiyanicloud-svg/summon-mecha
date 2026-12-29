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
    if (getenv('PC_QA_BOUNDARY') === 'proof') {
        // 只存在于隔离测试路由中，经过正式的路由边界、访客会话和写保护。
        $app->booted(static function () use ($app): void {
            $app['router']->post('/pc-api/v1/{market}/session-proof', static function (Request $request) {
                $value = (int) $request->session()->get('proof', 0) + 1;
                $request->session()->put('proof', $value);

                return \Webkul\Shop\Services\Region\PcResponse::data($request, ['value' => $value]);
            })->middleware([\Webkul\Shop\Http\Middleware\PcBoundary::class,
                \Webkul\Shop\Http\Middleware\PcSession::class])->name('region.pc.qa-proof');
        });
    }
    RegionHttp::handle($app, Request::capture())->send();
} catch (\Throwable $e) {
    http_response_code(503);
    reportFailure($e, 'region-http');
}
