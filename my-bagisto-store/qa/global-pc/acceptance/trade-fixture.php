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
    $data=[];
    if ($argv[1]==='seed') {
        demand((int) $pdo->query("SELECT COUNT(*) FROM customers WHERE id=101 AND email LIKE '%@example.invalid'")->fetchColumn()===1,'SYNTHETIC_BUYER');
        $seller=$pdo->prepare("UPDATE business_markets SET seller_org_ref=? WHERE id=1 AND code='test-a' AND seller_org_ref IS NULL");
        $seller->execute([$in['config']['legal_ref']]);
        demand($seller->rowCount()===1,'SYNTHETIC_SELLER');
        $address=$pdo->prepare("UPDATE service_areas SET ref=?,status='published',city_code='City0' WHERE id=12 AND market_id=1 AND area_code='test-2' AND mode='shipping'");
        $address->execute([$in['area']]);
        demand($address->rowCount()===1,'QA_ADDRESS');
        $cap=$pdo->prepare("INSERT INTO market_features
            (market_id,area_key,entry,flow,feature,value,enabled,effective_at,expires_at,changed_by,created_at,updated_at)
            SELECT market_id,area_key,entry,?,?,value,enabled,effective_at,NULL,changed_by,created_at,updated_at
            FROM market_features WHERE market_id=1 AND feature='display' AND flow='rent' AND area_key IN ('*','test-0')");
        foreach (['rent','buy','skills'] as $flow) {
            foreach (['display','consult','quote','order','fulfill'] as $feature) {
                if ($flow==='rent' && in_array($feature,['display','consult'],true)) continue;
                $cap->execute([$flow,$feature]);
                demand($cap->rowCount()===2,'QA_FEATURE');
            }
        }
        // 仅用于构造独立的两人已审合成收款主体。不向外发起交易，不提供任何真实商户或银行资料。
        $p=$in['config'];
        demand($p['provider']==='sandbox' && $p['region']==='INTL' && $in['writer']!==$in['reviewer'] && str_starts_with($p['merchant'],'QA-'),'SANDBOX_ONLY');
        $pdo->prepare("INSERT INTO market_payment_accounts
            (account_ref,market_id,provider,merchant_digest,beneficiary,legal_ref,credentials_ref,approval_ref,currencies,methods,valid_until,
             state,recorded_by,reviewed_by,accept_new,accept_callbacks,version,created_at,updated_at)
            VALUES (?,1,'sandbox',?,?,?,?,?,?,?,'2098-01-01 00:00:00','approved',?,?,1,1,2,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([$in['ref'],hash('sha256',json_encode(['sandbox',$p['merchant']],JSON_THROW_ON_ERROR)),
                $p['beneficiary'],$p['legal_ref'],$p['credentials_ref'],$p['approval_ref'],'["USD"]',json_encode($p['methods'],JSON_THROW_ON_ERROR),
                $in['writer'],$in['reviewer']]);
    } else {
        demand($argv[1]==='state','ACTION');
    }
    foreach ([
        'inventory'=>'SELECT product_id,qty,vendor_id FROM product_inventories ORDER BY product_id',
        'reserved'=>'SELECT product_id,qty FROM product_ordered_inventories ORDER BY product_id',
        'holds'=>'SELECT context_id,product_id,quantity,status FROM pc_market_holds ORDER BY context_id',
        'orders'=>'SELECT id,order_currency_code,grand_total,status FROM orders ORDER BY id',
        'contexts'=>'SELECT id,order_id,source,flow,market_id,customer_id,LEFT(submission_hash,12) submission_hash FROM pc_order_contexts ORDER BY id',
        'attempts'=>'SELECT id,order_id,operation,amount_minor,status,version,ref FROM payment_attempts ORDER BY id',
        'receipts'=>'SELECT attempt_id,event_type,status,result_code FROM payment_event_receipts ORDER BY id',
        'facts'=>'SELECT id,order_id,attempt_id,original_entry_id,kind,signed_minor,currency FROM regional_money_entries ORDER BY id',
        'cases'=>'SELECT ref,order_id,attempt_id,reason,status,version,owner_id FROM reconciliation_cases ORDER BY id',
        'cancellations'=>'SELECT context_id,status,released_at FROM pc_order_cancellations ORDER BY context_id',
        'dispatch'=>'SELECT attempt_id,status,operation,tries,last_error FROM pc_gateway_dispatches ORDER BY attempt_id',
        'units'=>'SELECT fulfillment_id,status FROM market_delivery_units ORDER BY id'
    ] as $name=>$query) $data[$name]=$pdo->query($query)->fetchAll(\PDO::FETCH_ASSOC);
    foreach ([
        'submissions'=>'order_submissions','incomplete'=>'order_submissions WHERE receipt IS NULL',
        'snapshots'=>'pc_order_line_snapshots','contracts'=>'pc_market_contracts','fulfillments'=>'market_fulfillments',
        'shipments'=>'shipments','rights'=>'skill_entitlements','rental'=>'pc_rental_allocations','jobs'=>'jobs',
        'events'=>"business_outbox WHERE event_type='pc.order.created'",'notifications'=>'notifications'
    ] as $name=>$query) $data[$name]=(int)$pdo->query('SELECT COUNT(*) FROM '.$query)->fetchColumn();
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $issue=$e instanceof \PDOException ? [$e->errorInfo[1]??0] : [];
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e).implode('_',$issue)]);
    exit(1);
}
