<?php

declare(strict_types=1);
namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');
try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema','ISOLATED_QUERY');
    $cn=$t['region']==='cn';
    $in=json_decode(stream_get_contents(STDIN),true,6,JSON_THROW_ON_ERROR);
    $external=$in['number']??'';
    demand(preg_match('/^I[0-9a-f]{32}$/D',$external)===1,'SYNTHETIC_NUMBER');
    $pdo->beginTransaction();
    if ($argv[1]==='local-copy') {
        demand($cn && (int)$pdo->query('SELECT COUNT(*) FROM payment_transaction')->fetchColumn()===0,'FRESH_LEGACY');
        $insert=$pdo->prepare("INSERT INTO payment_transaction (order_id,out_trade_no,amount,gateway,status,created_at,updated_at)
            VALUES(NULL,?,760,'qa-isolated','pending',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
        $insert->execute([$external]);
        demand($insert->rowCount()===1,'SYNTHETIC_PENDING');
    } elseif ($argv[1]==='same-number') {
        demand(!$cn && preg_match('/^I[0-9a-f]{32}$/D',$in['other'])===1 && $in['other']!==$external,'INTL_TEST_ONLY');
        $rows=$pdo->query("SELECT a.id,a.account_id,a.order_id,a.merchant_order_no FROM payment_attempts a
            JOIN market_payment_accounts b ON b.id=a.account_id JOIN business_markets m ON m.id=a.market_id
            WHERE a.operation='charge' AND a.market_id=1 AND b.provider='sandbox' AND m.country='ZZ' AND m.code='test-a'
            AND EXISTS (SELECT 1 FROM orders o WHERE o.id=a.order_id AND o.customer_id=101) ORDER BY a.id FOR UPDATE")->fetchAll(\PDO::FETCH_ASSOC);
        demand(count($rows)===2 && $rows[0]['account_id']!==$rows[1]['account_id'] && $rows[0]['order_id']!==$rows[1]['order_id'],'TWO_MERCHANTS');
        demand(array_column($rows,'merchant_order_no')===[$external,$in['other']],'FRESH_PAIR_ONLY');
        demand((int)$pdo->query('SELECT COUNT(*) FROM regional_money_entries')->fetchColumn()===0,'ZERO_POSTINGS');
        $set=$pdo->prepare('UPDATE payment_attempts SET merchant_order_no=? WHERE id=? AND merchant_order_no=?');
        $set->execute([$external,$rows[1]['id'],$in['other']]);
        demand($set->rowCount()===1,'ONE_PAIR');
    } else {
        demand($argv[1]==='read','UNKNOWN');
    }
    $q=$pdo->prepare('SELECT id,order_id,gateway,amount,status FROM payment_transaction WHERE out_trade_no=?');
    $q->execute([$external]);
    $data=['legacy'=>$q->fetchAll(\PDO::FETCH_ASSOC)];
    if (!$cn) {
        $p=$pdo->prepare('SELECT id,account_id,order_id,status FROM payment_attempts WHERE merchant_order_no=? ORDER BY id');
        $p->execute([$external]);
        $data['local']=$p->fetchAll(\PDO::FETCH_ASSOC);
        $data['ledger']=$pdo->query('SELECT account_id,attempt_id,order_id,signed_minor,currency FROM regional_money_entries ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
