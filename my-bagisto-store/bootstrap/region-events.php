<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalConsumer;
use Webkul\Shop\Services\Region\RegionalEvents;
use Webkul\Shop\Services\Region\RegionRuntime;

if (PHP_SAPI !== 'cli' || getenv('PC_REGION_ENABLED', true) !== 'true' || getenv('PC_EVENTS_ENABLED', true) !== 'true') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';

try {
    $task = $argv[1] ?? '';
    Deployment::require(in_array($task, ['work', 'sweep', 'replay'], true) && $argc === ($task === 'replay' ? 3 : 2));
    $app = require __DIR__.'/app.php';
    $runtime = RegionRuntime::attach($app, Deployment::fromProcess(), $task === 'work' ? 'worker' : 'schedule');
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    if ($task === 'work') {
        exit($app->make(RegionalConsumer::class)->work($kernel));
    }
    $runtime->run(static function () use ($app, $task, $argv): void {
        $events = $app->make(RegionalEvents::class);
        if ($task === 'sweep') {
            echo $events->sweep().PHP_EOL;
        } else {
            $events->replay($argv[2]);
        }
    });
} catch (Throwable) {
    fwrite(STDERR, "REGIONAL_EVENT_REFUSED\n");
    exit(1);
}
