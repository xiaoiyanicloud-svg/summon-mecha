<?php
declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl' && $argv[1]==='init','QA_ONLY');
    $pdo->beginTransaction();
    demand($pdo->query("SELECT id FROM business_markets WHERE id=2 AND code='test-b' AND country='ZZ'")->fetchColumn()===2,'SYNTHETIC_MARKET');
    $input=json_decode(stream_get_contents(STDIN),true,4,JSON_THROW_ON_ERROR);
    demand(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$input['ref']??'')===1,'V4');
    $activate=$pdo->prepare("UPDATE service_areas SET status='published',ref=? WHERE id=22 AND market_id=2 AND area_code='test-2'
        AND mode='shipping' AND status='paused' AND city_code='City2'");
    $activate->execute([$input['ref']]);
    demand($activate->rowCount()===1,'AREA_ONLY');
    $ref=$pdo->query("SELECT ref FROM service_areas WHERE id=22 AND market_id=2")->fetchColumn();
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>['area'=>$ref]],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
