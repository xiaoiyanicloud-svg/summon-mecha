<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Market\PartnerEvidence;
use Webkul\Shop\Services\Region\RegionRuntime;

require __DIR__.'/laravel.php';

try {
    demand(target()['role'] === 'deploy', 'DEPLOY_ROLE');
    $app = launch();
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'deploy');
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    $result = $runtime->run(static fn () => PartnerEvidence::apply($pin, stream_get_contents(STDIN, 16385)));
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => basename($e->getFile()).':'.$e->getLine(), 'code' => $e instanceof \Webkul\Shop\Services\Region\RegionalFailure ? $e->reason : reason($e)]);
    exit(1);
}
