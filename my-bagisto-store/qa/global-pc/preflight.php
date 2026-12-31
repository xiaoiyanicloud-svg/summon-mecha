<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use PDO;
use RuntimeException;

const DATABASE = 'summon_mecha_step10_test';

function demand(bool $ok, string $code): void
{
    if (! $ok) {
        throw new RuntimeException($code);
    }
}

function canonical(string $path): string
{
    $real = realpath($path);
    demand($path !== '' && $real !== false, 'PATH_MISSING');

    return DIRECTORY_SEPARATOR === '\\' ? strtolower($real) : $real;
}

/** 不加载框架、项目 .env 或缓存。只允许受控启动器的单区进程。 */
function target(): array
{
    demand(in_array(PHP_SAPI, ['cli', 'cli-server'], true), 'SAPI');
    demand(getenv('APP_ENV') === 'testing', 'APP_ENV');
    demand(getenv('DB_CONNECTION') === 'mysql' && getenv('DB_DATABASE') === DATABASE, 'DATABASE');
    foreach (['DB_URL', 'DATABASE_URL', 'DB_SOCKET', 'DB_PREFIX', 'DB_READ_HOST', 'DB_WRITE_HOST',
        'MYSQL_ATTR_SSL_CA', 'DB_QUEUE_CONNECTION', 'PHPRC', 'MYSQL_PWD'] as $override) {
        demand(in_array(getenv($override), [false, ''], true), 'OVERRIDE');
    }

    $expect = json_decode((string) getenv('PC_QA_TARGET'), true, 16, JSON_THROW_ON_ERROR);
    demand(is_array($expect) && in_array($expect['region'] ?? null, ['cn', 'intl'], true), 'REGION');
    $r = $expect['region'];
    demand(getenv('PC_QA_REGION') === $r, 'REGION');
    demand(in_array($expect['role'] ?? '', ['app', 'schema', 'region', 'deploy', 'stock', 'events', 'staff', 'feed', 'catalog', 'pc_http', 'py01_hook'], true), 'ROLE');
    demand((bool) preg_match('/^[a-f0-9]{32}$/D', $expect['batch'] ?? ''), 'BATCH');
    $account = 'qa_'.$r.'_'.$expect['role'].'_'.substr($expect['batch'], 0, 8);
    demand(getenv('DB_USERNAME') === $account && strlen((string) getenv('DB_PASSWORD')) >= 32, 'ACCOUNT');
    demand(getenv('DB_HOST') === '127.0.0.1' && is_int($expect['port']) && $expect['port'] > 1024
        && $expect['port'] <= 65535 && getenv('DB_PORT') === (string) $expect['port'], 'ENDPOINT');

    $root = canonical($expect['root']);
    demand(str_starts_with(basename($root), 'summon-pc-') && canonical(sys_get_temp_dir()) === dirname($root), 'LAB_ROOT');
    demand(hash_equals($expect['batch'], trim((string) file_get_contents($root.'/.batch'))), 'BATCH');
    $dir = $root.DIRECTORY_SEPARATOR.$r;
    demand(canonical($dir) === $dir && canonical($dir.'/data') === $dir.DIRECTORY_SEPARATOR.'data', 'DATA_PATH');
    $app = $dir.DIRECTORY_SEPARATOR.'app';
    demand(canonical($app) === $app && canonical((string) getcwd()) === $app, 'WORKDIR');
    foreach (['.env', '.env.testing'] as $name) {
        demand(! file_exists($app.'/'.$name) && ! is_link($app.'/'.$name), 'ENV_FILE');
    }
    $cache = (string) getenv('APP_CONFIG_CACHE');
    demand(basename($cache) === 'config.php' && is_dir(dirname($cache))
        && canonical(dirname($cache)) === $app.DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache'
        && ! file_exists($app.'/bootstrap/cache/config.php') && ! is_link($app.'/bootstrap/cache/config.php'), 'CONFIG_CACHE');

    $uuid = parse_ini_file($dir.'/data/auto.cnf', false, INI_SCANNER_RAW)['server-uuid'] ?? '';
    demand((bool) preg_match('/^[a-f0-9-]{36}$/D', $uuid) && hash_equals($uuid, $expect['uuid']), 'DISK_ID');
    demand(is_int($expect['pid']) && $expect['pid'] > 0
        && trim((string) file_get_contents($dir.'/service.pid')) === (string) $expect['pid'], 'PROCESS_ID');

    return array_merge($expect, ['account' => $account, 'dir' => $dir]);
}

