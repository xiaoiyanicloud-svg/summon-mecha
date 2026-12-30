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
    } elseif ($step === 'stream') {
        $out['versions'] = $pdo->query("SELECT r.master_uuid, r.version, r.stream_seq, r.event_id, r.action, r.digest,
            b.aggregate_id = m.id AS local_key, b.aggregate_seq = r.version AS matched_version, b.event_type,
            JSON_UNQUOTE(JSON_EXTRACT(b.payload,'$.digest')) = r.digest AS matched_digest,
            b.processed_at IS NULL AS undelivered,
            d.reviewer_ref <> IFNULL(p.author_ref,'') AS independent,
            a.event_ref = r.event_id AS audited,
            IFNULL(JSON_EXTRACT(r.payload, '$.scope.INTL'), '[]') AS intl_scope
            FROM master_releases r JOIN master_records m ON m.master_uuid=r.master_uuid
            LEFT JOIN business_outbox b ON r.event_id=b.event_id
            LEFT JOIN catalog_release_decisions d ON r.event_id=d.event_id
            LEFT JOIN master_drafts p ON d.draft_ref=p.ref
            LEFT JOIN admin_region_audits a ON a.event_ref=r.event_id ORDER BY r.stream_seq")->fetchAll(\PDO::FETCH_ASSOC);
        $out['cursor'] = (int) $pdo->query("SELECT contiguous_seq FROM catalog_sync_cursors
            WHERE stream='catalog.v1' AND consumer='publisher'")->fetchColumn();
        $out['receipts'] = (int) $pdo->query("SELECT COUNT(*) FROM business_idempotency_keys
            WHERE operation IN ('catalog.master.publish','catalog.master.withdraw')")->fetchColumn();
        $out['events'] = (int) $pdo->query("SELECT COUNT(*) FROM business_outbox WHERE aggregate_type='catalog_master'")->fetchColumn();
        $out['private'] = (int) $pdo->query("SELECT COUNT(*) FROM business_outbox WHERE aggregate_type='catalog_master'
            AND payload REGEXP 'release_note|source_key|subject|draft_ref|author|reviewer|technical|customer|supplier|file_path|price'")->fetchColumn();
        $out['decisions'] = (int) $pdo->query("SELECT COUNT(*) FROM catalog_release_decisions")->fetchColumn();
    } else {
        throw new \RuntimeException('UNKNOWN_STEP');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'values' => $out], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
