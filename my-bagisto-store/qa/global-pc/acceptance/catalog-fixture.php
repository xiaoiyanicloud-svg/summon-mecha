<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');
try {
    [$t,$pdo] = check();
    demand($t['role'] === 'schema' && $t['region'] === 'intl', 'SYNTHETIC_ONLY');
    $pdo->beginTransaction();
    demand($pdo->query("SELECT COUNT(*) FROM products WHERE id IN (501,503,505) AND sku=CONCAT('QA-LINK-',id)")->fetchColumn() === 3, 'QA_STOCK');
    if ($argv[1] === 'stock') {
        // 补齐既有测试工具未提供的兄弟 SKU 仓源。正式上架、关联和发布全部使用原业务入口。
        demand($pdo->exec("INSERT INTO product_inventories (product_id,inventory_source_id,vendor_id,qty)
            SELECT p.id,w.id,0,8 FROM products p JOIN inventory_sources w ON w.code='QA-WH'
            WHERE p.id IN (503,505) AND p.sku=CONCAT('QA-LINK-',p.id)") === 2, 'SIBLING_STOCK');
        $pdo->exec("UPDATE catalog_brands SET name_en='QA brand' WHERE code='qa-x'");
    } else {
        demand($argv[1] === 'observe', 'ACTION');
    }
    $data = [];
    foreach ([
        'stock' => "SELECT product_id,qty FROM product_inventories WHERE product_id IN (501,503,505) ORDER BY product_id",
        'flat' => "SELECT product_id,price,status,locale FROM product_flat WHERE product_id IN (501,503,505) ORDER BY product_id,locale",
        'decisions' => 'SELECT COUNT(*) FROM listing_decisions',
        'identity' => 'SELECT k.public_ref,k.local_id,k.master_uuid,k.accepted_version,k.withdrawn_version,k.state,l.status AS listing
            FROM local_catalog_links k LEFT JOIN site_listings l ON l.link_id=k.id ORDER BY k.local_id',
        'orders' => 'SELECT COUNT(*) FROM orders',
    ] as $name=>$sql) {
        $data[$name]=$pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    }
    $pdo->commit();
    echo json_encode(['ok'=>true, 'data'=>$data], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false, 'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
