<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Webkul\Installer\Database\Seeders;

require __DIR__.'/laravel.php';

$step = 'init';
try {
    demand(target()['role'] === 'schema', 'SCHEMA_ROLE');
    $app = launch();
    $step = 'bootstrap';
    $app->make(Kernel::class)->bootstrap();
    $identity = verifyApp();
    $step = 'empty';
    $tables = DB::select('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
    demand(count($tables) === 1 && in_array('qa_pc_identity', (array) $tables[0], true), 'NOT_EMPTY');
    $step = 'migrate';
    $start = hrtime(true);
    $exit = Artisan::call('migrate', ['--no-interaction' => true]);
    demand($exit === 0, 'MIGRATE_EXIT');
    $duration = (int) ((hrtime(true) - $start) / 1e6);
    verifyApp();
    $step = 'seed';
    $mode = $argv[1] ?? 'legacy';
    demand(in_array($mode, ['legacy', 'structure'], true), 'MODE');
    if ($mode === 'legacy') {
        // 仅补全空实例所需的旧框架基础字典，不载入默认管理员、商品、演示订单或客户。
        $params = ['default_locale' => 'zh_CN', 'allowed_locales' => ['zh_CN', 'en'],
            'default_currency' => 'CNY', 'allowed_currencies' => ['CNY']];
        $seeders = [
            Seeders\Attribute\DatabaseSeeder::class, Seeders\Category\DatabaseSeeder::class,
            Seeders\Core\DatabaseSeeder::class, Seeders\Customer\CustomerGroupTableSeeder::class,
            Seeders\Inventory\InventorySourceTableSeeder::class, Seeders\User\RolesTableSeeder::class,
        ];
        foreach (['customers', 'orders', 'admins', 'products', 'channels'] as $table) {
            demand(! DB::table($table)->exists(), 'PREEXISTING_DATA');
        }
        foreach ($seeders as $class) {
            $step = class_basename($class);
            (new $class)->setContainer($app)->run($params);
        }
        $step = 'verify';
        demand(DB::table('channels')->count() === 1 && DB::table('currencies')->value('code') === 'CNY', 'NO_CHANNEL');
    } else {
        demand(! DB::table('channels')->exists() && ! DB::table('products')->exists()
            && ! DB::table('customers')->exists(), 'STRUCTURE_EMPTY');
    }
    demand(DB::table('orders')->count() === 0 && DB::table('admins')->count() === 0, 'ESTABLISHED_DATA');
    // 按旧安装器约定在测试副本标注框架基础结构就绪，保留无 .env 的运行边界。
    demand(file_put_contents(storage_path('installed'), 'QA ONLY', LOCK_EX) !== false, 'INSTALLED_MARKER');
    $migrations = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
    $indexes = DB::select('SELECT table_name, index_name, column_name, seq_in_index FROM information_schema.statistics
        WHERE table_schema=DATABASE() ORDER BY table_name,index_name,seq_in_index');
    echo json_encode(['ok' => true, 'identity' => $identity, 'durationMs' => $duration,
        'migrations' => count($migrations), 'version' => hash('sha256', implode("\n", $migrations)),
        'indexColumns' => count($indexes), 'indexes' => hash('sha256', json_encode($indexes))], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    reportFailure($e, $step);
}
