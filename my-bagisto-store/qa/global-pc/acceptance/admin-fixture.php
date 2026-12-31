<?php

declare(strict_types=1);

namespace GlobalPc\Qa;
require_once ini_get('auto_prepend_file');

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema','QA_ADMIN');
    $data=[];
    $pdo->beginTransaction();
    if ($t['region']==='intl') {
        if ($argv[1]==='counterexample') {
            demand((int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn()===0,'EMPTY_INTL');
            $pdo->exec("INSERT INTO customers (id,first_name,last_name,email,customer_group_id,channel_id,status,is_verified)
                VALUES (1,'QA Foreign','Only','foreign-only@example.invalid',1,1,1,1)");
            $pdo->exec("INSERT INTO orders (id,increment_id,customer_id,is_guest,channel_id,channel_name,customer_email,customer_first_name,
                order_currency_code,channel_currency_code,base_currency_code,status,grand_total,base_grand_total,created_at,updated_at)
                VALUES (2,'QA-INTL-ONLY',1,0,1,'QA','foreign-only@example.invalid','QA Foreign','USD','USD','USD','pending',8794.55,8794.55,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
        }
        $data['customer']=$pdo->query("SELECT id,status,email='foreign-only@example.invalid' AS synthetic FROM customers")->fetchAll(\PDO::FETCH_ASSOC);
        $data['order']=$pdo->query("SELECT id,status,increment_id,grand_total FROM orders")->fetchAll(\PDO::FETCH_ASSOC);
        foreach (['shipments','notifications','product_inventories','order_items'] as $k) $data[$k]=(int)$pdo->query('SELECT COUNT(*) FROM '.$k)->fetchColumn();
    } else {
        demand($t['region']==='cn' && $argv[1]==='read','CN');
        demand((int)$pdo->query("SELECT COUNT(*) FROM products WHERE sku='QA-BASE-501'")->fetchColumn()===1,'SYNTHETIC');
        foreach ([
            'orders'=>'SELECT id,increment_id,status,base_grand_total,created_at FROM orders ORDER BY id',
            'lines'=>'SELECT id,order_id,qty_ordered,qty_shipped,qty_canceled FROM order_items ORDER BY id',
            'addresses'=>'SELECT order_id,address_type FROM addresses WHERE order_id IS NOT NULL ORDER BY order_id,id',
            'stock'=>'SELECT inventory_source_id,product_id,qty,vendor_id FROM product_inventories ORDER BY id',
            'reserved'=>'SELECT product_id,qty FROM product_ordered_inventories ORDER BY id',
            'shipments'=>'SELECT order_id,total_qty,track_number,order_address_id FROM shipments ORDER BY id',
            'shipping'=>'SELECT order_item_id,qty FROM shipment_items ORDER BY id',
            'notices'=>'SELECT order_id,notifications.read AS viewed FROM notifications ORDER BY id',
            'payments'=>'SELECT order_id,status,amount FROM payment_transaction ORDER BY id'
        ] as $key=>$sql) $data[$key]=$pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
        $data['customers']=(int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
    }
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e).($e instanceof \PDOException ? ($e->errorInfo[1]??0) : '')]);
    exit(1);
}
