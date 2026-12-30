<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once __DIR__.'/guard.php';

try {
    [$target, $pdo] = check();
    demand($target['role'] === 'schema', 'MARKET_FIXTURE');
    $input = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    $step = $argv[1] ?? '';
    $pdo->beginTransaction();
    $out = [];
    $cn = $target['region'] === 'cn';
    if ($step === 'seed') {
        demand((int) $pdo->query("SELECT COUNT(*) FROM products WHERE id=501 AND sku='QA-LINK-501'")->fetchColumn() === 1, 'QA_PRODUCT');
        $pdo->exec("UPDATE categories SET status=1 WHERE id IN (SELECT category_id FROM product_categories WHERE product_id=501)");
        $pdo->exec("UPDATE catalog_brands SET status=1 WHERE code='qa-x'");
        if ($cn) {
            $pdo->exec("INSERT INTO merchant_product_exts (product_id,seller_id,shop_id,product_type,fulfillment_type,review_status,shelf_status,
                daily_rent_cents,deposit_cents,rentable_stock) SELECT 501,seller_id,id,'rental_robot','rental','approved','on_shelf',12345,50000,8
                FROM merchant_shops WHERE code='QA-SHOP'");
            $pdo->exec("INSERT INTO merchant_product_skus (product_id,seller_id,shop_id,sku_code,name,daily_rent_cents,deposit_cents,rentable_stock)
                SELECT 501,seller_id,id,'QA-LINK-501','QA SKU',12345,50000,8 FROM merchant_shops WHERE code='QA-SHOP'");
            $pdo->exec("INSERT INTO merchant_warehouses (seller_id,shop_id,code,name)
                SELECT seller_id,id,'QA-WH','QA source' FROM merchant_shops WHERE code='QA-SHOP'");
        } else {
            $pdo->exec("INSERT INTO inventory_sources (code,name,contact_name,contact_email,contact_number,country,state,city,street,postcode,status)
                VALUES ('QA-WH','QA source','QA','qa@example.test','000000','ZZ','S','City0','test','000000',1)");
            $id = (int) $pdo->lastInsertId();
            $pdo->exec("INSERT INTO channel_inventory_sources (channel_id,inventory_source_id) SELECT channel_id,$id FROM business_markets WHERE id=1");
            $pdo->exec("INSERT INTO product_inventories (product_id,inventory_source_id,vendor_id,qty) VALUES (501,$id,0,8)");
        }
    } elseif ($step === 'source') {
        demand(is_bool($input['enabled']), 'SOURCE');
        $pdo->prepare($cn ? "UPDATE merchant_warehouses SET status=? WHERE code='QA-WH'"
            : "UPDATE inventory_sources SET status=? WHERE code='QA-WH'")
            ->execute([$cn ? ($input['enabled'] ? 'active' : 'disabled') : (int) $input['enabled']]);
    } elseif ($step === 'observe') {
        foreach (['listings' => 'id,product_id,market_id,status,row_version,release_rev FROM site_listings',
            'offers' => 'id,market_id,source_kind,sku_kind,price_source,state FROM market_offers',
            'decisions' => 'action,version,release_rev FROM listing_decisions',
            'sources' => 'status FROM market_supply_sources', 'locales' => 'locale,status FROM catalog_localizations',
            'links' => 'origin,state FROM local_catalog_links'] as $key => $columns) {
            $out[$key] = $pdo->query('SELECT '.$columns.' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        }
        $out['events'] = (int) $pdo->query('SELECT COUNT(*) FROM business_outbox')->fetchColumn();
        $out['product'] = $pdo->query("SELECT locale,status,price FROM product_flat WHERE product_id=501 ORDER BY locale")->fetchAll(\PDO::FETCH_ASSOC);
    } else {
        throw new \RuntimeException('UNKNOWN_STEP');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'values' => $out]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
