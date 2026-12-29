<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;

require __DIR__.'/laravel.php';

$step = $argv[1] ?? '';
try {
    $app = launch();
    $app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($step): void {
        $cfg = $app['config'];
        $key = 'database.connections.mysql.';
        // 在真实 QA 预检之后，单独改变待校验的应用配置。绝不给进程提供第二区的连接。
        match ($step) {
            'url'      => $cfg->set($key.'url', 'mysql://127.0.0.1:1/invalid'),
            'read'     => $cfg->set($key.'read', ['host' => '127.0.0.1']),
            'prefix'   => $cfg->set($key.'prefix', 'x_'),
            'conflict' => $cfg->set('pc.region', 'UNKNOWN'),
            'query'    => $cfg->set($key.'url', 'mysql://127.0.0.1?host=127.0.0.1'),
            default    => null,
        };
    });
    $runtime = RegionRuntime::attach($app, Deployment::fromProcess(), 'worker');
    try {
        $app->make(Kernel::class)->bootstrap();
    } catch (\Throwable $e) {
        if ($step !== 'scope' && $e->getMessage() === 'REGION_UNAVAILABLE') {
            echo json_encode(['ok' => true, 'refused' => $step]);
            exit;
        }
        throw $e;
    }
    demand($step === 'scope', 'UNEXPECTED_READY');
    verifyApp();
    $db = $app['db'];
    $denied = [];
    foreach ([
        'alternate' => fn () => $db->connection('sqlite'),
        'switch'    => fn () => $db->setDefaultConnection('other'),
        'read'      => fn () => $db->connection('mysql::read'),
        'reconnect' => fn () => $db->reconnect(),
        'dynamic'   => fn () => $db->build([]),
        'new'       => fn () => $db->connectUsing('tmp', []),
    ] as $name => $fn) {
        try {
            $fn();
            demand(false, 'UNEXPECTED_CONNECTION');
        } catch (\RuntimeException $e) {
            demand($e->getMessage() === 'REGION_UNAVAILABLE', 'WRONG_REASON');
            $denied[] = $name;
        }
    }
    $app->scoped('qa.subject', fn () => new \stdClass);
    foreach ([true, false] as $throw) {
        try {
            $runtime->run(static function ($runtime) use ($app, $throw): void {
                demand($runtime->principal() === null && ! isset($app['qa.subject']->actor), 'STALE_AUTH');
                $runtime->identify('synthetic');
                $app['qa.subject']->actor = 'synthetic';
                if ($throw) {
                    throw new \LogicException('JOB_FAILED');
                }
            });
        } catch (\LogicException $e) {
            demand($throw && $e->getMessage() === 'JOB_FAILED', 'JOB_EXCEPTION');
        }
        demand($runtime->principal() === null, 'STALE_AUTH');
    }
    echo json_encode(['ok' => true, 'denied' => $denied, 'clean' => 2, 'identity' => verifyApp()]);
} catch (\Throwable $e) {
    $stack = array_slice(array_map(static fn ($frame) => basename($frame['file'] ?? 'internal')
        .':'.($frame['line'] ?? 0), $e->getTrace()), 0, 12);
    reportFailure($e, $step.' '.implode(',', $stack));
}
