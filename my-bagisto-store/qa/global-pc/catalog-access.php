<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Catalog\CatalogAuthority;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure;

require __DIR__.'/laravel.php';

try {
    demand(target()['role'] === 'region', 'READ_ONLY');
    $app = launch();
    $runtime = RegionRuntime::attach($app, Deployment::fromProcess(), 'http');
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    $checks = json_decode(stream_get_contents(STDIN), true, 6, JSON_THROW_ON_ERROR);
    $output = $runtime->run(static function () use ($checks) {
        $answers = [];
        foreach ($checks as $key => $check) {
            try {
                $data = CatalogAuthority::authorize(...$check);
                $answers[$key] = [$data['version'], $data['kind']];
            } catch (RegionalFailure $problem) {
                $answers[$key] = $problem->reason;
            }
        }
        return $answers;
    });
    echo json_encode(['ok' => true, 'checks' => $output], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    reportFailure($e, 'authority');
}
