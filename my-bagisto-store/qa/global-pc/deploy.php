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
    $result = $runtime->run(static fn () => (new RegionalSchema)->apply($pin));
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
