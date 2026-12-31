<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');

try {
    [$t, $pdo] = check();
    demand(PHP_SAPI === 'cli' && $t['role'] === 'schema' && $t['region'] === 'cn', 'CN_ADDRESS_QA_ONLY');
    $pdo->beginTransaction();
    $query = $pdo->query("SELECT a.id,a.order_id,a.city,a.address,a.additional,b.city AS billing_city,b.address AS billing_address
        FROM addresses a JOIN orders o ON o.id=a.order_id
        JOIN addresses b ON b.order_id=o.id AND b.address_type='order_billing'
        WHERE o.customer_email='case01@example.invalid' AND o.is_guest=0 AND a.address_type='order_shipping'
        AND b.city='合成城市' AND b.address='隔离样本地址' AND a.address=b.address FOR UPDATE");
    $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
    demand(count($rows) === 1, 'SINGLE_SYNTHETIC_SHIPPING');
    $row = $rows[0];
    $tag = ['source' => 'tob_single_address'];
    $source = json_decode((string) $row['additional'], true);
    $steps = [
        'inspect' => ['合成城市', $tag, '合成城市', $tag],
        'different' => ['合成城市', $tag, '另一合成城市', $tag],
        'unmarked' => ['另一合成城市', $tag, '合成城市', null],
        'restore' => ['合成城市', null, '合成城市', $tag],
    ];
    $action = $argv[1] ?? '';
    demand(isset($steps[$action]), 'ADDRESS_ACTION');
    [$oldCity, $oldTag, $city, $nextTag] = $steps[$action];
    demand($row['city'] === $oldCity && $source === $oldTag, 'UNEXPECTED_ADDRESS');
    if ($action !== 'inspect') {
        $update = $pdo->prepare("UPDATE addresses SET city=?, additional=? WHERE id=? AND order_id=? AND address_type='order_shipping'");
        $update->execute([$city, $nextTag ? json_encode($nextTag, JSON_THROW_ON_ERROR) : null, $row['id'], $row['order_id']]);
        demand($update->rowCount() === 1, 'ADDRESS_COUNT');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'data' => ['order' => (int) $row['order_id']]], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
