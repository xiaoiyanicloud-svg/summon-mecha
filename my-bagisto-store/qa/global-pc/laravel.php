<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/guard.php';

function launch(bool $pest = false)
{
    $e = target();
    $base = getcwd();
    require_once $base.'/vendor/autoload.php';
    $app = require $base.($pest ? '/bootstrap/qa-original.php' : '/bootstrap/app.php');
    if (DIRECTORY_SEPARATOR === '\\') {
        $app->addAbsoluteCachePathPrefix(substr($base, 0, 3));
    }
    demand(! $app->configurationIsCached(), 'CACHED_APP');
    $app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($e): void {
        $cfg = $app['config'];
        $db = $cfg['database.connections.mysql'];
        demand($cfg['app.env'] === 'testing' && $cfg['database.default'] === 'mysql'
            && $db['driver'] === 'mysql' && $db['host'] === '127.0.0.1' && (int) $db['port'] === $e['port']
            && $db['username'] === $e['account'] && hash_equals((string) getenv('DB_PASSWORD'), $db['password'])
            && $db['database'] === DATABASE && empty($db['prefix']) && empty($db['url'])
            && empty($db['unix_socket']) && ! isset($db['read']) && ! isset($db['write']), 'RESOLVED_DB');
        demand($cfg['mail.default'] === 'array' && $cfg['payment_gateways.default'] === 'mock'
            && ! $cfg['payment_gateways.gateways.wechat.enabled'] && $cfg['queue.default'] === 'database'
            && $cfg['session.driver'] === 'file' && $cfg['cache.default'] === 'file', 'RESOLVED_CONFIG');
    });
    $app->beforeBootstrapping(BootProviders::class, static function ($app) use ($e): void {
        prove($app['db']->connection()->getPdo(), $e);
    });

    return $app;
}

function verifyApp(): array
{
    return prove(DB::connection()->getPdo(), target());
}

function reportFailure(\Throwable $e, string $step): never
{
    // 只返回受控标识与出错行，避免把连接信息或查询中的参数写入证据。
    $errors = [];
    do {
        $errors[] = [get_class($e), basename($e->getFile()), $e->getLine(), reason($e), $e->getCode()];
    } while ($e = $e->getPrevious());
    echo json_encode(['ok' => false, 'step' => $step, 'errors' => $errors], JSON_THROW_ON_ERROR);
    exit(1);
}
