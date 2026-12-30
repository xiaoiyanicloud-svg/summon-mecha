<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$target, $pdo] = check();
    demand($target['role'] === 'schema', 'CATALOG_FIXTURE');
    $input = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $step = $argv[1] ?? '';
    $out = [];
    $pdo->beginTransaction();
    if ($step === 'registry') {
        $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('master_records','master_drafts','master_releases') ORDER BY TABLE_NAME")->fetchAll(\PDO::FETCH_COLUMN);
        $out['present'] = $tables;
        $out['audits'] = $pdo->query("SELECT result, COUNT(*) FROM admin_region_audits WHERE action LIKE 'catalog.master.%'
            GROUP BY result ORDER BY result")->fetchAll(\PDO::FETCH_KEY_PAIR);
        if (in_array('master_records', $tables, true)) {
            $out['bindings'] = $pdo->query("SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
                FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME IN ('master_records','master_drafts') AND REFERENCED_TABLE_NAME IS NOT NULL
                ORDER BY COLUMN_NAME")->fetchAll(\PDO::FETCH_NUM);
            $out['records'] = $pdo->query('SELECT master_uuid, kind, current_version, status, row_version FROM master_records
                ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
            $out['drafts'] = $pdo->query("SELECT status, COUNT(*) FROM master_drafts GROUP BY status ORDER BY status")
                ->fetchAll(\PDO::FETCH_KEY_PAIR);
            $out['published'] = (int) $pdo->query("SELECT COUNT(*) FROM master_releases")->fetchColumn();
            $out['unexpected'] = (int) $pdo->query("SELECT COUNT(*) FROM master_drafts WHERE payload REGEXP
                'file_path|file_name|price|contact|customer|sales_count|@|stock|inventory|supplier|source_key|sourceSkuId'")->fetchColumn();
        }
    } else {
        throw new \RuntimeException('UNKNOWN_STEP');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'values' => $out], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
