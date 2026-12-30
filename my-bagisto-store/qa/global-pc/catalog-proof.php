<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$t, $pdo] = check();
    demand($t['role'] === 'schema', 'SCHEMA');
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $pdo->beginTransaction();
    if (isset($input['link'])) {
        $r = $pdo->query('SELECT master_uuid,version,digest FROM master_releases WHERE stream_seq=1')->fetch(\PDO::FETCH_ASSOC);
        $pdo->prepare("INSERT INTO local_catalog_links (origin,master_uuid,local_kind,local_id,accepted_version,
            digest,public_ref,state,created_at,updated_at) VALUES ('linked',?,'product',511,?,?,?,'unlisted',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")
            ->execute([$r['master_uuid'], $r['version'], $r['digest'], $input['link']]);
    }
    if (isset($input['conflict'])) {
        $e = $input['conflict'];
        demand($t['region'] === 'intl' && $e['stream_seq'] === 8, 'CONFLICT_ONLY');
        $pdo->prepare("INSERT INTO master_releases (master_uuid,version,stream_seq,event_id,action,schema_version,
            payload,digest,approved_actor_ref,published_at,valid_until,created_at)
            VALUES (?,?,8,?,'publish',1,?,?,?,?,?,UTC_TIMESTAMP(6))")
            ->execute([$e['master_uuid'], $e['version'], $e['event_id'], $input['body'], $input['hash'],
                $e['approved_actor_ref'], $e['published_at'], '2099-01-01']);
    }
    $queries = [
        'cursors' => "SELECT consumer,contiguous_seq,gap_from,last_error FROM catalog_sync_cursors ORDER BY consumer",
        'releases' => "SELECT stream_seq,version,action FROM master_releases ORDER BY stream_seq",
        'current' => "SELECT DISTINCT r.stream_seq,r.action FROM master_releases r
            WHERE NOT EXISTS (SELECT 1 FROM master_releases n WHERE n.master_uuid=r.master_uuid AND n.version>r.version)
            ORDER BY r.stream_seq",
        'receipts' => "SELECT consumer,COUNT(*) AS total FROM business_event_receipts GROUP BY consumer ORDER BY consumer",
        'inbox' => "SELECT stream_seq,result,confirmed_at IS NOT NULL AS confirmed FROM catalog_inbox ORDER BY stream_seq",
        'links' => "SELECT local_id,state,withdrawn_version,row_version FROM local_catalog_links ORDER BY id",
        'outbox' => "SELECT event_type,processed_at IS NOT NULL AS done FROM business_outbox WHERE aggregate_type='catalog_master' ORDER BY id",
    ];
    $result = [];
    foreach ($queries as $key => $sql) {
        $result[$key] = $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
