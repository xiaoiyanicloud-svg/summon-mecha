<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');
try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl','TRADE_QA_ONLY');
    $in=json_decode(stream_get_contents(STDIN),true,12,JSON_THROW_ON_ERROR);
    $pdo->beginTransaction();
    demand((int) $pdo->query("SELECT COUNT(*) FROM business_markets WHERE id=1 AND code='test-a' AND currency='USD' AND country='ZZ'")->fetchColumn()===1,'QA_MARKET');
    demand($argv[1]==='state' && $in===[],'READ_ONLY');
    $data=[];
    foreach ([
        'claims'=>'SELECT id,order_id,order_item_id,status,type,affected_qty FROM after_sale ORDER BY id',
        'links'=>'SELECT after_sale_id,order_id,order_item_id,quantity,max_minor FROM pc_after_sale_claims ORDER BY after_sale_id',
        'allocations'=>'SELECT source_id,order_item_id,after_sale_id,attempt_id,amount_minor,quantity,status,kind FROM pc_refund_allocations ORDER BY id',
        'items'=>'SELECT id,order_id,qty_ordered,qty_shipped,qty_refunded FROM order_items ORDER BY id',
        'entries'=>'SELECT id,original_entry_id,order_id,kind,signed_minor,attempt_id,currency FROM regional_money_entries ORDER BY id',
        'reviews'=>'SELECT id,original_id,operation,amount_minor,status,version,recorded_by,reviewed_by FROM payment_attempts ORDER BY id'
    ] as $k=>$sql) $data[$k]=$pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $issue=$e instanceof \PDOException ? [$e->errorInfo[1]??0] : [];
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e).implode('_',$issue)]);
    exit(1);
}
