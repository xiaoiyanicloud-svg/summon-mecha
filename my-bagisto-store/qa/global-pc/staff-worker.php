<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Admin\Services\Regional\AdminRevocations;
use Webkul\Shop\Services\Region\RegionRuntime;

require __DIR__.'/laravel.php';

try {
    demand(target()['role'] === 'staff', 'STAFF_ROLE');
    $app = launch();
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'worker');
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    $app->instance(\Webkul\Shop\Services\Region\StaffTransport::class, new class extends \Webkul\Shop\Services\Region\StaffTransport
    {
        public function post(string $url, array $envelope): array
        {
            fwrite(STDOUT, json_encode([$url, $envelope], JSON_THROW_ON_ERROR)."\n");
            fflush(STDOUT);

            return json_decode((string) fgets(STDIN, 16384), true, 8, JSON_THROW_ON_ERROR);
        }
    });
    $result = $runtime->run(static fn () => getenv('PC_ADMIN_EXPORT_WORKER', true) === 'true'
        ? \Webkul\Admin\Services\Regional\AdminExportWorker::drain()
        : AdminRevocations::deliver($pin));
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR).PHP_EOL;
    exit($result['failed'] === 0 ? 0 : 2);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => basename($e->getFile()).':'.$e->getLine(), 'code' => reason($e)]);
    exit(1);
}
