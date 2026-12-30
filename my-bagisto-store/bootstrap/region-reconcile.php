<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Pc\International\StatementMatching;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure;

if (PHP_SAPI !== 'cli' || getenv('PC_REGION_ENABLED', true) !== 'true'
    || getenv('PC_PROCESS_ROLE', true) !== 'import' || getenv('PC_STATEMENT_IMPORT', true) !== 'true') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';

try {
    $app = require __DIR__.'/app.php';
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'import');
    $app->make(Kernel::class)->bootstrap();
    echo json_encode($runtime->run(static fn () => StatementMatching::import()), JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof RegionalFailure ? $e->reason : 'RECONCILIATION_UNAVAILABLE').PHP_EOL);
    exit(1);
}
