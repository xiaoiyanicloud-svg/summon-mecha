<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

// 仅在临时副本执行。Guzzle 在匹配 Http::fake 之前就选择传输层。即使没有 cURL
// 和 URL stream，也允许建立请求对象，未命中原测试 fake 的请求一律抛错。
require_once getenv('PC_QA_HARNESS').'/laravel.php';

demand(PHP_SAPI === 'cli' && target()['role'] === 'app', 'PEST_CLI');
$app = launch(true);
$app->loadEnvironmentFrom('bootstrap/qa-empty-env');
// FoundationServiceProvider 的默认绑定在 RegisterProviders 注册完成。
$app->beforeBootstrapping(BootProviders::class, static function ($app): void {
    $factory = new class($app['events']) extends Factory
    {
        protected function newPendingRequest()
        {
            return parent::newPendingRequest()->setHandler(static function () {
                throw new \LogicException('QA_OUTBOUND_DISABLED');
            });
        }
    };
    $factory->preventStrayRequests();
    Http::swap($factory);
    $app->booted(static function () use ($factory): void {
        demand(Http::getFacadeRoot() === $factory, 'PEST_TRANSPORT');
    });
});

return $app;
