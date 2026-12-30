<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$target, $pdo] = check();
    demand($target['role'] === 'deploy' && $target['region'] === 'cn', 'QA_DEPLOY_ONLY');
    $input = json_decode(stream_get_contents(STDIN), true, 4, JSON_THROW_ON_ERROR);
    $q = $pdo->prepare('SELECT id FROM master_records WHERE master_uuid=? AND current_version=0');
    $q->execute([$input['master_uuid']]);
    $id = (int) $q->fetchColumn();
    demand($id > 0, 'SYNTHETIC_DRAFT');
    // 仅本次隔离样本拒绝事件写入。临时实例随本批回收，未改变其他主档及业务代码。
    $pdo->exec("CREATE TRIGGER qa_block_master BEFORE INSERT ON business_outbox FOR EACH ROW BEGIN
        IF NEW.aggregate_type='catalog_master' AND NEW.aggregate_id=$id THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA_OUTBOX_DENIED';
        END IF;
        END");
    echo json_encode(['ok' => true, 'values' => ['armed' => true]]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
