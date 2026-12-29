<?php

declare(strict_types=1);

// 2026-12-27 内核优化计划的观察样例。默认输出观察值，--verify 对 P0 条件断言并在失败时非零退出。
// 仅加载 Composer 和内存 SQLite，不启动项目应用、读取 .env、连接设备或调用支付接口。
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Webkul\Product\Repositories\ProductRepository;
use Webkul\Shop\Http\Controllers\API\OrderController;
use Webkul\Shop\Models\DeveloperProfile;
use Webkul\Shop\Models\DeviceBinding;
use Webkul\Shop\Models\MerchantShop;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Models\SkillVersion;
use Webkul\Shop\Services\Developer\DeveloperSkillService;
use Webkul\Shop\Services\Merchant\MerchantTenantService;
use Webkul\Shop\Services\Ops\OperationLogger;
use Webkul\Shop\Services\Scenes\SceneAiDraftService;
use Webkul\Shop\Services\Scenes\SceneCatalogService;
use Webkul\Shop\Services\Scenes\SceneSchemaRegistry;
use Webkul\Shop\Services\SkillDelivery\CompatibilityService;
use Webkul\Shop\Services\SkillDelivery\SkillDeliveryAssetResolver;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (! extension_loaded('pdo_sqlite')) {
    throw new RuntimeException('请用 php -d extension=pdo_sqlite qa/core-review/reproduce.php');
}

$base = dirname(__DIR__, 2).'/my-bagisto-store';
require $base.'/vendor/autoload.php';
$app = new Application($base);
$app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
$app->instance('events', new Dispatcher($app));
$app->instance('log', new Psr\Log\NullLogger());
$app->instance('validator', new Factory(new Translator(new ArrayLoader(), 'zh_CN'), $app));
$db = new Manager($app);
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->setAsGlobal();
$db->bootEloquent();
$app->instance('db', $db->getDatabaseManager());
$app->instance('db.schema', $db->schema());
Facade::setFacadeApplication($app);
if (DB::connection()->getConfig('database') !== ':memory:') {
    throw new RuntimeException('仅限内存数据库');
}

// 只建样例读取或写入的列。无真实收款、退款、生产库存、队列和硬件依赖。
DB::statement('CREATE TABLE operation_log (id INTEGER PRIMARY KEY, actor_type, actor_id, action, target_type, target_id, payload, ip, created_at)');
DB::statement('CREATE TABLE orders (id INTEGER PRIMARY KEY, order_type, status, grand_total, order_currency_code, updated_at)');
DB::statement('CREATE TABLE after_sale (id INTEGER PRIMARY KEY, status, reviewed_at, review_note, updated_at)');
DB::statement('CREATE TABLE merchant_after_sales_tickets (
    id INTEGER PRIMARY KEY, seller_id INTEGER, after_sale_id, merchant_order_id, status, ticket_no, resolution_notes,
    refund_cents, handled_by, resolved_at, version, updated_at, shop_id, product_id, ticket_type, device_sn, requester_name,
    reason, compensation_cents, locks_maintenance_stock, maintenance_released, created_at)');
DB::statement('CREATE TABLE merchant_orders (
    id INTEGER PRIMARY KEY, seller_id INTEGER, order_no, bagisto_order_id INTEGER, fulfillment_type, status, device_sn,
    tracking_no, carrier, shipped_at, version, settled INTEGER, subtotal_cents, damage_deduct_cents, overdue_fee_cents,
    qty, product_id, shop_id, inspection_result, inspection_notes, refund_deposit_cents, inspected_at, completed_at,
    deposit_cents, returned_at, return_tracking_no, return_carrier, updated_at)');
DB::statement('CREATE TABLE merchant_product_exts (
    id INTEGER PRIMARY KEY, seller_id INTEGER, product_id INTEGER, locked_stock, maintenance_stock, rentable_stock, version, updated_at)');
