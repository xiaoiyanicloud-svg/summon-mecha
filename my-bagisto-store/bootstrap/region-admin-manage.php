<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Webkul\Admin\Services\Regional\AdminProvisioning;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;

if (PHP_SAPI !== 'cli' || getenv('PC_PROCESS_ROLE', true) !== 'deploy' || getenv('PC_REGION_ENABLED', true) !== 'true') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';

try {
    $app = require __DIR__.'/app.php';
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'deploy');
    $app->make(Kernel::class)->bootstrap();
    $result = $runtime->run(static fn () => AdminProvisioning::apply($pin, stream_get_contents(STDIN, 16385)));
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "REGIONAL_APPROVAL_REFUSED\n");
    exit(1);
}
