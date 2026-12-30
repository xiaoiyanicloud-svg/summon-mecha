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
    } elseif (in_array($step, ['local-seed', 'local-proof', 'withdraw-marker'], true)) {
        if ($step === 'local-seed') {
            $brand = (int) $pdo->query("SELECT id FROM attributes WHERE code='brand'")->fetchColumn();
            demand($brand > 0 && ! $pdo->query('SELECT COUNT(*) FROM products WHERE id BETWEEN 501 AND 507')->fetchColumn(), 'EMPTY_SKUS');
            $pdo->exec("INSERT INTO attribute_options (attribute_id,admin_name,sort_order) VALUES ($brand,'QA brand',99)");
            $option = (int) $pdo->lastInsertId();
            $pdo->exec("INSERT INTO catalog_brands (code,name,attribute_option_id) VALUES ('qa-x','QA brand',$option)");
            $out['brand'] = (int) $pdo->lastInsertId();
            $category = (int) $pdo->query('SELECT id FROM categories WHERE parent_id IS NULL LIMIT 1')->fetchColumn();
            $out['category'] = $category;
            $channel = (int) $pdo->query("SELECT id FROM channels WHERE code='default'")->fetchColumn();
            $price = $target['region'] === 'cn' ? 119 : 235;
            foreach (range(501, 507) as $id) {
                $sku = 'QA-LINK-'.$id;
                $pdo->exec("INSERT INTO products (id,sku,type,attribute_family_id) VALUES ($id,'$sku','simple',1)");
                if ($id !== 507) {
                    $pdo->exec("INSERT INTO product_channels (product_id,channel_id) VALUES ($id,$channel)");
                }
                $pdo->exec("INSERT INTO product_categories (product_id,category_id) VALUES ($id,$category)");
                $pdo->exec("INSERT INTO product_attribute_values (product_id,attribute_id,integer_value,unique_id)
                    VALUES ($id,$brand,$option,'$id|$brand')");
                foreach (['zh_CN','en','ja'] as $locale) {
                    if ($id === 506 && $locale === 'ja') {
                        continue;
                    }
                    $status = $id % 2;
                    $pdo->exec("INSERT INTO product_flat (product_id,sku,channel,locale,name,status,price)
                        VALUES ($id,'$sku','default','$locale','QA name $locale',$status,$price)");
                }
            }
            $stmt = $pdo->prepare("INSERT INTO master_releases (master_uuid,version,stream_seq,event_id,action,
                schema_version,payload,digest,approved_actor_ref,published_at,valid_until,created_at)
                VALUES (?,1,?,?,'publish',1,?,?,?,UTC_TIMESTAMP(6),'2099-01-01',UTC_TIMESTAMP(6))");
            foreach ($input['fixture'] as $i => $row) {
                $stmt->execute([$row['uuid'], $i + 1, $row['event'], $row['payload'], $row['digest'], $row['actor']]);
            }
        } elseif ($step === 'withdraw-marker') {
            // 在独立样本上模拟已记录的撤回水位，验证重新导入不能使其复活。
            demand($pdo->exec("UPDATE local_catalog_links SET state='withdrawn',withdrawn_version=2,
                row_version=row_version+1 WHERE local_kind='product' AND local_id=502 AND accepted_version=1") === 1, 'MARKER');
        }
        $out['local'] = $pdo->query("SELECT p.sku, f.status, f.price, COUNT(*) AS locales FROM products p
            JOIN product_flat f ON f.product_id=p.id WHERE p.id BETWEEN 501 AND 507
            GROUP BY p.sku,f.status,f.price ORDER BY p.sku")->fetchAll(\PDO::FETCH_ASSOC);
        $out['edges'] = $pdo->query("SELECT p.sku, pc.channel_id, cg.category_id, pav.integer_value AS brand_option
            FROM products p LEFT JOIN product_channels pc ON pc.product_id=p.id
            LEFT JOIN product_categories cg ON cg.product_id=p.id
            JOIN product_attribute_values pav ON pav.product_id=p.id
            JOIN attributes a ON a.id=pav.attribute_id AND a.code='brand'
            WHERE p.id BETWEEN 501 AND 507 ORDER BY p.sku,pc.channel_id,cg.category_id")->fetchAll(\PDO::FETCH_ASSOC);
        $out['links'] = $pdo->query('SELECT local_id,origin,public_ref,master_uuid,source_sku_id,accepted_version,
            withdrawn_version,state,row_version FROM local_catalog_links ORDER BY local_id')->fetchAll(\PDO::FETCH_ASSOC);
        $out['reviews'] = $pdo->query('SELECT state, COUNT(*) FROM local_catalog_reviews GROUP BY state')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $out['sent'] = (int) $pdo->query("SELECT COUNT(*) FROM business_outbox WHERE event_type LIKE 'catalog.%'")->fetchColumn();
        $out['releases'] = (int) $pdo->query('SELECT COUNT(*) FROM master_releases')->fetchColumn();
    } else {
        throw new \RuntimeException('UNKNOWN_STEP');
    }
    $pdo->commit();
    echo json_encode(['ok' => true, 'values' => $out], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'at' => $e->getLine(), 'code' => reason($e)]);
    exit(1);
}
