<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionAdmission;
use Webkul\Shop\Services\Region\RegionRuntime;

require __DIR__.'/laravel.php';

try {
    $app = launch();
    $pin = Deployment::fromProcess();
    demand($pin->httpBudget()['slots'] === 1, 'SLOTS');
    $permit = RegionAdmission::acquire($pin, false);
    demand($permit !== null, 'SLOT_REFUSED');
    RegionRuntime::attach($app, $pin, 'http');
    $app->make(Kernel::class)->bootstrap();
    $identity = verifyApp();
    demand($identity['region'] === 'cn' && $identity['role'] === 'region', 'POOL_SCOPE');
    $id = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    echo "held\n";
    fflush(STDOUT);
    demand(trim((string) fgets(STDIN)) === 'release', 'RELEASE');
    demand(DB::selectOne('SELECT CONNECTION_ID() AS id')->id === $id, 'RECONNECTED');
    DB::disconnect('mysql');
    $permit->release();
    echo "released\n";
} catch (\Throwable $e) {
    reportFailure($e, 'hold');
}
