<?php
declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');
try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl','INTERNATIONAL_QA');
    $data=json_decode(stream_get_contents(STDIN),true,5,JSON_THROW_ON_ERROR);
    demand(isset($data['object'],$data['market']) && $data['market']==='test-a','SYNTHETIC_MARKET');
    demand($pdo->query("SELECT code FROM business_markets WHERE id=1 AND country='ZZ'")->fetchColumn()==='test-a','TEST_MARKET');
    // 仅在同一临时副本的合成登记中模拟来源状态改变。还原时须匹配同一行、同一故障值。
    $config=[
        'sku'=>['market_offers','state','active','withdrawn'],
        'partner'=>['regional_partners','status','approved','paused'],
        'capacity'=>['partner_capabilities','status','approved','suspended'],
        'licence'=>['market_supply_sources','valid_until','2097-01-01 00:00:00','2025-01-01 00:00:00'],
    ];
    demand(isset($config[$data['object']])&&in_array($argv[1],['pause','restore'],true),'ACTION');
    [$table,$column,$from,$to]=$config[$data['object']];
    $ref=$data['ref'];
    demand(is_string($ref)&&preg_match('/^[a-f0-9-]{36}$/D',$ref),'TEST_ID');
    $pdo->beginTransaction();
    if ($argv[1]==='restore') [$from,$to]=[$to,$from];
    $sql="UPDATE $table SET $column=? WHERE $column=? AND ref=? AND market_id=1";
    $set=$pdo->prepare($sql);
    $set->execute([$to,$from,$ref]);
    demand($set->rowCount()===1,'SINGLE_TEST_OBJECT');
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>['table'=>$table,'attribute'=>$column,'from'=>$from,'to'=>$to]],JSON_THROW_ON_ERROR);
} catch (\Throwable $error) {
    if (isset($pdo)&&$pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['ok'=>false,'at'=>$error->getLine(),'code'=>reason($error)]);
    exit(1);
}