/** 对当前连接核实服务器、授权和受控初始化标记，拒绝额外授权或通配库名。 */
function prove(PDO $pdo, array $e): array
{
    $row = $pdo->query('SELECT DATABASE() db, CURRENT_USER() account, @@server_uuid uuid, @@port port,
        @@datadir storage, @@pid_file pid_file, @@server_id instance, @@secure_file_priv file_scope,
        @@global.bind_address address, VERSION() version')->fetch(PDO::FETCH_ASSOC);
    demand($row['db'] === DATABASE && $row['account'] === $e['account'].'@127.0.0.1', 'CONNECTED_USER');
    demand(hash_equals($e['uuid'], $row['uuid']), 'UUID');
    demand((int) $row['port'] === $e['port'], 'PORT');
    demand($row['address'] === '127.0.0.1', 'BIND_ADDRESS');
    demand($row['file_scope'] === null || $row['file_scope'] === 'NULL', 'FILE_SCOPE');
    demand((int) $row['instance'] === $e['serverId'], 'INSTANCE');
    demand(canonical($row['storage']) === canonical($e['dir'].'/data')
        && canonical($row['pid_file']) === canonical($e['dir'].'/service.pid'), 'STORAGE');

    $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    $wanted = in_array($e['role'], ['region', 'stock', 'events', 'staff', 'feed', 'catalog', 'pc_http', 'py01_hook'], true) ? ['SELECT'] : ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];
    if ($e['role'] === 'schema') {
        $wanted = array_merge($wanted, ['CREATE', 'ALTER', 'DROP', 'INDEX', 'REFERENCES']);
    }
    if ($e['role'] === 'deploy') {
        $wanted = array_merge($wanted, ['CREATE', 'ALTER', 'INDEX', 'REFERENCES', 'TRIGGER']);
    }
    sort($wanted);
    $usage = $local = 0;
    $tables = match ($e['role']) {
        'stock' => ['product_inventories' => ['UPDATE']],
        'feed' => [
            'business_event_receipts' => ['INSERT'], 'business_outbox' => ['UPDATE'],
            'catalog_sync_cursors' => ['INSERT', 'UPDATE'],
        ],
        'catalog' => [
            'catalog_sync_cursors' => ['INSERT', 'UPDATE'], 'catalog_inbox' => ['INSERT', 'UPDATE'],
            'business_event_receipts' => ['INSERT'], 'master_releases' => ['INSERT'],
            'local_catalog_links' => ['UPDATE'], 'catalog_asset_receipts' => ['UPDATE'],
        ],
        'staff' => [
            'business_markets' => ['UPDATE'], 'market_features' => ['INSERT', 'UPDATE'],
            'admin_audit_exports' => ['INSERT', 'UPDATE'],
            'market_resource_pauses' => ['INSERT'],
            ...($e['region'] === 'intl' ? ['offer_price_reviews' => ['UPDATE'], 'offer_prices' => ['INSERT']] : []),
            'site_listings' => ['INSERT', 'UPDATE'], 'market_offers' => ['INSERT', 'UPDATE'], 'listing_decisions' => ['INSERT'],
            ($e['region'] === 'cn' ? 'merchant_partner_links' : 'regional_partners') => ['INSERT', 'UPDATE'],
            'partner_capabilities' => ['INSERT', 'UPDATE'], 'partner_decisions' => ['INSERT'], 'partner_obligations' => ['UPDATE'],
            'admin_switch_sessions' => ['INSERT', 'UPDATE'],
            'admin_region_grants' => ['UPDATE'], 'admin_identity_links' => ['UPDATE'],
            'admin_switch_tickets' => ['INSERT', 'UPDATE'], 'admin_region_audits' => ['INSERT'],
            'business_idempotency_keys' => ['INSERT', 'UPDATE'],
        ],
        'events' => [
            'business_outbox' => ['INSERT', 'UPDATE'], 'business_event_receipts' => ['INSERT'],
            'operation_log' => ['INSERT'], 'jobs' => ['DELETE', 'INSERT', 'UPDATE'], 'failed_jobs' => ['INSERT'],
        ],
        'pc_http' => [
            'business_idempotency_keys' => ['INSERT', 'UPDATE'], 'pc_identity_challenges' => ['INSERT', 'UPDATE'],
            'pc_customer_links' => ['INSERT', 'UPDATE'], 'customers' => ['INSERT', 'UPDATE'],
            'advisor_sessions' => ['INSERT', 'UPDATE'], 'advisor_turn_keys' => ['INSERT', 'UPDATE'],
            'advisor_decisions' => ['INSERT'], 'advisor_interactions' => ['INSERT'],
            'business_outbox' => ['INSERT', 'UPDATE'], 'operation_log' => ['INSERT'],
        ],
        'py01_hook' => [
            'payment_event_receipts' => ['INSERT', 'UPDATE'], 'regional_money_entries' => ['INSERT'],
            'payment_attempts' => ['UPDATE'], 'reconciliation_cases' => ['INSERT', 'UPDATE'],
            'orders' => ['UPDATE'], 'business_outbox' => ['INSERT', 'UPDATE'], 'operation_log' => ['INSERT'],
        ],
        default => [],
    };
    foreach ($grants as $line) {
        demand(! str_contains($line, 'WITH GRANT OPTION'), 'PRIVILEGE');
        if (str_starts_with($line, 'GRANT USAGE ON *.* TO ')) {
            $usage++;
            continue;
        }
        if (preg_match('/^GRANT ([A-Z, ]+) ON `'.DATABASE.'`\.`([a-z_]+)` TO /D', $line, $match)) {
            $permissions = explode(', ', $match[1]);
            sort($permissions);
            demand(($tables[$match[2]] ?? null) === $permissions, 'PRIVILEGE');
            unset($tables[$match[2]]);
            continue;
        }
        $scope = ' ON '.chr(96).str_replace('_', '\\_', DATABASE).chr(96).'.* TO ';
        demand(str_starts_with($line, 'GRANT ') && str_contains($line, $scope), 'PRIVILEGE');
        $granted = explode(', ', substr(explode($scope, $line, 2)[0], 6));
        sort($granted);
        demand($granted === $wanted, 'PRIVILEGE');
        $local++;
    }
    demand($local === 1 && $usage === 1 && $tables === [], 'GRANT_COUNT');

    $markers = $pdo->query('SELECT batch_id, region_code, instance_uuid FROM qa_pc_identity')->fetchAll(PDO::FETCH_NUM);
    demand($markers === [[$e['batch'], $e['region'], $e['uuid']]], 'MARKER');

    return [
        'region' => $e['region'], 'role' => $e['role'], 'database' => $row['db'],
        'mysql' => $row['version'], 'fingerprint' => substr(hash('sha256', $row['uuid']), 0, 16),
    ];
}

