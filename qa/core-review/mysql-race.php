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

$merchant = app(Webkul\Shop\Services\Merchant\MerchantTenantService::class);
$funds = app(OrderFunds::class);
if (isset($argv[1])) {
    [, $action, $tag, $oid, $lid, $seller, $rid] = $argv;
    $line = DB::table('merchant_orders')->where('order_no', $tag)->find($lid);
    checkRace(str_starts_with($tag, 'p0qa-') && $line && $line->bagisto_order_id == $oid && $line->seller_id == $seller, 'scope');
    echo "ready\n";
    fflush(STDOUT);
    fgets(STDIN);
    try {
        match ($action) {
            'pay' => $funds->review((int) $rid, true, 12),
            'cancel' => checkRace(app(Webkul\Shop\Http\Controllers\API\OrderController::class)->cancel(
                Illuminate\Http\Request::create('/api/guest-orders/'.$oid.'/cancel', 'POST', [], [], [], ['HTTP_X_GUEST_KEY' => $tag]),
                (int) $oid)->getData()->code === 'ORDER_NOT_CANCELABLE', 'cancel must not release stock'),
            'ship' => $merchant->shipOrder((int) $seller, 3, (int) $lid, ['tracking_no' => $tag]),
            'finish' => $merchant->completeOrder((int) $seller, 3, (int) $lid),
        };
        echo "ok\n";
    } catch (RuntimeException $e) {
        if ($action !== 'finish' || $e->getCode() !== 409) {
            throw $e;
        }
        echo "blocked\n";
    }
    exit;
}

$tag = 'p0qa-'.bin2hex(random_bytes(9));
$seller = random_int(10000000, 20000000);
$target = ['seller_id' => $seller, 'shop_id' => $seller, 'product_id' => $seller];
$oid = $lid = $rid = $ext = null;
try {
    $oid = DB::table('orders')->insertGetId(['increment_id' => $tag, 'guest_key' => $tag,
        'status' => 'pending', 'order_type' => 'buy', 'order_currency_code' => 'CNY', 'grand_total' => 100]);
    $ext = DB::table('merchant_product_exts')->insertGetId($target + ['locked_stock' => 1]);
    $lid = DB::table('merchant_orders')->insertGetId($target + ['bagisto_order_id' => $oid, 'order_no' => $tag,
        'sku_code' => $tag, 'product_name' => 'QA', 'buyer_name' => 'QA', 'subtotal_cents' => 10000]);
    $rid = $funds->record('order', $oid, ['amount_cents' => 10000, 'payment_ref' => $tag, 'occurred_at' => now()], 11);
    $race = function (array $actions) use ($oid, $lid, $rid, $tag, $seller): array {
        $workers = [];
        DB::beginTransaction();
        try {
            DB::table('orders')->where('id', $oid)->lockForUpdate()->first();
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
    checkRace($race(['pay', 'cancel']) === ['ok', 'ok'] && DB::table('orders')->find($oid)->status === 'processing'
        && DB::table('merchant_product_exts')->find($ext)->locked_stock === 1, 'pay + cancel');
    echo "PASS pay + cancel, stock remains locked\n";
    checkRace($race(['ship', 'finish']) === ['ok', 'blocked'] && DB::table('merchant_orders')->find($lid)->status === 'shipped', 'ship + finish');
    echo "PASS ship + finish, no handover\n";
    $shop = new Webkul\Shop\Models\MerchantShop();
    $shop->id = $shop->seller_id = $seller;
    $merchant->handoverOrder($shop, 3, $lid, $tag);
    checkRace($race(['finish', 'finish']) === ['ok', 'ok'] && DB::table('orders')->find($oid)->status === 'completed'
        && DB::table('merchant_product_exts')->find($ext)->locked_stock === 0
        && DB::table('operation_log')->where('target_id', $lid)->where('target_type', 'merchant_order')->where('action', 'merchant.order.complete')->count() === 1, 'double completion');
    echo "PASS double completion, one stock release and audit\n";
} finally {
    DB::transaction(function () use ($rid, $oid, $lid, $ext, $tag, $seller) {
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