DB::statement('CREATE TABLE merchant_settlements (
    id INTEGER PRIMARY KEY, settlement_no, seller_id, shop_id, period_label, orders_count, gross_amount_cents,
    damage_income_cents, platform_fee_cents, refund_deduct_cents, net_amount_cents, status, created_at, updated_at)');
DB::statement('CREATE TABLE merchant_settlement_items (
    id INTEGER PRIMARY KEY, settlement_id INTEGER, seller_id, merchant_order_id, order_no, fulfillment_type,
    gross_cents, damage_income_cents, platform_fee_cents, net_cents, created_at, updated_at)');

(require $base.'/packages/Webkul/Shop/src/Database/Migrations/2026_12_27_000001_add_order_proofs.php')->up();
(require $base.'/packages/Webkul/Shop/src/Database/Migrations/2026_12_27_000002_track_order_units.php')->up();
$funds = new Webkul\Shop\Services\Merchant\OrderFunds(new OperationLogger());
function verifyCash(string $kind, int $id, int $amount, string $ref): void
{
    global $funds;
    $record = $funds->record($kind, $id, [
        'amount_cents' => $amount, 'payment_ref' => $ref, 'occurred_at' => now(),
    ], 21);
    $funds->review($record, true, 22);
}

// 商家服务只在商品编辑时使用商品仓储。下面的动作使用真实模型和操作日志。
$merchant = new MerchantTenantService(
    (new ReflectionClass(ProductRepository::class))->newInstanceWithoutConstructor(),
    new OperationLogger()
);
$shop = new MerchantShop();
$shop->id = 9;
$shop->seller_id = 7;
$order = [
    'seller_id' => 7, 'shop_id' => 9, 'product_id' => 11, 'qty' => 1, 'version' => 1,
    'settled' => 0, 'subtotal_cents' => 10000, 'damage_deduct_cents' => 0, 'overdue_fee_cents' => 0,
];
$observed = [];

// 各例隔离。即使前一个案例已被修复，后面的案例仍能独立观察。
function observeCase(Closure $action): array
{
    DB::beginTransaction();
    try {
        return $action();
    } catch (RuntimeException $error) {
        if ($error instanceof Illuminate\Database\QueryException) {
            throw $error;
        }

        return ['stopped' => $error->getMessage()];
    } finally {
        DB::rollBack();
    }
}

$observed['A1'] = observeCase(function () use ($merchant, $shop, $order) {
    DB::table('orders')->insert(['id' => 8, 'order_type' => 'buy', 'grand_total' => 100, 'status' => 'pending']);
    DB::table('merchant_orders')->insert($order + [
        'id' => 1, 'bagisto_order_id' => 8, 'order_no' => 'M1', 'fulfillment_type' => 'sale', 'status' => 'pending_shipment',
    ]);
    $shipping = 'accepted';
    try {
        $merchant->shipOrder($shop, 3, 1, ['carrier' => 'test', 'tracking_no' => 'TEST1']);
    } catch (RuntimeException $error) {
        $shipping = $error->getMessage();
    }
    try {
        $merchant->completeOrder($shop, 3, 1);
        return ['unsafe' => true];
    } catch (RuntimeException $e) {
        if ($e->getCode() !== 409) throw $e;
    }
    return ['blocked' => str_starts_with($shipping, 'UNPAID_ORDER')
        && DB::table('merchant_orders')->value('status') === 'pending_shipment'
        && DB::table('orders')->value('status') === 'pending'
        && ! DB::table('merchant_settlements')->exists()];
});

