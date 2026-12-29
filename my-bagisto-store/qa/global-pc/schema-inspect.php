<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$id, $pdo] = check();
    demand($id['role'] === 'app', 'ROLE');
    $mode = $argv[1] ?? '';
    $counts = [];
    $facts = [];
    foreach (['admins', 'customers', 'roles', 'orders', 'order_payment', 'products', 'product_inventories',
        'inventory_sources', 'channels', 'channel_inventory_sources', 'currencies', 'locales',
        'payment_transaction', 'personal_access_tokens', 'device_binding', 'merchant_profiles',
        'skill_entitlements', 'marketing_events', 'core_config'] as $name) {
        $rows = $pdo->query('SELECT * FROM '.$name)->fetchAll(\PDO::FETCH_ASSOC);
        $counts[$name] = count($rows);
        $facts[$name] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }
    $out = ['ok' => true, 'counts' => $counts, 'digest' => hash('sha256', implode('', $facts))];
    if ($mode === 'after') {
        $out['indices'] = $pdo->query("SELECT table_name, index_name, non_unique,
            GROUP_CONCAT(column_name ORDER BY seq_in_index) parts FROM information_schema.statistics
            WHERE table_schema=DATABASE() AND table_name IN ('region_identity','business_markets','service_areas','market_features')
            GROUP BY table_name, index_name, non_unique ORDER BY table_name, index_name")->fetchAll(\PDO::FETCH_NUM);
        $keys = $pdo->query("SELECT table_name,column_name,referenced_table_name,referenced_column_name
            FROM information_schema.key_column_usage WHERE table_schema=DATABASE()
            AND referenced_table_name IS NOT NULL ORDER BY table_name, column_name")->fetchAll(\PDO::FETCH_NUM);
        $out['foreignKeys'] = count($keys);
        $out['orphanRelations'] = [];
        foreach ($keys as [$table, $column, $parent, $ref]) {
            demand((bool) preg_match('/^[A-Za-z0-9_]+$/D', $table.$column.$parent.$ref), 'NAME');
            $q = 'SELECT 1 FROM %s c LEFT JOIN %s p ON c.%s=p.%s WHERE c.%s IS NOT NULL AND p.%s IS NULL LIMIT 1';
            $quote = static fn ($name) => chr(96).$name.chr(96);
            $statement = sprintf($q, ...array_map($quote, [$table, $parent, $column, $ref, $column, $ref]));
            if ($pdo->query($statement)->fetchColumn()) {
                $out['orphanRelations'][] = $table.'.'.$column;
            }
        }
        $out['identityProtected'] = [];
        foreach ([
            'extra' => 'INSERT INTO region_identity SELECT 2,region,instance_tag,environment,schema_rev,verified_at FROM region_identity',
            'overwrite' => 'UPDATE region_identity SET environment=environment WHERE id=1',
        ] as $case => $sql) {
            try {
                $pdo->exec($sql);
                demand(false, 'IDENTITY_WRITABLE');
            } catch (\PDOException $e) {
                demand($e->getCode() === '45000' && str_contains($e->getMessage(), 'REGION_IDENTITY_PROTECTED'), 'TRIGGER');
                $out['identityProtected'][] = $case;
            }
        }
    }
    echo json_encode($out, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => reason($e), 'line' => $e->getLine()]);
    exit(1);
}
