<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalSchema;
use Webkul\Shop\Services\Region\RegionRuntime;

require __DIR__.'/laravel.php';

try {
    demand(target()['role'] === 'deploy', 'DEPLOY_ROLE');
    $app = launch();
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'deploy');
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    $pdo = $app['db']->connection()->getPdo();
    $pdo->exec('SET SESSION profiling_history_size=100');
    // 国际字典写入超过 MySQL 5.7 的 100 行历史上限，只在框架执行迁移期间采样。
    $app['events']->listen(\Illuminate\Database\Events\MigrationStarted::class,
        static function () use ($pdo): void { $pdo->exec('SET SESSION profiling=1'); });
    $app['events']->listen(\Illuminate\Database\Events\MigrationEnded::class,
        static function () use ($pdo): void { $pdo->exec('SET SESSION profiling=0'); });
    $result = $runtime->run(static fn () => (new RegionalSchema)->apply($pin));
    $pdo->exec('SET SESSION profiling=0');
    $times = [];
    foreach ($pdo->query('SHOW PROFILES')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if (preg_match('/^(CREATE|ALTER|DROP|RENAME)\\s/i', trim($row['Query']), $verb)) {
            $times[(int) $row['Query_ID']] = ['verb' => strtoupper($verb[1]), 'ms' => round(1000 * $row['Duration'], 3)];
        }
    }
    $states = [];
    foreach ($pdo->query('SELECT QUERY_ID,STATE,DURATION FROM information_schema.profiling')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if (isset($times[(int) $row['QUERY_ID']]) && str_contains(strtolower($row['STATE']), 'lock')) {
            $states[$row['STATE']] = ($states[$row['STATE']] ?? 0) + (int) round($row['DURATION'] * 1e6);
        }
    }
    $result['batch'] = RegionalSchema::BATCH;
    $result['ddl'] = ['statements' => array_values($times), 'lockStagesUs' => $states];
    echo json_encode(['ok' => true, 'identity' => verifyApp()] + $result);
} catch (\Throwable $e) {
    if ($e->getMessage() === 'REGION_UNAVAILABLE') {
        echo json_encode(['ok' => false, 'refused' => 'REGION_UNAVAILABLE', 'line' => $e->getTrace()[0]['line'] ?? 0,
            'source' => basename($e->getTrace()[0]['file'] ?? '')]);
        exit(1);
    }
    $frames = array_map(static fn ($frame) => basename($frame['file'] ?? 'internal').':'.($frame['line'] ?? 0),
        array_slice($e->getTrace(), 0, 14));
    reportFailure($e, implode(',', $frames));
}
