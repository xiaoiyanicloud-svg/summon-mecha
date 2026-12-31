<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && in_array($t['region'],['cn','intl'],true),'QA_ONLY');
    $pdo->beginTransaction();
    $intl=$t['region']==='intl';
    $m=$intl?'test-a':'test-cn';
    $id=$intl?101:1;
    demand($pdo->query("SELECT id FROM business_markets WHERE id=1 AND code='$m' AND country='ZZ'")->fetchColumn()===1,'SYNTHETIC_MARKET');
    demand($pdo->query("SELECT id FROM customers WHERE email='case01@example.invalid'")->fetchColumn()===$id,'SYNTHETIC_USER');
    $q="FROM service_areas WHERE id=12 AND market_id=1 AND area_code='test-2' AND city_code='City2' AND mode='shipping'";
    if ($argv[1]==='init') {
        $state=$pdo->query("SELECT status $q")->fetchColumn();
        demand($state==='paused','INITIAL_AREA');
        demand($pdo->exec("UPDATE service_areas SET status='published' WHERE id=12 AND market_id=1 AND status='paused'")===1,'TEMPORARY_AREA');
    } else {
        demand($argv[1]==='read','READ_ONLY');
    }
    $data=['id'=>$id,'area'=>$pdo->query("SELECT ref $q AND status='published'")->fetchColumn()];
    $data['addresses']=$pdo->query("SELECT id,default_address,city,LEFT(SHA2(address,256),16) line_hash FROM addresses
        WHERE customer_id=$id AND address_type='customer' AND order_id IS NULL AND cart_id IS NULL ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    $data['orders']=$pdo->query("SELECT id,status,grand_total,customer_id,is_guest FROM orders ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    $data['ships']=$pdo->query("SELECT id,order_id,address_type,default_address,LEFT(SHA2(address,256),16) line_hash FROM addresses WHERE order_id IS NOT NULL ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    $data['saved']=$pdo->query("SELECT product_id FROM wishlist_items WHERE customer_id=$id ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
    $data['scopes']=$pdo->query("SELECT market_id,kind,record_id FROM pc_asset_scopes WHERE customer_id=$id ORDER BY kind,record_id")->fetchAll(\PDO::FETCH_ASSOC);
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
