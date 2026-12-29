<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionalResources;
use Webkul\Shop\Services\Region\RegionalSchema;
use Webkul\Shop\Services\Region\RegionRuntime;

require __DIR__.'/laravel.php';

// 仅覆盖本次停写的合成业务集。数据库身份、密钥、系统表和原实例目录均不在可载入范围。
const TABLES = [
    'admins', 'business_markets', 'service_areas', 'market_features', 'customers', 'products',
    'product_channels', 'orders', 'payment_transaction', 'order_payment', 'addresses', 'business_outbox',
    'business_event_receipts', 'operation_log', 'job_batches', 'jobs', 'failed_jobs',
];

function digest(mixed $value): string
{
    return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
}

function content(): array
{
    $sets = [];
    foreach (TABLES as $name) {
        $rows = DB::table($name)->limit(1001)->get()->all();
        demand(count($rows) <= 1000, 'SIZE');
        usort($rows, static fn ($a, $b) => strcmp(digest($a), digest($b)));
        $sets[$name] = $rows;
    }

    return $sets;
}

function referenceData(): array
{
    $rows = [];
    foreach (['roles', 'categories', 'attribute_families', 'customer_groups', 'locales', 'currencies',
        'channels', 'channel_locales', 'channel_currencies', 'channel_translations'] as $name) {
        $values = DB::table($name)->get()->map(static function ($row) use ($name) {
            unset($row->created_at, $row->updated_at);
            if ($name === 'locales') {
                // 原安装器 putFile 每次生成随机名。核对本区文件内容、来源及容器，保留目标自己的路径。
                demand(in_array($row->code, ['en', 'ja', 'zh_CN'], true), 'LOCALE');
                $original = base_path(\Webkul\Installer\Database\Seeders\Core\LocalesTableSeeder::BASE_PATH.$row->code.'.png');
                if (is_file($original)) {
                    demand((bool) preg_match('~^locales/[a-zA-Z0-9]{40}\.png$~D', (string) $row->logo_path), 'LOCALE_PATH');
                    $root = app(RegionalResources::class)->path('files');
                    $asset = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $row->logo_path);
                    demand(is_file($asset) && ! is_link($asset) && realpath($asset) === $asset
                        && hash_file('sha256', $asset) === hash_file('sha256', $original), 'LOCALE_ASSET');
                    $row->logo_path = hash_file('sha256', $asset);
                } else {
                    demand($row->logo_path === null, 'LOCALE_MISSING');
                }
            }

            return digest($row);
        })->sort()->values()->all();
        $rows[$name] = digest($values);
    }

    return $rows;
}

$step = $argv[1] ?? '';
try {
    $app = launch();
    $pin = Deployment::fromProcess();
    RegionRuntime::attach($app, $pin, 'deploy');
    $app->make(Kernel::class)->bootstrap();
    $identity = verifyApp();
    demand(PHP_SAPI === 'cli' && $identity['role'] === 'deploy' && $identity['database'] === DATABASE
        && $identity['region'] === 'intl' && $pin->value('region') === 'INTL'
        && $pin->value('environment') === 'testing', 'QA_ONLY');
    RegionalSchema::checkVersion(DB::connection()->getPdo(), $pin->value('schema_rev'));
    $expected = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $file = app(RegionalResources::class)->path('backup').DIRECTORY_SEPARATOR.'qa.checkpoint';
    $out = DB::transaction(static function () use ($file, $step, $pin, $expected) {
        $id = DB::table('region_identity')->lockForUpdate()->sole();
        demand((int) $id->id === 1 && $id->region === $pin->value('region') && $id->environment === 'testing'
            && $id->schema_rev === RegionalSchema::REVISION && $id->instance_tag === $pin->value('uuid'), 'MARKER');
        $scope = ['region' => $id->region, 'environment' => $id->environment, 'schema' => $id->schema_rev,
            'reference' => referenceData(), 'release' => $pin->value('release')];
        if ($step === 'capture') {
            demand(! $pin->stagingRecovery() && $id->verified_at !== null && ! file_exists($file), 'SOURCE');
            $sets = content();
            $manifest = $scope + ['origin' => $id->instance_tag, 'watermark' => digest($sets),
                'counts' => array_map('count', $sets), 'captured_at' => now('UTC')->toISOString()];
            $cipher = Crypt::encryptString(json_encode([$manifest, $sets], JSON_THROW_ON_ERROR));
            $handle = fopen($file, 'xb');
            demand($handle && fwrite($handle, $cipher) === strlen($cipher) && fclose($handle), 'SAVE');
            return ['manifest' => $manifest, 'sha256' => hash('sha256', $cipher)];
        }
        demand($pin->stagingRecovery() && $id->verified_at === null, 'STAGE_ONLY');
        foreach (TABLES as $name) {
            demand(! DB::table($name)->lockForUpdate()->first(), 'TARGET_NOT_EMPTY');
        }
        if ($step === 'empty') {
            return ['verified' => false, 'populated' => 0];
        }
        demand(in_array($step, ['restore', 'interrupt'], true) && ! is_link($file) && realpath($file) === $file
            && filesize($file) <= 8388608 && hash_file('sha256', $file) === $expected['sha256'], 'ARTIFACT');
        [$manifest, $sets] = json_decode(Crypt::decryptString(file_get_contents($file)), true, 40, JSON_THROW_ON_ERROR);
        demand($manifest === $expected['manifest'], 'WATERMARK');
        demand($manifest['origin'] !== $id->instance_tag, 'ORIGIN');
        foreach ($scope['reference'] as $name => $hash) {
            demand($manifest['reference'][$name] === $hash, 'REFERENCE_'.strtoupper($name));
        }
        demand(array_intersect_key($manifest, $scope) === $scope, 'SCOPE');
        demand(array_keys($sets) === TABLES, 'TABLES');
        demand($manifest['counts'] === array_map('count', $sets), 'COUNT');
        demand($manifest['watermark'] === digest($sets), 'CONTENT');
        foreach (TABLES as $name) {
            foreach ($sets[$name] as $row) {
                DB::table($name)->insert($row);
            }
            if ($name === 'orders' && $step === 'interrupt') {
                demand(false, 'INJECTED_INTERRUPT');
            }
        }
        $restored = content();
        foreach (TABLES as $name) {
            demand(digest($sets[$name]) === digest($restored[$name]), 'RECONCILE_'.strtoupper($name));
        }
        demand(digest($restored) === $manifest['watermark'], 'RECONCILE');
        demand(DB::table('region_identity')->where('id', 1)->whereNull('verified_at')
            ->update(['verified_at' => now('UTC')]) === 1, 'VERIFY');
        return ['verified' => true, 'watermark' => $manifest['watermark'], 'counts' => $manifest['counts']];
    });
    echo json_encode(['ok' => true] + $out, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    reportFailure($e, $step);
}