function check(): array
{
    $e = target();
    $pdo = new PDO(
        'mysql:host=127.0.0.1;port='.$e['port'].';dbname='.DATABASE.';charset=utf8mb4',
        $e['account'], getenv('DB_PASSWORD'),
        [PDO::ATTR_TIMEOUT => 2, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false]
    );

    return [prove($pdo, $e), $pdo];
}

/** 避免把连接串、账号、文件路径或 SQL 放进错误报告。 */
function reason(\Throwable $error): string
{
    if ($error instanceof \PDOException) {
        return 'MYSQL_'.(int) ($error->errorInfo[1] ?? 0);
    }

    return get_class($error) === RuntimeException::class && preg_match('/^[A-Z_]+$/D', $error->getMessage())
        ? $error->getMessage() : 'READ_FAILED';
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        [$identity, $pdo] = check();
        $stats = $pdo->query("SHOW GLOBAL STATUS WHERE Variable_name IN
            ('Com_insert','Com_update','Com_delete','Com_replace','Com_create_table','Com_alter_table','Com_drop_table')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        demand(count($stats) === 7, 'OBSERVATIONS');
        echo json_encode(['ok' => true, 'identity' => $identity, 'writes' => $stats], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'code' => reason($e)]).PHP_EOL;
        exit(2);
    }
}