$observed['A2'] = observeCase(function () use ($merchant, $shop, $order) {
    DB::table('merchant_orders')->insert($order + [
        'id' => 1, 'order_no' => 'M1', 'fulfillment_type' => 'sale', 'status' => 'completed', 'shipped_at' => now(), 'handed_over_at' => now(), 'handover_ref' => 'R',
    ]);
    verifyCash('merchant', 1, 10000, 'paid-A2');
    DB::table('after_sale')->insert(['id' => 1, 'status' => 'reviewing']);
    DB::table('merchant_after_sales_tickets')->insert([
        'id' => 1, 'seller_id' => 7, 'shop_id' => 9, 'after_sale_id' => 1, 'merchant_order_id' => 1,
        'status' => 'open', 'ticket_no' => 'T1', 'version' => 1,
    ]);
    $merchant->resolveAfterSalesTicket($shop, 3, 1, [
        'refund_cents' => 2000, 'status' => 'resolved', 'resolution_notes' => '同意退款',
    ]);
    $before = DB::table('after_sale')->value('status');
    $blocked = false;
    try {
        $merchant->createSettlement($shop, 3);
    } catch (RuntimeException $error) {
        $blocked = str_starts_with($error->getMessage(), 'REFUND_PENDING');
    }
    verifyCash('refund', 1, 2000, 'refund-A2');
    $settlement = $merchant->createSettlement($shop, 3);

    return [
        'after_sale' => $before, 'blocked' => $blocked, 'confirmed' => DB::table('after_sale')->value('status'), 'gross_cents' => $settlement->gross_amount_cents,
        'fee_cents' => $settlement->platform_fee_cents, 'refund_cents' => $settlement->refund_deduct_cents,
        'net_cents' => $settlement->net_amount_cents, 'items_net_cents' => $settlement->items->sum('net_cents'),
    ];
});

$observed['split'] = observeCase(function () use ($merchant, $shop, $order) {
    foreach ([1, 2, 3] as $id) {
        DB::table('merchant_orders')->insert([
            'id' => $id, 'order_no' => 'S'.$id, 'fulfillment_type' => 'sale', 'status' => 'completed',
            'shipped_at' => now(), 'handed_over_at' => now(), 'handover_ref' => 'H'.$id,
            'subtotal_cents' => 111, 'discount_cents' => 1,
        ] + $order);
        verifyCash('merchant', $id, 110, 'S'.$id);
    }
    DB::table('merchant_after_sales_tickets')->insert([
        'id' => 2, 'merchant_order_id' => 2, 'status' => 'open', 'ticket_no' => 'D2',
    ]);
    $bill = $merchant->createSettlement($shop, 3);

    return [
        'count' => $bill->orders_count, 'held' => ! DB::table('merchant_orders')->find(2)->settled,
        'gross' => $bill->gross_amount_cents, 'sum' => $bill->items->sum('net_cents'),
        'fee' => $bill->items->pluck('platform_fee_cents')->all(),
    ];
});

$observed['A3'] = observeCase(function () use ($merchant, $shop, $order) {
    DB::table('merchant_product_exts')->insert([
        'seller_id' => 7, 'product_id' => 11, 'locked_stock' => 2, 'maintenance_stock' => 0, 'rentable_stock' => 0, 'version' => 1,
    ]);
    DB::table('merchant_orders')->insert([
        'id' => 1, 'order_no' => 'M1', 'qty' => 2, 'fulfillment_type' => 'rental', 'status' => 'returned_inspecting',
    ] + $order);
    $merchant->inspectOrder($shop, 3, 1, ['inspection_result' => 'major_damage', 'inspection_notes' => '两台均送修']);
    $tickets = DB::table('merchant_after_sales_tickets')->pluck('id');
    $inRepair = DB::table('merchant_product_exts')->value('maintenance_stock');
    $partial = false;
    foreach ($tickets as $id) {
        $merchant->resolveAfterSalesTicket($shop, 3, $id, [
            'status' => 'resolved', 'release_maintenance_stock' => true, 'resolution_notes' => '全部检修完成',
        ]);
        if ($id === $tickets->first()) {
            $merchant->resolveAfterSalesTicket($shop, 3, $id, ['status' => 'resolved', 'release_maintenance_stock' => true]);
            $partial = DB::table('merchant_product_exts')->value('maintenance_stock') === 1
                && DB::table('merchant_after_sales_tickets')->where('status', 'open')->count() === 1;
        }
    }

    return [
        'partial' => $partial,
        'tickets' => $tickets->count(), 'initial_maintenance' => $inRepair,
        'after' => DB::table('merchant_product_exts')->first(['locked_stock', 'maintenance_stock', 'rentable_stock']),
    ];
});

