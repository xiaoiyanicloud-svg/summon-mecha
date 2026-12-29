<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Webkul\Admin\Services\Regional\AdminRevocations;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;

if (PHP_SAPI !== 'cli' || getenv('PC_PROCESS_ROLE', true) !== 'worker' || getenv('PC_REGION_ENABLED', true) !== 'true') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';

try {
    $app = require __DIR__.'/app.php';
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'worker');
    $app->make(Kernel::class)->bootstrap();
    $result = $runtime->run(static fn () => AdminRevocations::deliver($pin));
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    exit($result['failed'] === 0 ? 0 : 2);
} catch (Throwable) {
    fwrite(STDERR, "REGIONAL_REVOKE_REFUSED\n");
    exit(1);
}
