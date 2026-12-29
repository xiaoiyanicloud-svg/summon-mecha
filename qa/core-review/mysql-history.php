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

DB::statement('SET TRANSACTION READ ONLY');
DB::beginTransaction();
try {
    $checks = [
        '履约与财务' => [], '退款复核' => [], '结算核对' => [], '仓管' => [], '适配审核' => [],
    ];
    foreach (DB::table('merchant_orders')->where('status', 'completed')->cursor() as $line) {
        $order = $line->bagisto_order_id ? DB::table('orders')->find($line->bagisto_order_id) : null;
        $paid = $line->bagisto_order_id ? $order && OrderFunds::paid($order)
            : OrderFunds::confirmed('merchant', $line->id, $line->subtotal_cents - $line->discount_cents);
        if (! $paid || ! $line->shipped_at || ! $line->handed_over_at || ! $line->handover_ref
            || ($line->fulfillment_type === 'rental' && (! $line->inspected_at || ! $line->returned_at
            || ($line->deposit_cents && ! OrderFunds::confirmed('deposit', $line->id, $line->deposit_cents))
            || ($line->refund_deposit_cents && ! OrderFunds::confirmed('deposit_return', $line->id, $line->refund_deposit_cents))))) {
            $checks['履约与财务'][] = ['merchant_order_id' => $line->id, 'cents' => $line->subtotal_cents, 'reason' => '缺收款或履约证据'];
        }
    }
    foreach (DB::table('after_sale')->where('status', 'refunded')->cursor() as $sale) {
        $ticket = DB::table('merchant_after_sales_tickets')->where('after_sale_id', $sale->id)->first();
        $online = DB::table('refund_request')->where('after_sale_id', $sale->id)->where('status', 'success')->exists();
        if (! $online && (! $ticket || ! OrderFunds::confirmed('refund', $ticket->id, $ticket->refund_cents))) {
            $checks['退款复核'][] = ['after_sale_id' => $sale->id, 'cents' => $ticket?->refund_cents, 'reason' => '未见实退依据'];
        }
    }
    foreach (DB::table('merchant_settlements')->cursor() as $bill) {
        $items = DB::table('merchant_settlement_items')->where('settlement_id', $bill->id)->get();
        $delta = $bill->net_amount_cents - $items->sum('net_cents');
        if ($delta || $items->count() !== $bill->orders_count) {
            $checks['结算核对'][] = ['settlement_id' => $bill->id, 'difference_cents' => $delta, 'reason' => '金额或行数不符'];
        }
    }
    foreach (DB::table('merchant_product_exts')->cursor() as $stock) {
        $count = DB::table('merchant_after_sales_tickets')->where('product_id', $stock->product_id)->where('shop_id', $stock->shop_id)
            ->whereIn('status', ['open', 'processing'])->where('locks_maintenance_stock', 1)->where('maintenance_released', 0)->count();
        if ($count !== $stock->maintenance_stock) {
            $checks['仓管'][] = ['product_id' => $stock->product_id, 'quantity_diff' => $stock->maintenance_stock - $count,
                'reason' => '检查手工转维保和未结工单'];
        }
    }
    foreach (DB::table('skill_compatibility_evidence')->whereIn('result', ['pass', 'verified', 'success'])->cursor() as $row) {
        if (! $row->verified_by || ! $row->device_did || ! $row->asset_hash || str_contains((string) $row->source, 'developer')) {
            $checks['适配审核'][] = ['evidence_id' => $row->id, 'reason' => '复核来源、机身和资产摘要'];
        }
    }
    foreach ($checks as $owner => $rows) {
        echo json_encode(['role' => $owner, 'count' => count($rows), 'status' => $rows ? '待人工核对' : '本库未发现',
            'rows' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }
} finally {
    DB::rollBack();
}