$observed['A4'] = observeCase(function () {
    DB::table('orders')->insert(['id' => 1, 'order_type' => 'rent', 'status' => 'processing']);
    foreach (['completed', 'in_use'] as $status) {
        DB::table('merchant_orders')->insert(['bagisto_order_id' => 1, 'status' => $status]);
    }
    // 暴露列表的计数与筛选方法，跳过 HTTP 和账号解析。
    $controller = new class(new OperationLogger()) extends OrderController {
        public function results(): array
        {
            $orders = new class extends Model {
                protected $table = 'orders';
            };
            $filters = [];
            foreach (['active', 'completed'] as $state) {
                $query = $orders->newQuery();
                $this->applyListStatusFilter($query, $state);
                $filters[$state] = $query->pluck('id');
            }

            return ['counts' => $this->computeScopeCounts($orders->newQuery()), 'filter_ids' => $filters];
        }
    };

    $result = $controller->results();
    DB::table('merchant_orders')->where('id', 1)->update(['status' => 'in_use']);
    DB::table('merchant_orders')->where('id', 2)->update(['status' => 'completed']);

    $reversed = $controller->results() == $result;
    DB::table('merchant_orders')->update(['status' => 'cancelled']);
    $cancelled = $controller->results()['counts']['cancelled'];
    DB::table('merchant_orders')->where('id', 2)->update(['status' => 'in_use']);

    return $result + ['reversed' => $reversed, 'cancelled' => $cancelled, 'remaining' => $controller->results()['counts']['active']];
});

$observed['A5'] = observeCase(function () use ($merchant, $shop, $order) {
    DB::table('merchant_orders')->insert($order + [
        'id' => 1, 'order_no' => 'M1', 'fulfillment_type' => 'rental', 'status' => 'pending_shipment',
    ]);
    $rental = $merchant->shipOrder($shop, 3, 1, ['carrier' => 'test', 'tracking_no' => 'TEST1']);

    return ['status' => $rental->status, 'sn_generated' => ! empty($rental->device_sn)];
});

$observed['A6'] = observeCase(function () {
    $draft = new SceneAiDraftService(new SceneSchemaRegistry(), new SceneCatalogService());
    $result = $draft->build('2027年1月15日上午10点，上海室内展会，100人，需要2台机器人，预算8000元。', ['category' => 'enterprise'], 1);
    $suggestions = array_filter($result['suggested_fields'], fn ($field) => $field['value'] !== null);

    return [
        'fields' => count($result['suggested_fields']), 'suggestions' => array_column($suggestions, 'value', 'key'),
        'confirmed' => $result['facts'], 'products' => $result['catalog_product_ids'],
    ];
});

DB::statement('CREATE TABLE skill_versions (id INTEGER PRIMARY KEY, seller_id INTEGER, product_id, compatibility)');
DB::statement('CREATE TABLE skill_assets (id INTEGER PRIMARY KEY, skill_version_id INTEGER, file_hash, carrier_type)');
DB::statement('CREATE TABLE skill_compatibility_evidence (
    id INTEGER PRIMARY KEY, skill_version_id INTEGER, product_id, model_code, firmware_version, sdk_version,
    agent_version, development_version, device_did, carrier_type, asset_id, asset_hash, source, evidence_type, result, summary, test_context, independent_review,
    verified_by, observed_at, created_at, updated_at)');

