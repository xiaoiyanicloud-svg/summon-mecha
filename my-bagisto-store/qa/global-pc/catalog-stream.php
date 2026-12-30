<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Catalog\CatalogChannel;
use Webkul\Shop\Services\Catalog\CatalogConsumer;
use Webkul\Shop\Services\Catalog\CatalogInternal;
use Webkul\Shop\Services\Catalog\CatalogTransport;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Region\RegionalFailure;
use Webkul\Shop\Services\Scenes\SceneOperationsService;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

require __DIR__.'/laravel.php';

try {
    $role = target()['role'];
    if (PHP_SAPI === 'cli-server') {
        demand($role === 'feed', 'READ_ONLY_FEED');
        $app = launch();
        CatalogInternal::handle($app, Request::capture())->send();
        return;
    }
    demand(PHP_SAPI === 'cli' && in_array($role, ['catalog', 'app'], true), 'CONSUMER');
    $app = launch();
    if ($role === 'app') {
        $app->make(Kernel::class)->bootstrap();
        verifyApp();
        config(['scenes.workflow_enabled' => true, 'scenes.operations_enabled' => true]);
        $scenes = app(SceneOperationsService::class);
        $idle = $scenes->consumeOne();
        demand($idle['state'] === 'idle', 'SCENE_FILTER');
        $results = [];
        foreach (DB::table('business_outbox')->where('aggregate_type', 'catalog_master')->pluck('id') as $id) {
            try {
                $scenes->replay($id, 1);
                throw new \LogicException('REPLAY_ALLOWED');
            } catch (SceneWorkflowException $e) {
                demand($e->status === 403 && $e->errorCode === 'OUTBOX_SCOPE_FORBIDDEN', 'REPLAY_SCOPE');
                $results[] = $e->errorCode;
            }
        }
        echo json_encode(['ok' => true, 'idle' => $idle['state'], 'denied' => count($results)]);
        exit;
    }
    demand(getenv('PC_CATALOG_WORKER', true) === 'true', 'WORKER');
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'worker');
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    // QA 子进程无网络权限。只转交已签名的技术协议到本批回环桥。
    $app->instance(CatalogTransport::class, new class extends CatalogTransport {
        public function send(string $host, string $path, array $command, array $headers): array
        {
            fwrite(STDOUT, json_encode(['call' => [$host, $path, $command, $headers]], JSON_THROW_ON_ERROR).PHP_EOL);
            fflush(STDOUT);
            return json_decode(fgets(STDIN, 1048576), true, 20, JSON_THROW_ON_ERROR);
        }
    });
    $consumer = new CatalogConsumer(CatalogChannel::load($pin, $runtime->region));
    $result = $runtime->run(static fn () => $consumer->tick());
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (RegionalFailure $e) {
    echo json_encode(['ok' => false, 'error' => $e->reason, 'at' => basename($e->getFile()).':'.$e->getLine()]).PHP_EOL;
    exit(1);
} catch (\Throwable $e) {
    reportFailure($e, 'catalog');
}
