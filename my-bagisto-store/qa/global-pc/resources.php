<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\MarketDirectory;
use Webkul\Shop\Services\Region\RegionalFiles;
use Webkul\Shop\Services\Region\RegionalResources;
use Webkul\Shop\Services\Region\RegionRuntime;

require __DIR__.'/laravel.php';

$step = $argv[1] ?? '';
try {
    $app = launch();
    $pin = Deployment::fromProcess();
    $runtime = RegionRuntime::attach($app, $pin, 'worker');
    $app->make(Kernel::class)->bootstrap();
    $qa = verifyApp();
    $input = json_decode(stream_get_contents(STDIN) ?: '{}', true, 6, JSON_THROW_ON_ERROR);
    $local = $app->make(RegionalResources::class);
    $files = $app->make(RegionalFiles::class);
    $directory = $app->make(MarketDirectory::class);
    $region = $qa['region'];
    $market = $region === 'cn' ? 'test-cn' : 'test-a';
    $item = $directory->find($market);
    $area = $directory->areas($item)->orderBy('id')->first();
    $ref = '11111111-1111-4111-8111-111111111101';
    $code = 'qa_'.$region.'_only';
    $host = $local->downloadHost;
    $grant = static fn ($m, $principal, $id, $purpose, $ver) => $m->code === $market
        && $principal === 'customer:101' && $id === $ref && $purpose === 'attachment' && $ver === 1;
    $run = $runtime->run(static function (RegionRuntime $r) use ($step, $input, $local, $files, $market,
        $item, $area, $ref, $code, $host, $grant, $qa, $region, $directory) {
        if ($step === 'inventory') {
            demand($region === 'cn' && $qa['role'] === 'stock', 'STOCK');
            $dir = $local->path('monitor').DIRECTORY_SEPARATOR;
            return DB::transaction(static function () use ($dir, $input) {
                $id = $input['product'] ?? 0;
                demand(is_int($id) && $id > 0, 'PRODUCT');
                $row = DB::table('product_inventories')->where('product_id', $id)->lockForUpdate()->sole();
                demand((int) $row->qty === 8, 'STOCK_BASELINE');
                demand(file_put_contents($dir.'lock-acquired', '1', LOCK_EX) === 1, 'LOCK_FLAG');
                $deadline = microtime(true) + 18;
                do {
                    usleep(40000);
                    $status = DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_current_waits'");
                    if ((int) $status->Value > 0) {
                        return ['waiters' => (int) $status->Value, 'qty' => (int) $row->qty];
                    }
                } while (microtime(true) < $deadline);
                throw new \RuntimeException('NO_INVENTORY_WAIT');
            });
        }
        demand($qa['role'] === 'region', 'REGION_READER');
        $r->identify($step === 'other' ? 'customer:102' : 'customer:101');
        $key = $local->publicKey($item, 'zh', $area, '1', 'brand=A');
        if ($step === 'prime') {
            demand(config('cache.default') === 'file' && config('session.driver') === 'file'
                && config('session.encrypt') && config('session.domain') === null
                && config('filesystems.default') === 'files' && config('queue.default') === 'database'
                && config('queue.connections.database.connection') === 'mysql'
                && config('queue.connections.database.after_commit') === true
                && config('queue.connections.database.queue') === $local->namespace.'.events'
                && config('queue.failed.database') === 'mysql' && config('queue.batching.database') === 'mysql'
                && config('logging.default') === 'regional', 'BINDINGS');
            $variants = [
                $key, $local->publicKey($item, 'en', $area, '1', 'brand=A'),
                $local->publicKey($item, 'zh', null, '1', 'brand=A'),
                $local->publicKey($item, 'zh', $area, '2', 'brand=A'),
                $local->publicKey($item, 'zh', $area, '1', 'brand=B'),
            ];
            foreach (['channel_id', 'policy_rev'] as $field) {
                $changed = clone $item;
                $changed->{$field}++;
                $variants[] = $local->publicKey($changed, 'zh', $area, '1', 'brand=A');
            }
            if ($region === 'intl') {
                $variants[] = $local->publicKey($directory->find('test-b'), 'zh', null, '1', 'brand=A');
            }
            demand(count(array_unique($variants)) === count($variants), 'CACHE_KEYS');
            demand(Cache::missing('same-key') && Cache::put('same-key', $code, 300) && Cache::put($key, $code, 300), 'CACHE');
            foreach (['search', 'knowledge', 'exports'] as $disk) {
                demand(Storage::disk($disk)->missing('same-object') && Storage::disk($disk)->put('same-object', $code), 'DISK');
            }
            foreach (['monitor', 'backup'] as $slot) {
                $file = $local->path($slot).DIRECTORY_SEPARATOR.'probe';
                demand(! file_exists($file) && file_put_contents($file, $code, LOCK_EX) === strlen($code), 'LOCAL_PATH');
            }
            Log::info('do-not-log-'.$code, ['event' => 'resource_ready', 'body' => $code, 'token' => 'not-a-secret']);
            $lock = Cache::store('schedule')->lock('same-task', 180);
            demand($lock->get() && ! Cache::store('schedule')->lock('same-task', 180)->get(), 'SCHEDULE');
            $files->put($market, $ref, 'attachment', 1, $code, $grant);
            $ticket = $files->issue($market, $ref, 'attachment', 1, $grant);

            return ['ticket' => $ticket, 'owner' => $lock->owner(), 'variants' => count($variants),
                'queue' => config('queue.connections.database.queue')];
        }

        demand(in_array($step, ['test', 'other'], true), 'MODE');
        $ticket = $input['ticket'];
        $denied = [];
        $allow = static fn () => true;
        $scenarios = $step === 'other' ? ['principal' => [$host, $ticket, $market, 1, $allow]] : [
            'foreign' => [$host, $input['foreign'], $market, 1, $grant],
            'host' => ['another.example.invalid', $ticket, $market, 1, $grant],
            'revoked' => [$host, $ticket, $market, 1, static fn () => false],
            'version' => [$host, $ticket, $market, 2, $allow],
            'tampered' => [$host, substr($ticket, 7), $market, 1, $grant],
            'market' => [$host, $ticket, 'test-b', 1, $allow],
        ];
        foreach ($scenarios as $kind => [$to, $cap, $target, $version, $check]) {
            try {
                $files->download($to, $cap, $target, $ref, 'attachment', $version, $check);
                demand(false, 'ACCESS_ALLOWED');
            } catch (NotFoundHttpException) {
                $denied[$kind] = 404;
            }
        }
        if ($step === 'other') {
            return ['denied' => $denied];
        }
        demand($files->download($host, $ticket, $market, $ref, 'attachment', 1, $grant) === $code, 'LOCAL_DOWNLOAD');
        demand(Cache::get('same-key') === $code && Cache::get($key) === $code, 'LOCAL_CACHE');
        foreach (['search', 'knowledge', 'exports'] as $disk) {
            demand(Storage::disk($disk)->get('same-object') === $code, 'LOCAL_DISK');
        }
        foreach (['monitor', 'backup'] as $slot) {
            demand(file_get_contents($local->path($slot).DIRECTORY_SEPARATOR.'probe') === $code, 'LOCAL_CONTENT');
        }
        demand(! Cache::store('schedule')->lock('same-task', 180)->get()
            && Cache::store('schedule')->restoreLock('same-task', $input['owner'])->release(), 'LOCK_OWNER');
        $log = file_get_contents($local->path('logs').DIRECTORY_SEPARATOR.'regional.log');
        demand(str_contains($log, 'resource_ready') && ! preg_match('/do-not-log|qa_(cn|intl)_only|not-a-secret/', $log), 'LOG');

        return ['denied' => $denied, 'sameKey' => true, 'localDownload' => true, 'redacted' => true,
            'isolated' => ['search', 'knowledge', 'exports', 'monitor', 'backup', 'schedule']];
    });
    demand($runtime->principal() === null, 'PRINCIPAL');
    echo json_encode(['ok' => true] + $run, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $trace = array_slice(array_map(static fn ($frame) => basename($frame['file'] ?? '').':'.($frame['line'] ?? 0),
        $e->getTrace()), 0, 8);
    reportFailure($e, $step.' '.implode(',', $trace));
}