$observed['A7'] = observeCase(function () {
    DB::table('skill_versions')->insert([
        'id' => 1, 'seller_id' => 7, 'product_id' => 31,
        'compatibility' => json_encode(['models' => [['model' => 'TEST', 'min_firmware' => '1.0']]]),
    ]);
    DB::table('skill_assets')->insert(['id' => 42, 'skill_version_id' => 1, 'file_hash' => hash('sha256', 'example'), 'carrier_type' => 'file']);
    // 保留开发者归属查询、证据落库和适配判定。模拟已选定唯一文件和已有绑定。
    $developer = new class extends DeveloperSkillService {
        public function __construct()
        {
            $this->ops = new OperationLogger();
        }
    };
    $profile = new DeveloperProfile();
    $profile->seller_id = 7;
    $saved = $developer->recordCompatibilityEvidence($profile, 1, [
        'model_code' => 'TEST', 'source' => 'device', 'evidence_type' => 'install', 'result' => 'match', 'asset_id' => 42,
    ]);
    $resolver = new class extends SkillDeliveryAssetResolver {
        public function __construct() {}

        public function resolveForVersion(
            int $versionId,
            ?string $modelCode = null,
            ?int $assetId = null,
            ?string $carrierType = null,
            ?int $sortOrder = null,
            ?string $declaredSha256 = null,
        ): ?SkillAsset {
            return SkillAsset::find(42);
        }
    };
    $compatibility = new class($resolver) extends CompatibilityService {
        public function evaluate(DeviceBinding $binding): array
        {
            return $this->evaluateAdaptation(SkillVersion::find(1), 'TEST', '2.0', $binding, ['sdk_version' => '1.1']);
        }
    };
    $binding = new DeviceBinding();
    $binding->did = 'DEVICE_TEST_A';
    $binding->bind_status = 'bound';
    $evaluation = $compatibility->evaluate($binding);
    DB::table('skill_assets')->where('id', 42)->update(['file_hash' => hash('sha256', 'replacement')]);

    return [
        'verified_by' => $saved['evidence']->verified_by, 'evidence_did' => $saved['evidence']->device_did,
        'status' => $evaluation['status'], 'checks' => array_column($evaluation['checks'], 'status', 'key'),
        'after_hash_change' => $compatibility->evaluate($binding)['status'],
    ];
});

if (in_array('--verify', $argv, true)) {
    $checks = [
        'A7 开发者无 DID 不升级，换包失效' => ($observed['A7']['status'] ?? '') === 'needs_confirmation'
            && $observed['A7']['after_hash_change'] === 'unverified',
        'A1 未付款禁止完结' => $observed['A1']['blocked'] ?? false,
        'A2 未退款不得写实退' => ($observed['A2']['after_sale'] ?? null) === 'approved'
            && $observed['A2']['blocked'] && $observed['A2']['confirmed'] === 'refunded'
            && $observed['A2']['net_cents'] === 7500 && $observed['A2']['items_net_cents'] === 7500,
        'A2 争议隔离与分摊尾差' => ($observed['split']['count'] ?? null) === 2
            && $observed['split']['held'] && $observed['split']['gross'] === 220
            && $observed['split']['sum'] === 209 && $observed['split']['fee'] === [6, 5],
        'A3 维保数量守恒' => ($observed['A3']['after']->rentable_stock ?? null) === 2
            && $observed['A3']['partial'] && $observed['A3']['tickets'] === 2
            && $observed['A3']['after']->maintenance_stock === 0 && $observed['A3']['after']->locked_stock === 0,
        'A4 混合状态唯一' => $observed['A4']['cancelled'] === 1 && $observed['A4']['remaining'] === 1
            && $observed['A4']['reversed'] && $observed['A4']['counts']['active'] === 1
            && count($observed['A4']['filter_ids']['completed']) === 0
            && count($observed['A4']['filter_ids']['active']) === 1,
        'A5 租赁出库需实机' => str_starts_with($observed['A5']['stopped'] ?? '', 'VALIDATION_ERROR:每台设备'),
    ];
    foreach ($checks as $name => $passed) {
        echo ($passed ? 'PASS ' : 'FAIL ').$name.PHP_EOL;
    }
    exit(in_array(false, $checks, true) ? 1 : 0);
}

echo json_encode($observed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
