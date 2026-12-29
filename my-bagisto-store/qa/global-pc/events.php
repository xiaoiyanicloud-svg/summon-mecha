<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Webkul\Shop\Models\OperationLog;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalConsumer;
use Webkul\Shop\Services\Region\RegionalEventPolicy;
use Webkul\Shop\Services\Region\RegionalEvents;
use Webkul\Shop\Services\Region\RegionalWake;
use Webkul\Shop\Services\Region\RegionRuntime;
use Webkul\Shop\Services\Scenes\SceneOperationsService;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

require __DIR__.'/laravel.php';

$step = $argv[1] ?? '';
try {
    $app = launch();
    $args = json_decode(stream_get_contents(STDIN) ?: '{}', true, 8, JSON_THROW_ON_ERROR);
    $old = $step === 'scene' || $step === 'seed-scene';
    if (! $old) {
        $pin = Deployment::fromProcess();
        $runtime = RegionRuntime::attach($app, $pin, $pin->value('role'));
    }
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $identity = verifyApp();
    $region = $identity['region'];
    $market = $region === 'cn' ? 'test-cn' : 'test-a';
    $id = $args['id'] ?? null;
    $facts = static fn () => DB::table('business_outbox');
    $out = [];
    if ($old) {
        demand($identity['role'] === 'app' && config('queue.connections.database.after_commit') === false
            && ! config('pc.events_enabled') && ! config('pc.events_accept'), 'LEGACY');
        if ($step === 'seed-scene') {
            $facts()->insert(['event_id' => $id, 'aggregate_type' => 'scene_revision', 'aggregate_id' => 5,
                'aggregate_seq' => 1, 'schema_version' => 1, 'event_type' => 'scene.revision.drafted',
                'payload' => '{"id":5,"version":1}', 'available_at' => now('UTC')]);
            $out['defaultJobs'] = DB::table('jobs')->where('queue', 'default')->count();
        } else {
            demand((int) $facts()->where('event_id', $id)->value('attempts') === 0, 'SCENE_STOLEN');
            config(['scenes.operations_enabled' => true]);
            $svc = app(SceneOperationsService::class);
            $result = $svc->consumeOne();
            demand(($result['event_id'] ?? null) === $id && $svc->consumeOne()['state'] === 'idle', 'SCENE_CONSUMER');
            try {
                $svc->replay((int) $facts()->where('event_id', $args['pc'])->value('id'), 1);
                demand(false, 'SCENE_REPLAY_ALLOWED');
            } catch (SceneWorkflowException $e) {
                demand($e->errorCode === 'OUTBOX_SCOPE_FORBIDDEN', 'SCOPE_CODE');
            }
            $out = ['receipt' => DB::table('business_event_receipts')->where('consumer', 'scene.operations.v1')->count(),
                'other' => 'OUTBOX_SCOPE_FORBIDDEN', 'afterCommit' => config('queue.connections.database.after_commit')];
        }
    } else {
        demand($identity['role'] === 'events', 'EVENT_ROLE');
        $events = app(RegionalEvents::class);
        $name = config('queue.connections.database.queue');
        $queue = static fn () => DB::table('jobs')->where('queue', $name);
        $pending = static fn () => $facts()->where('event_type', 'like', 'pc.%');
        $write = static fn () => $events->recordMarket($market, $id);
        if ($step === 'commit' || $step === 'rollback' || $step === 'lost') {
            demand($runtime->role === 'http' && Str::isUuid($id), 'WRITER');
            if ($step === 'lost') {
                DB::connection()->beforeExecuting(static function ($sql) {
                    if (str_starts_with(strtolower($sql), 'insert into '.chr(96).'jobs'.chr(96))) {
                        throw new \RuntimeException('WAKE_DOWN');
                    }
                });
            }
            $before = $queue()->count();
            DB::beginTransaction();
            $write();
            demand($queue()->count() === $before, 'EARLY_WAKE');
            if ($step === 'rollback') {
                DB::rollBack();
                demand(! $facts()->where('event_id', $id)->exists(), 'ROLLBACK_EVENT');
            } else {
                DB::commit();
            }
            $out = ['beforeCommit' => 0, 'wakeDelta' => $queue()->count() - $before];
        } elseif ($step === 'disabled' || $step === 'invalid' || $step === 'no-replay') {
            try {
                match ($step) {
                    'disabled' => DB::transaction($write),
                    'invalid' => $write(),
                    'no-replay' => $events->replay($id),
                };
                demand(false, 'NOT_REFUSED');
            } catch (\RuntimeException $e) {
                demand($e->getMessage() === 'REGION_UNAVAILABLE', 'OTHER_REFUSAL');
                $out['refused'] = $step;
            }
        } elseif ($step === 'signals') {
            $fact = json_decode($facts()->where('event_id', $id)->value('payload'), true, 8, JSON_THROW_ON_ERROR);
            $signal = RegionalWake::from($fact)->signal;
            $other = $region === 'cn' ? 'INTL' : 'CN';
            foreach ([['target' => $other], ['schema_version' => 0], ['purpose' => 'scene.request'],
                ['market' => 'not-a-market'], ['digest' => str_repeat('a', 64)],
                ['event_id' => (string) Str::uuid()], [], []] as $change) {
                Queue::connection('database')->push(new RegionalWake($change + $signal));
            }
            $out['cipher'] = $queue()->orderBy('id')->value('payload');
            demand(! str_contains($out['cipher'], $id), 'RAW_SIGNAL');
        } elseif ($step === 'foreign') {
            $signal = json_decode($args['cipher'], true, 10, JSON_THROW_ON_ERROR);
            demand($signal['displayName'] === RegionalWake::class && strlen($args['cipher']) < 8192, 'ENVELOPE');
            Queue::connection('database')->pushRaw($args['cipher'], $name);
        } elseif ($step === 'faults') {
            $row = $facts()->where('event_id', $id)->first();
            $original = json_decode($row->payload, true, 8, JSON_THROW_ON_ERROR);
            foreach (['TARGET', 'VERSION', 'MARKET', 'FACT'] as $reason) {
                $payload = $original;
                $payload['event_id'] = (string) Str::uuid();
                match ($reason) {
                    'TARGET' => $payload['target'] = $region === 'cn' ? 'INTL' : 'CN',
                    'VERSION' => $payload['schema_version'] = 0,
                    'MARKET' => $payload['market'] = $region === 'cn' ? 'test-a' : 'test-b',
                    'FACT' => $payload['aggregate_id'] = 999,
                };
                $payload['digest'] = RegionalEventPolicy::digest($payload);
                $facts()->insert(['event_id' => $payload['event_id'], 'aggregate_type' => $row->aggregate_type,
                    'aggregate_id' => $row->aggregate_id, 'aggregate_seq' => $row->aggregate_seq,
                    'schema_version' => $payload['schema_version'], 'event_type' => $row->event_type,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'available_at' => now('UTC')]);
            }
        } elseif ($step === 'inspect') {
            $actions = DB::table('operation_log')->where('action', 'like', 'pc.%')->get();
            $quarantine = [];
            $hits = [];
            foreach ($actions as $action) {
                $info = json_decode($action->payload, true, 8, JSON_THROW_ON_ERROR);
                if ($action->action === 'pc.event.quarantined') {
                    $quarantine[] = $info['reason'];
                } elseif ($action->action === 'pc.market.policy_recorded') {
                    demand($info['region'] === strtoupper($region) && $info['market'] === $market, 'WRONG_TARGET');
                    $hits[] = $info['event_id'];
                }
            }
            $row = $id ? $pending()->where('event_id', $id)->first() : null;
            $out = [
                'processed' => $pending()->whereNotNull('processed_at')->count(),
                'pending' => $pending()->whereNull('processed_at')->count(),
                'blocked' => $pending()->where('last_error_code', 'like', 'QUARANTINED_%')->count(),
                'effects' => count($hits), 'unique' => count(array_unique($hits)),
                'receipts' => DB::table('business_event_receipts')->where('consumer', $name === 'pc.testing.cn.events'
                    ? 'pc.testing.cn.market.audit' : 'pc.testing.intl.market.audit')->count(),
                'replays' => $actions->where('action', 'pc.event.replayed')->count(),
                'queue' => $queue()->count(), 'reserved' => $queue()->whereNotNull('reserved_at')->count(),
                'defaultJobs' => DB::table('jobs')->where('queue', 'default')->count(),
                'failed' => DB::table('failed_jobs')->where('queue', $name)->count(),
                'quarantine' => $quarantine, 'last' => $row?->last_error_code, 'tries' => $row?->attempts,
                'selected' => $id ? count(array_keys($hits, $id, true)) : 0,
            ];
        } elseif ($step === 'age') {
            // 仅对已观察到的隔离样本推进租约，真实崩溃与实际恢复仍由两个独立 Worker 执行。
            $changed = match ($args['field']) {
                'reservation' => $queue()->whereNotNull('reserved_at')->update(['reserved_at' => time() - 100]),
                'lost' => $pending()->where('event_id', $id)->whereNotNull('lease_until')->whereNull('processed_at')
                    ->update(['lease_until' => now('UTC')->subSecond()]),
                'retry' => $pending()->where('event_id', $id)->where('last_error_code', 'RETRY')
                    ->update(['available_at' => now('UTC')->subSecond()]),
            };
            demand($changed === 1, 'ADVANCE');
        } elseif ($step === 'sweep') {
            $out['wakes'] = $runtime->run(fn () => $events->sweep());
        } elseif ($step === 'replay') {
            $runtime->run(fn () => $events->replay($id));
        } elseif (in_array($step, ['work', 'interrupt', 'committed', 'fail'], true)) {
            $handled = 0;
            $clean = 0;
            $failures = 0;
            $pid = getmypid();
            Queue::before(static function (JobProcessing $e) use ($runtime, $step, $pid): void {
                demand(getmypid() === $pid && $runtime->principal() === null, 'STALE_PRINCIPAL');
                if ($step === 'interrupt') {
                    exit(79);
                }
            });
            Queue::after(static function (JobProcessed $e) use ($runtime, &$handled, &$clean): void {
                $handled++;
                // 同一长驻进程中交替执行两个本区主体，第一位抛错后验证第二位看不到原身份。
                $who = 'customer:'.($handled % 2 ? 101 : 102);
                try {
                    $runtime->run(static function ($r) use ($who) {
                        demand($r->principal() === null, 'STALE_AUTH');
                        $r->identify($who);
                        demand($r->principal() === $who, 'ACTOR');
                        if ($who === 'customer:101') {
                            throw new \LogicException('QA_ACTOR_EXCEPTION');
                        }
                    });
                } catch (\LogicException $e) {
                    demand($e->getMessage() === 'QA_ACTOR_EXCEPTION', 'ACTOR_ERROR');
                }
                if ($runtime->principal() === null) {
                    $clean++;
                }
            });
            if ($step === 'committed') {
                OperationLog::created(static function ($log) use ($id): void {
                    if ($log->action === 'pc.market.policy_recorded' && $log->payload['event_id'] === $id) {
                        DB::afterCommit(static function (): void { exit(78); });
                    }
                });
            }
            if ($step === 'fail') {
                OperationLog::created(static function ($log) use (&$failures, $id): void {
                    if ($log->action === 'pc.market.policy_recorded' && $log->payload['event_id'] === $id) {
                        $failures++;
                        throw new \RuntimeException('QA_ABORT_AFTER_WRITE');
                    }
                });
            }
            $exit = app(RegionalConsumer::class)->work($kernel);
            demand($exit === 0 && $handled === $clean, 'WORKER');
            $out = ['count' => $handled, 'clean' => $clean, 'faults' => $failures, 'exit' => $exit];
        } else {
            demand(false, 'STEP');
        }
    }
    echo json_encode(['ok' => true] + $out, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $trace = array_slice(array_map(static fn ($f) => basename($f['file'] ?? '').':'.($f['line'] ?? 0),
        $e->getTrace()), 0, 8);
    reportFailure($e, $step.' '.implode(',', $trace));
}
