<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/laravel.php';

$step = 'profile';
try {
    demand(target()['role'] === 'app', 'APP_ROLE');
    $app = launch();
    $app->make(Kernel::class)->bootstrap();
    $identity = verifyApp();
    $step = $argv[1] ?? 'sample';
    $round = (int) ($argv[2] ?? 0);
    demand(in_array($round, range(0, 3), true), 'ROUND');
    $queue = 'qa-baseline-'.$round;
    $file = storage_path('app/private/'.$queue.'.jsonl');

    class QueueSample implements ShouldQueue
    {
        public function __construct(
            public int $round, public int $position,
            public float $enqueued, public int $sender, public string $region
        ) {}

        public function handle(): void
        {
            $start = microtime(true);
            $identity = verifyApp();
            demand($identity['region'] === $this->region && getmypid() !== $this->sender, 'WORKER_ID');
            demand(in_array($this->round, range(1, 3), true), 'WORKER_ROUND');
            $event = ['position' => $this->position, 'ms' => round(1000 * ($start - $this->enqueued), 3)];
            demand($event['ms'] >= 0 && file_put_contents(storage_path('app/private/qa-baseline-'.$this->round.'.jsonl'),
                json_encode($event, JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX) !== false, 'DELAY_RECORD');
        }
    }

    $values = [];
    if ($step === 'sample') {
        $status = DB::select("SHOW GLOBAL STATUS WHERE Variable_name IN (
            'Connections','Aborted_connects','Aborted_clients','Threads_connected','Threads_running',
            'Max_used_connections','Innodb_row_lock_waits','Innodb_row_lock_time','Table_locks_waited')");
        foreach ($status as $row) {
            $values[$row->Variable_name] = (int) $row->Value;
        }
        demand(count($values) === 9, 'STATUS_METRICS');
        $values['queued'] = DB::table('jobs')->count();
        $values['failed'] = DB::table('failed_jobs')->count();
        $values['orders'] = DB::table('orders')->count();
        $values['transactions'] = DB::table('payment_transaction')->count();
        $values['reserved'] = (int) DB::table('product_ordered_inventories')->sum('qty');
    } elseif ($step === 'inventory') {
        $columns = DB::select('SELECT table_name, column_name, column_type, is_nullable, column_default, extra
            FROM information_schema.columns WHERE table_schema=DATABASE() ORDER BY table_name, ordinal_position');
        $indexes = DB::select('SELECT table_name, index_name, column_name, seq_in_index, non_unique
            FROM information_schema.statistics WHERE table_schema=DATABASE() ORDER BY table_name, index_name, seq_in_index');
        $byTable = [];
        foreach (['columns' => $columns, 'indexParts' => $indexes] as $key => $rows) {
            foreach ($rows as $row) {
                $r = array_change_key_case((array) $row);
                $byTable[$r['table_name']][$key][] = $r;
            }
        }
        foreach ($byTable as $table => $items) {
            $values[$table] = [count($items['columns']), count($items['indexParts'] ?? []),
                hash('sha256', json_encode($items, JSON_THROW_ON_ERROR))];
        }
    } elseif ($step === 'push') {
        demand($round > 0 && ! file_exists($file) && ! DB::table('jobs')->where('queue', $queue)->exists(), 'QUEUE_STATE');
        for ($n = 0; $n < 12; $n++) {
            Queue::connection('database')->push(new QueueSample(
                $round, $n, microtime(true), getmypid(), $identity['region']
            ), '', $queue);
        }
        $values['depth'] = DB::table('jobs')->where('queue', $queue)->count();
        demand($values['depth'] === 12, 'ASYNC_ONLY');
    } elseif ($step === 'work') {
        demand(! file_exists($file) && DB::table('jobs')->where('queue', $queue)->count() === 12, 'JOB_SCOPE');
        $started = microtime(true);
        $exit = Artisan::call('queue:work', [
            'connection' => 'database', '--queue' => $queue, '--sleep' => 0,
            '--stop-when-empty' => true, '--max-jobs' => 12, '--tries' => 1, '--timeout' => 15,
        ]);
        demand($exit === 0 && file_exists($file) && ! DB::table('jobs')->where('queue', $queue)->exists(), 'WORKER_EXIT');
        $events = array_map(static fn ($line) => json_decode($line, true, 5, JSON_THROW_ON_ERROR), file($file));
        demand(array_column($events, 'position') === range(0, 11), 'ORDER');
        $values = ['exit' => $exit, 'workMs' => round(1000 * (microtime(true) - $started), 3), 'ms' => array_column($events, 'ms')];
    } else {
        demand(false, 'PROFILE_STEP');
    }
    echo json_encode(['ok' => true, 'identity' => $identity, 'values' => $values], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    reportFailure($e, $step);
}
