<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$target, $pdo] = check();
    demand($target['role'] === 'schema' && $target['region'] === 'cn', 'GRID_FIXTURE');
    demand((int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn() === 1, 'SINGLE_SYNTHETIC');
    $pdo->beginTransaction();
    $insert = $pdo->prepare("INSERT INTO customers (first_name,last_name,email,password,channel_id,customer_group_id,status,is_verified,created_at,updated_at)
        SELECT '合成',?,?,password,channel_id,customer_group_id,1,1,UTC_TIMESTAMP(),UTC_TIMESTAMP()
        FROM customers WHERE email='case01@example.invalid'");
    for ($index = 10; $index < 23; $index++) {
        $insert->execute(['验证'.$index, 'grid'.$index.'@example.invalid']);
        demand($insert->rowCount() === 1, 'GRID_ROW');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'customers' => (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn()]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => reason($e), 'at' => $e->getLine()]);
    exit(1);
}
