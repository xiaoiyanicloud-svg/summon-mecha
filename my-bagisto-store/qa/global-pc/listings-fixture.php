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
    } elseif ($step === 'price-seed' && $cn) {
        demand($pdo->exec("UPDATE merchant_product_exts SET daily_rent_cents=99999 WHERE product_id=501") === 1, 'CN_PRICE');
        $pdo->exec("INSERT INTO merchant_rental_plans (product_id,seller_id,shop_id,plan_code,name,base_price_cents,price_tiers,deposit_rule)
            SELECT 501,seller_id,id,'QA-PLAN','QA',11000,JSON_ARRAY(JSON_OBJECT('min_days',7,'daily_cents',9900)),
            JSON_OBJECT('deposit_cents',15000) FROM merchant_shops WHERE code='QA-SHOP'");
        $out['plan'] = (int) $pdo->lastInsertId();
    } elseif ($step === 'price-seed' && ! $cn) {
        $pdo->exec("INSERT INTO product_channels (product_id,channel_id) SELECT 501,channel_id FROM business_markets WHERE id=2");
        $pdo->exec("INSERT INTO product_flat (product_id,sku,channel,locale,name,status,price)
            SELECT 501,sku,'qa-b',locale,name,status,price FROM product_flat WHERE product_id=501 AND channel='default'");
        $pdo->exec("INSERT INTO channel_inventory_sources (channel_id,inventory_source_id)
            SELECT c.id,s.id FROM channels c JOIN inventory_sources s ON s.code='QA-WH' WHERE c.code='qa-b'");
        $out['areas'] = $pdo->query('SELECT ref FROM service_areas WHERE market_id=2 ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
    } elseif ($step === 'stock-seed') {
        $attr = (int) $pdo->query("SELECT id FROM attributes WHERE code='manage_stock' AND type='boolean'")->fetchColumn();
        demand($attr > 0, 'STOCK_ATTRIBUTE');
        $pdo->exec("INSERT INTO product_attribute_values(product_id,attribute_id,boolean_value,unique_id) VALUES(501,$attr,1,'501|$attr')");
        $pdo->exec('INSERT INTO product_ordered_inventories (product_id,channel_id,qty) SELECT 501,channel_id,1 FROM business_markets WHERE id=1');
        if ($cn) {
            $pdo->exec("INSERT INTO product_inventories (product_id,inventory_source_id,vendor_id,qty)
                SELECT 501,c.inventory_source_id,0,8 FROM channel_inventory_sources c JOIN business_markets m ON m.channel_id=c.channel_id WHERE m.id=1 LIMIT 1");
            demand($pdo->exec("UPDATE merchant_product_skus SET rentable_stock=5,locked_stock=1,safety_stock=2 WHERE product_id=501") === 1, 'TEST_SKU');
            $pdo->exec("INSERT INTO merchant_product_skus (product_id,seller_id,shop_id,sku_code,name,daily_rent_cents,deposit_cents,rentable_stock)
                SELECT 501,seller_id,id,'QA-LINK-501-B','QA B',100,200,2 FROM merchant_shops WHERE code='QA-SHOP'");
            $pdo->exec('UPDATE merchant_product_exts SET rentable_stock=7,locked_stock=1 WHERE product_id=501');
            $pdo->exec("INSERT INTO merchant_inventory_locks (seller_id,shop_id,product_id,sku_id,action_type,qty_change,locked_after,reference_no)
                SELECT seller_id,shop_id,501,id,'rental_lock',-1,1,'QA-PARTNER' FROM merchant_product_skus WHERE sku_code='QA-LINK-501'");
        }
    } elseif ($step === 'stock-separate') {
        // 保留入口用例的三个异常市场。负例验证完成后把它们移至隔离渠道，业务市场本身不改。
        demand($pdo->exec("INSERT INTO channels (code,theme,hostname,root_category_id,default_locale_id,base_currency_id)
            SELECT 'qa-closed','default','stock-closed.example.invalid',root_category_id,default_locale_id,base_currency_id
            FROM channels WHERE code='default'") === 1, 'STOCK_CHANNEL');
        $channel = (int) $pdo->lastInsertId();
        demand($pdo->exec("UPDATE business_markets SET channel_id=$channel,policy_rev=policy_rev+1
            WHERE code IN ('hidden','unbound','paused')") === 3, 'SEPARATE_MARKETS');
    } elseif ($step === 'stock-proof') {
        $out['inventory'] = $pdo->query('SELECT product_id,qty,vendor_id FROM product_inventories WHERE product_id=501 ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['ordered'] = $pdo->query('SELECT product_id,qty FROM product_ordered_inventories WHERE product_id=501 ORDER BY channel_id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['rollup'] = $pdo->query('SELECT rentable_stock,locked_stock,maintenance_stock,version FROM merchant_product_exts WHERE product_id=501')->fetchAll(\PDO::FETCH_ASSOC);
        $out['skus'] = $pdo->query('SELECT rentable_stock,locked_stock,maintenance_stock,version FROM merchant_product_skus WHERE product_id=501 ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['locks'] = $pdo->query('SELECT action_type,qty_change,warehouse_id,locked_after FROM merchant_inventory_locks WHERE product_id=501 ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['legacy'] = $pdo->query("SELECT status,contract_status FROM merchant_orders WHERE order_no='QA-PARTNER'")->fetchAll(\PDO::FETCH_ASSOC);
        $out['orders'] = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();
        $out['events'] = (int) $pdo->query('SELECT COUNT(*) FROM business_outbox')->fetchColumn();
    } elseif ($step === 'stock-pauses') {
        $out['pauses'] = $pdo->query('SELECT market_id,version,review_count,until_at IS NULL AS indefinite FROM market_resource_pauses ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['audits'] = (int) $pdo->query("SELECT COUNT(*) FROM admin_region_audits WHERE action='resource.pause' AND result='success'")->fetchColumn();
    } elseif ($step === 'stock-change') {
        $sql = match ($input['scenario']) {
            'short' => $cn
                ? ["UPDATE merchant_product_skus SET rentable_stock=1 WHERE sku_code='QA-LINK-501'",
                    "UPDATE merchant_product_exts SET rentable_stock=3 WHERE product_id=501"]
                : ['UPDATE product_ordered_inventories SET qty=7 WHERE product_id=501'],
            'conflict' => $cn ? ['UPDATE merchant_product_exts SET rentable_stock=8 WHERE product_id=501']
                : ['UPDATE product_ordered_inventories SET qty=9 WHERE product_id=501'],
            'normal' => $cn
                ? ["UPDATE merchant_product_skus SET rentable_stock=5 WHERE sku_code='QA-LINK-501'",
                    "UPDATE merchant_product_exts SET rentable_stock=7 WHERE product_id=501"]
                : ['UPDATE product_ordered_inventories SET qty=1 WHERE product_id=501'],
            'solo' => $cn ? ["UPDATE merchant_warehouses SET status='inactive' WHERE code='QA-WH-2'"]
                : ["UPDATE product_channels SET product_id=502 WHERE product_id=501 AND channel_id=(SELECT channel_id FROM business_markets WHERE id=2)"],
            'shared' => $cn ? ["INSERT INTO merchant_warehouses (seller_id,shop_id,code,name)
                SELECT seller_id,id,'QA-WH-2','QA other' FROM merchant_shops WHERE code='QA-SHOP'"]
                : ["INSERT INTO product_channels (product_id,channel_id) SELECT 501,channel_id FROM business_markets WHERE id=2"],
            default => throw new \RuntimeException('TEST_CHANGE'),
        };
        foreach ($sql as $statement) {
            demand($pdo->exec($statement) === 1, 'STOCK_CHANGED');
        }
    } elseif ($step === 'prices') {
        $out['tables'] = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_name IN ('offer_price_reviews','offer_prices')")->fetchColumn();
        if ($cn) {
            $out['original'] = $pdo->query('SELECT s.daily_rent_cents,s.deposit_cents,e.daily_rent_cents AS aggregate_price,
                s.rentable_stock,e.rentable_stock AS aggregate_stock FROM merchant_product_skus s JOIN merchant_product_exts e
                ON e.product_id=s.product_id WHERE s.product_id=501')->fetchAll(\PDO::FETCH_ASSOC);
        } else {
            $out['prices'] = $pdo->query('SELECT r.market_id,p.tier,p.version,p.kind,p.currency,p.exponent,p.amount_minor,
                p.deposit_minor,p.state,r.status FROM offer_prices p JOIN offer_price_reviews r ON r.id=p.review_id
                ORDER BY p.id')->fetchAll(\PDO::FETCH_ASSOC);
            $out['reviews'] = $pdo->query('SELECT market_id,status FROM offer_price_reviews ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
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
