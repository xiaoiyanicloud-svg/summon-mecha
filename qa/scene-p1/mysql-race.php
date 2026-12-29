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


use Webkul\Shop\Services\Scenes\SceneAssetGuard;
use Webkul\Shop\Services\Scenes\SceneWorkflowException;

$merchant = app(Webkul\Shop\Services\Merchant\MerchantTenantService::class);
$funds = app(OrderFunds::class);
if (isset($argv[1])) {
    [, $action, $tag, $oid, $lid, $seller, $rid] = $argv;
    $line = DB::table('merchant_orders')->where('order_no', $tag)->find($lid);
    checkRace(str_starts_with($tag, 'p1qa-') && $line && $line->bagisto_order_id == $oid && $line->seller_id == $seller, 'scope');
    $resource = DB::table('scene_resources')->where('resource_no', $tag)->first();
    $quote = DB::table('scene_quotes')->where('quote_no', $tag)->first();
    echo "ready\n";
    fflush(STDOUT);
    fgets(STDIN);
    try {
        if ($action === 'ship') {
            $merchant->shipOrder((int) $seller, 3, (int) $lid, ['tracking_no' => 'T'.$tag, 'device_sn' => strtoupper($tag)]);
        } else {
            // 隔离实机锁与占用写入，不将此并发试验算作报价审核。完整 hold() 由 scene-p1-cases 覆盖。
            DB::transaction(function () use ($resource, $quote, $tag) {
                $serial = app(SceneAssetGuard::class)->forScene($resource->binding_id);
                checkRace($serial === strtoupper($tag), 'wrong binding');
                DB::table('scene_resources')->where('id', $resource->id)->lockForUpdate()->first();
                DB::table('scene_reservations')->insert(['resource_id' => $resource->id, 'quote_id' => $quote->id, 'hold_group' => $tag,
                    'state' => 'held', 'service_starts_at' => now(), 'service_ends_at' => now()->addDay(), 'occupies_from' => now(),
                    'occupies_until' => now()->addDay(), 'hold_expires_at' => now('UTC')->addMinutes(10)]);
            }, 3);
        }
        echo "ok\n";
    } catch (RuntimeException $e) {
        if ($e instanceof SceneWorkflowException && $e->errorCode === 'SCENE_ASSET_OCCUPIED') echo "busy\n";
        elseif ($e->getCode() === 409 && str_contains($e->getMessage(), '场景资源已占用')) echo "busy\n";
        else throw $e;
    }
    exit;
}

