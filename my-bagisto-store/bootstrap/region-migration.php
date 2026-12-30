<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Pc\Migration\MigrationBatches;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure;

if (PHP_SAPI !== 'cli' || getenv('PC_REGION_ENABLED', true) !== 'true'
    || getenv('PC_PROCESS_ROLE', true) !== 'worker' || getenv('PC_MIGRATION_WORKER', true) !== 'true') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';

try {
    $app = require __DIR__.'/app.php';
    $pin = Deployment::fromProcess();
    Deployment::require($pin->value('environment') === 'testing' && $pin->value('database') === 'summon_mecha_step10_test');
    $runtime = RegionRuntime::attach($app, $pin, 'worker');
    $app->make(Kernel::class)->bootstrap();
    echo json_encode($runtime->run(static fn () => MigrationBatches::run()), JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof RegionalFailure ? $e->reason : 'MIGRATION_UNAVAILABLE').PHP_EOL);
    exit(1);
}
