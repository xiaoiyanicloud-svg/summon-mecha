<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalSchema;

// 仅受控部署进程。不会执行旧库初始化、移动端迁移、清表或快照覆盖。
if (PHP_SAPI !== 'cli' || getenv('PC_PROCESS_ROLE', true) !== 'deploy' || getenv('PC_REGION_ENABLED', true) !== 'true') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';

try {
    $app = require __DIR__.'/app.php';
    $deployment = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $deployment, 'deploy');
    $app->make(Kernel::class)->bootstrap();
    $result = $runtime->run(static fn () => (new RegionalSchema)->apply($deployment));
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "REGIONAL_MIGRATION_REFUSED\n");
    exit(1);
}