$tag = 'p1qa-'.bin2hex(random_bytes(9));
$seller = random_int(10000000, 20000000);
$target = ['seller_id' => $seller, 'shop_id' => $seller, 'product_id' => $seller];
$oid = $lid = $rid = $ext = null;
$resource = $binding = $request = $assessment = $quote = null;
try {
    $oid = DB::table('orders')->insertGetId(['increment_id' => $tag, 'guest_key' => $tag,
        'status' => 'pending', 'order_type' => 'rental', 'order_currency_code' => 'CNY', 'grand_total' => 100]);
    $ext = DB::table('merchant_product_exts')->insertGetId($target + ['locked_stock' => 1]);
    $lid = DB::table('merchant_orders')->insertGetId($target + ['bagisto_order_id' => $oid, 'order_no' => $tag,
        'sku_code' => $tag, 'product_name' => 'QA', 'buyer_name' => 'QA', 'qty' => 1, 'fulfillment_type' => 'rental', 'rental_start_at' => now()->subDays(2), 'rental_end_at' => now()->subDay(), 'subtotal_cents' => 10000]);
    $rid = $funds->record('order', $oid, ['amount_cents' => 10000, 'payment_ref' => $tag, 'occurred_at' => now()], 11);
    $funds->review($rid, true, 12);
    $binding = DB::table('device_binding')->insertGetId(['did' => $tag, 'sn' => strtoupper($tag), 'bind_status' => 'bound']);
    $resource = DB::table('scene_resources')->insertGetId(['resource_no' => $tag, 'kind' => 'robot', 'external_reference' => $tag,
        'city' => '上海', 'timezone' => 'Asia/Shanghai', 'state' => 'ready', 'binding_id' => $binding]);
    $request = DB::table('scene_requests')->insertGetId(['request_no' => $tag, 'source' => 'ai', 'consent_version' => 'scene-contact-v1', 'is_test' => 1]);
    $assessment = DB::table('scene_assessments')->insertGetId(['request_id' => $request, 'request_revision_no' => 1,
        'input_hash' => hash('sha256', $tag), 'state' => 'feasible', 'checks' => '[]', 'candidate_snapshot' => '[]', 'created_by' => 1, 'created_at' => now()]);
    $quote = DB::table('scene_quotes')->insertGetId(['quote_no' => $tag, 'request_id' => $request, 'request_revision_no' => 1, 'assessment_id' => $assessment,
        'version' => 1, 'currency' => 'CNY', 'subtotal_minor' => 100, 'discount_minor' => 0, 'tax_minor' => 0, 'total_minor' => 100, 'deposit_minor' => 0,
        'terms_snapshot' => '{}', 'terms_hash' => hash('sha256', $tag), 'content_hash' => hash('sha256', $tag), 'schedule' => '{}', 'expires_at' => now()->addDay(), 'created_by' => 1]);
    $race = function (array $actions) use ($oid, $lid, $rid, $tag, $seller): array {
        $workers = [];
        DB::beginTransaction();
        try {
            DB::table('device_binding')->where('sn', strtoupper($tag))->lockForUpdate()->first();
            foreach ($actions as $action) {
                $proc = proc_open([PHP_BINARY, __FILE__, $action, $tag, $oid, $lid, $seller, $rid],
                    [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
                checkRace(is_resource($proc), 'worker');
                $workers[] = [$proc, $pipes];
            }
            foreach ($workers as [$proc, $pipes]) {
                checkRace(trim((string) fgets($pipes[1])) === 'ready', 'worker bootstrap');
            }
            foreach ($workers as [$proc, $pipes]) {
                fwrite($pipes[0], "go\n");
                fclose($pipes[0]);
                usleep(300000);
            }
            usleep(300000);
        } finally {
            DB::rollBack();
        }
        $results = [];
        foreach ($workers as [$proc, $pipes]) {
            $results[] = trim(stream_get_contents($pipes[1]));
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            checkRace(proc_close($proc) === 0, 'worker '.substr($stderr, 0, 300));
        }

        return $results;
    };

    $order = getenv('P1_SCENE_FIRST') ? ['hold', 'ship'] : ['ship', 'hold'];
    $result = $race($order);
    if ($order[0] === 'hold') $result = array_reverse($result);
    $held = DB::table('scene_reservations')->where('resource_id', $resource)->where('state', 'held')->count();
    $out = DB::table('merchant_order_devices')->where('merchant_order_id', $lid)->whereNotNull('occupied_serial')->count();
    checkRace($held + $out === 1 && $result === ($held ? ['busy','ok'] : ['ok','busy']), 'exclusive winner '.json_encode([$result, $held, $out]));
    echo json_encode(['ship' => $result[0], 'scene' => $result[1], 'held' => $held, 'occupied' => $out])."\n";
    if ($held) {
        DB::table('scene_reservations')->where('resource_id', $resource)->update(['state' => 'released']);
        $merchant->shipOrder($seller, 3, $lid, ['tracking_no' => 'T'.$tag, 'device_sn' => strtoupper($tag)]);
    }
    foreach (['overdue', 'repair'] as $case) {
        if ($case === 'repair') {
            DB::table('merchant_order_devices')->where('merchant_order_id', $lid)->update(['maintenance_ticket_id' => 777]);
        }
        try {
            DB::transaction(fn () => app(SceneAssetGuard::class)->forScene($binding));
            throw new RuntimeException('unexpected availability');
        } catch (SceneWorkflowException $e) {
            checkRace($e->errorCode === 'SCENE_ASSET_OCCUPIED', $case);
            echo $case." blocked\n";
        }
    }
} finally {
    DB::transaction(function () use ($rid, $oid, $lid, $ext, $tag, $seller, $resource, $binding, $request, $assessment, $quote) {
        if ($resource) {
            DB::table('scene_reservations')->where('resource_id', $resource)->where('quote_id', $quote)->delete();
            DB::table('scene_resources')->where('id', $resource)->where('resource_no', $tag)->delete();
        }
        if ($quote) DB::table('scene_quotes')->where('id', $quote)->where('quote_no', $tag)->delete();
        if ($assessment) DB::table('scene_assessments')->where('id', $assessment)->where('request_id', $request)->delete();
        if ($request) DB::table('scene_requests')->where('id', $request)->where('request_no', $tag)->delete();
        if ($lid) DB::table('merchant_order_devices')->where('merchant_order_id', $lid)->where('serial', strtoupper($tag))->delete();
        if ($binding) DB::table('device_binding')->where('id', $binding)->where('did', $tag)->delete();
        foreach (['merchant_order' => $lid, 'merchant_cash' => $rid, 'order' => $oid] as $type => $id) {
            if ($id) DB::table('operation_log')->where('target_type', $type)->where('target_id', $id)->delete();
        }
        DB::table('merchant_inventory_locks')->where('seller_id', $seller)->where('reference_no', $tag)->delete();
        DB::table('merchant_cash_records')->where('id', $rid)->where('reference', $tag)->delete();
        DB::table('merchant_orders')->where('id', $lid)->where('order_no', $tag)->delete();
        DB::table('merchant_product_exts')->where('id', $ext)->where('seller_id', $seller)->delete();
        DB::table('orders')->where('id', $oid)->where('increment_id', $tag)->delete();
    });
}
