<?php
declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Merchant\OrderFunds;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== 'summon_mecha_step10_test'
    || ! in_array(getenv('DB_HOST'), ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Only isolated local testing is permitted');
}
$base = dirname(__DIR__, 2).'/my-bagisto-store';
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'summon_mecha_step10_test'
    || DB::selectOne('select database() as db, @@port as port')->db !== getenv('DB_DATABASE')
    || (int) DB::selectOne('select @@port as port')->port !== (int) getenv('DB_PORT')) {
    throw new RuntimeException('Wrong database');
}

function checkRace(bool $ok, string $case): void
{
    if (! $ok) {
        throw new RuntimeException('FAIL '.$case);
    }
}


use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Scenes\SceneOperationsService;
use Webkul\Shop\Services\Scenes\SceneWorkflow;

function reportP1(): array
{
    checkRace(Artisan::call('scenes:operations') === 0, 'report');

    return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['readiness'];
}
function scheduledTick(): int
{
    $events = array_values(array_filter(app(Schedule::class)->events(), fn ($e) => str_contains($e->command ?? '', 'scenes:operations --consume=100 --sweep')));
    checkRace(count($events) === 1 && $events[0]->filtersPass(app()), 'registered scheduler');
    $events[0]->run(app());

    return $events[0]->exitCode;
}

checkRace(config('scenes.operations_enabled') && config('cache.default') === 'file', 'isolated scheduler config');
checkRace(! DB::table('business_outbox')->where('event_type', 'like', 'scene.%')->exists()
    && ! DB::table('scene_requests')->exists() && ! DB::table('scene_operation_todos')->exists(), 'requires an empty scene sandbox');
$tag = 'p1ops-'.bin2hex(random_bytes(8));
$id = $bad = null;
try {
    $before = reportP1();
    echo 'before '.json_encode($before)."\n";
    checkRace(scheduledTick() === 0, 'initial consumer');
    // 每分钟运行的是独立短进程。上一次已退出，暂停触发下一轮。
    $id = DB::table('scene_requests')->insertGetId(['request_no' => $tag, 'source' => 'ai', 'consent_version' => 'scene-contact-v1',
        'is_test' => 1, 'state' => 'submitted', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    DB::transaction(fn () => app(SceneWorkflow::class)->record('guest', null, 'scene_request', $id, 1, 'scene.request.submitted'));
    $event = DB::table('business_outbox')->where('aggregate_type', 'scene_request')->where('aggregate_id', $id)->first();
    checkRace($event && ! $event->processed_at && ! DB::table('scene_operation_todos')->where('request_id', $id)->exists(), 'backlog');
    echo "paused backlog=1 todos=0\n";
    checkRace(scheduledTick() === 0, 'restarted consumer');
    $effect = fn () => DB::table('scene_operation_todos')->where('request_id', $id)->where('kind', 'unassigned_request')->count();
    $receipt = fn () => DB::table('business_event_receipts')->where('event_id', $event->event_id)->count();
    checkRace($effect() === 1 && $receipt() === 1, 'initial projection');
    DB::table('business_outbox')->where('id', $event->id)->update(['processed_at' => null]);
    checkRace(scheduledTick() === 0 && $effect() === 1 && $receipt() === 1 && DB::table('business_outbox')->find($event->id)->processed_at, 'replay once');
    echo "restart + redelivery: 1 todo, 1 receipt\n";
    $bad = DB::table('business_outbox')->insertGetId(['event_id' => (string) Str::uuid(), 'aggregate_type' => 'scene_request',
        'aggregate_id' => $id, 'aggregate_seq' => 2, 'event_type' => 'scene.request.supplemented', 'schema_version' => 99,
        'payload' => SceneWorkflow::json(['id' => $id, 'version' => 2]), 'available_at' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    checkRace(scheduledTick() === 1, 'incompatible schema fails');
    $failure = DB::table('business_outbox')->find($bad);
    checkRace(! $failure->processed_at && ! $failure->lease_token && $failure->last_error_code === 'OUTBOX_SCHEMA_UNSUPPORTED'
        && reportP1()['consumer']['state'] === 'failed', 'diagnosis');
    DB::table('business_outbox')->where('id', $bad)->update(['schema_version' => 1]);
    app(SceneOperationsService::class)->replay($bad, 1);
    checkRace(scheduledTick() === 0 && DB::table('business_outbox')->find($bad)->processed_at && $effect() === 1, 'controlled replay');
    $after = reportP1();
    checkRace($after['scheduler']['state'] === 'recent' && $after['consumer']['state'] === 'recent', 'heartbeat');
    echo "OUTBOX_SCHEMA_UNSUPPORTED => admin replay ok, 1 todo\n";
    echo 'after '.json_encode($after)."\n";
} finally {
    if ($id) DB::transaction(function () use ($id, $tag, $bad) {
        $events = DB::table('business_outbox')->where('aggregate_type', 'scene_request')->where('aggregate_id', $id);
        DB::table('business_event_receipts')->whereIn('event_id', $events->pluck('event_id'))->delete();
        $events->delete();
        if ($bad) DB::table('operation_log')->where('target_type', 'business_outbox')->where('target_id', $bad)->delete();
        DB::table('operation_log')->where('target_type', 'scene_request')->where('target_id', $id)->delete();
        DB::table('scene_operation_todos')->where('request_id', $id)->delete();
        DB::table('scene_requests')->where('id', $id)->where('request_no', $tag)->delete();
    });
}
