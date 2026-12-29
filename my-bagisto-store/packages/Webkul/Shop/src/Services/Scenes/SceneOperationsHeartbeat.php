<?php

namespace Webkul\Shop\Services\Scenes;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** 同一应用缓存内的最近信号，与进程常驻或实际交付成功分开。 */
class SceneOperationsHeartbeat
{
    private function key(string $kind): string
    {
        return 'scene.operations.'.app()->environment().'.'.DB::connection()->getDatabaseName().'.'.$kind;
    }

    public function tick(string $kind, bool $ok = true): void
    {
        Cache::put($this->key($kind), ['timestamp' => now()->timestamp, 'ok' => $ok], 86400);
    }

    public function status(string $kind): array
    {
        $signal = Cache::get($this->key($kind));
        if (! $signal) {
            return ['state' => 'unknown'];
        }
        $age = now()->timestamp - $signal['timestamp'];

        return ['state' => $age < 0 || $age > 180 ? 'stale' : ($signal['ok'] ? 'recent' : 'failed'),
            'last_utc' => gmdate('c', $signal['timestamp']), 'age_seconds' => $age];
    }
}
