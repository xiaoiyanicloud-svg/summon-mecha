<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='cn','CN_TEST_ONLY');
    $params=json_decode(stream_get_contents(STDIN),true,5,JSON_THROW_ON_ERROR);
    $p=$params['product'];
    demand(is_int($p) && $p>0 && $p<501,'QA_PRODUCT');
    demand($pdo->query("SELECT id FROM products WHERE sku='QA-BASE-501'")->fetchColumn()===$p,'SYNTHETIC_PRODUCT');
    demand($pdo->query("SELECT id FROM customers WHERE email='case01@example.invalid'")->fetchColumn()===1,'SYNTHETIC_USER');
    $pdo->beginTransaction();
    $stage=$argv[1];
    if ($stage==='price') {
        demand((int)$pdo->query("SELECT COUNT(*) FROM merchant_price_approvals WHERE product_id=$p")->fetchColumn()===0,'NO_PRIOR');
        $pdo->exec("INSERT INTO merchant_price_approvals (approval_ref,customer_id,product_id,sku_id,mode,qty,days,unit_cents,expires_at,approved_by,created_at)
                 VALUES ('qa-sale-approval',1,$p,0,'buy',1,1,10735,DATE_ADD(NOW(),INTERVAL 2 DAY),1,NOW())");
    } elseif ($stage==='expire') {
        demand($pdo->exec("UPDATE merchant_price_approvals SET expires_at=DATE_SUB(NOW(),INTERVAL 2 DAY) WHERE product_id=$p AND approval_ref='qa-sale-approval' AND order_id IS NULL")===1,'ONE_APPROVAL');
    } elseif ($stage==='service') {
        $pdo->exec("INSERT INTO scene_price_codes (code,created_at,updated_at) VALUES ('QA-ONLY-SERVICE',NOW(),NOW())");
        $id=(int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO scene_price_items (price_code_id,code,version,name,kind,product_id,unit,currency,unit_minor,tax_bps,charge_type,valid_from,valid_until,created_by,created_at)
            VALUES ($id,'QA-ONLY-SERVICE',1,'QA service','service',$p,'unit','CNY',12500,0,'fixed',DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_ADD(NOW(),INTERVAL 1 DAY),1,NOW())");
        $row=(int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO scene_sku_mappings (price_item_id,channel_id,product_id,mode,state,created_by,approved_by,reason,created_at,updated_at)
            VALUES ($row,1,$p,'service','approved',1,2,'QA service only',NOW(),NOW())");
    } else {
        demand($stage==='read','INVALID_STEP');
    }
    $out=[];
    foreach (['orders','scene_requests','cooperation_applications','ai_conversations','payment_transaction'] as $table) {
        demand((bool)$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='$table'")->fetchColumn(),'EXPECTED_TABLE_'.$table);
        $out[$table]=(int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }
    $out['zero']=(int)$pdo->query("SELECT COUNT(*) FROM orders WHERE grand_total=0")->fetchColumn();
    $out['claimed']=(int)$pdo->query("SELECT COUNT(*) FROM merchant_price_approvals WHERE product_id=$p AND order_id IS NOT NULL")->fetchColumn();
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$out],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
