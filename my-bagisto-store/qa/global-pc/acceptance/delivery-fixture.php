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
        'sources'=>"SELECT s.ref, p.ref partner_ref, p.agreement_ref, a.timezone FROM market_supply_sources s
            JOIN partner_capabilities c ON c.id=s.capability_id JOIN regional_partners p ON p.id=c.partner_id
            JOIN service_areas a ON a.id=c.area_id WHERE s.market_id=1",
        'slots'=>"SELECT r.id,r.ref,r.context_id,r.kind,r.status,r.order_item_id,r.occupies_from,r.occupies_until,
            r.service_end,r.damage_minor,r.overdue_minor,r.inspection_result,d.sn FROM pc_rental_allocations r
            LEFT JOIN device_binding d ON r.binding_id=d.id ORDER BY r.id",
        'units'=>'SELECT id,ref,resource_ref,fulfillment_id,status,inspection,active_hash IS NULL inactive FROM market_delivery_units ORDER BY id',
        'actions'=>'SELECT fulfillment_id,revision,action FROM market_delivery_actions ORDER BY fulfillment_id,revision',
        'statements'=>'SELECT matched,differences FROM pc_statement_batches ORDER BY ref',
        'bills'=>'SELECT ref,partner_id,revision,version,status,delta_minor FROM pc_partner_settlements ORDER BY id',
    ] as $k=>$sql) $data[$k]=$pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($data['slots'] as $row) {
        demand($row['sn']===null || preg_match('/^PC-QA-CALENDAR-[12]$/D',$row['sn']),'QA_INVENTORY_ONLY');
    }
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $issue=$e instanceof \PDOException ? [$e->errorInfo[1]??0] : [];
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e).implode('_',$issue)]);
    exit(1);
}
