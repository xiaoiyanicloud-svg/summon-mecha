<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final readonly class RegionalConsumer
{
    public function __construct(private RegionRuntime $runtime, private RegionalResources $resources) {}

    public function work(Kernel $kernel): int
    {
        $name = $this->resources->namespace.'.events';
        Deployment::require($this->runtime->role === 'worker' && config('pc.events_enabled') === true
            && config('queue.connections.database.queue') === $name && config('queue.default') === 'database');
        Queue::before(function (JobProcessing $event) use ($name): void {
            Deployment::require($this->runtime->principal() === null && $event->connectionName === 'database'
                && $event->job->getQueue() === $name);
            if (! $this->authorized($event->job->payload())) {
                DB::transaction(static function () use ($event) {
                    app(RegionalEventPolicy::class)->quarantine('ENVELOPE', null);
                    $event->job->delete();
                });
            }
        });

        // 固定连接和队列，不接收任意 Artisan 参数。不调用旧应用的 schedule:run。
        return $kernel->call('queue:work', [
            'connection' => 'database', '--queue' => $name, '--stop-when-empty' => true,
            '--max-jobs' => 100, '--max-time' => 180, '--sleep' => 0,
            '--timeout' => 45, '--tries' => 3, '--backoff' => 5, '--memory' => 512,
        ]);
    }

    private function authorized(mixed $payload): bool
    {
        $command = $payload['data']['command'] ?? null;
        if (($payload['job'] ?? null) !== 'Illuminate\Queue\CallQueuedHandler@call'
            || ($payload['displayName'] ?? null) !== RegionalWake::class
            || ($payload['data']['commandName'] ?? null) !== RegionalWake::class
            || ! is_string($command) || strlen($command) > 8192) {
            return false;
        }
        try {
            // Laravel 将序列化后的任务字符串再交给 Encrypter，先核实本区密钥和唯一容许的任务类。
            $body = Crypt::decryptString($command);
            $prefix = 'O:'.strlen(RegionalWake::class).':"'.RegionalWake::class.'":';

            return preg_match('/^s:[0-9]+:"'.preg_quote($prefix, '/').'/', $body) === 1;
        } catch (DecryptException) {
            return false;
        }
    }
}
