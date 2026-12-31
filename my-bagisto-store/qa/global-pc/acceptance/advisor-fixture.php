<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');
try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && in_array($t['region'],['cn','intl'],true),'LOCAL_RULE_PROOF');
    $cn=$t['region']==='cn';
    $markets=$cn?[1=>'test-cn']:[1=>'test-a',2=>'test-b'];
    $pdo->beginTransaction();
    $areas=[];
    foreach($markets as $id=>$code){
        $p=$pdo->prepare("SELECT a.ref FROM service_areas a JOIN business_markets m ON a.market_id=m.id
            WHERE m.id=? AND m.code=? AND m.country='ZZ' AND a.area_code='test-0' AND a.mode='onsite' AND a.status='published'");
        $p->execute([$id,$code]);
        $ids=$p->fetchAll(\PDO::FETCH_COLUMN);
        demand(count($ids)===1,'UNIQUE_TEST_AREA');
        $areas[$code]=$ids[0];
    }
    if (in_array($argv[1],['seed','knowledge'],true)) {
        demand((int)$pdo->query('SELECT COUNT(*) FROM advisor_tool_policies')->fetchColumn()===0,'FRESH_RULES');
        $put=$pdo->prepare("INSERT INTO advisor_tool_policies
           (ref,market_id,role_key,tool,action,allowed,scope,policy_version,expires_at,reason,author_ref,created_at,updated_at)
           VALUES(UUID(),?,?,?,?,1,?,1,'2099-01-01','QA isolated local read only',UUID(),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        foreach ($markets as $id=>$code) {
            $scope=json_encode(['market_code'=>$code,'flows'=>['rent','buy']],JSON_THROW_ON_ERROR);
            foreach (['guest','customer'] as $role) {
                $put->execute([$id,$role,'supply','lookup',$scope]);
                if ($argv[1]==='knowledge') $put->execute([$id,$role,'business','read',$scope]);
                if ($argv[1]==='knowledge' && $role==='guest') $put->execute([$id,$role,'model','extract',$scope]);
                if ($role==='customer')$put->execute([$id,$role,'order','status',$scope]);
            }
        }
    } elseif(in_array($argv[1],['empty','refill'],true)){
        demand(!$cn,'NO_CN_MUTATION');
        [$from,$to]=$argv[1]==='empty'?[8,0]:[0,8];
        $change=$pdo->prepare('UPDATE product_inventories SET qty=? WHERE product_id=501 AND vendor_id=0 AND qty=?');
        $change->execute([$to,$from]);
        demand($change->rowCount()===1,'ONE_SYNTHETIC_SKU');
    } elseif($argv[1]==='revoke'){
        demand(!$cn,'NO_CN_MUTATION');
        demand($pdo->exec("UPDATE advisor_tool_policies SET allowed=0, policy_version=policy_version+1 WHERE market_id=1
            AND role_key='customer' AND tool='supply' AND action='lookup' AND allowed=1 AND reason='QA isolated local read only'")===1,'TEST_RULE_ONLY');
    }else{
        demand($argv[1]==='read','UNKNOWN_STAGE');
    }
    $data=['areas'=>$areas];
    foreach(['advisor_sessions','advisor_decisions','advisor_turn_keys','advisor_interactions','advisor_receipts','pc_inquiries',
        'orders','payment_transaction','advisor_tool_policies'] as $k)$data[$k]=(int)$pdo->query('SELECT COUNT(*) FROM '.$k)->fetchColumn();
    $data['stored']=$pdo->query("SELECT market_id,version,locale,flow,customer_id,CHAR_LENGTH(history) AS encrypted_size,
        LOCATE('QA retail',history) AS plaintext FROM advisor_sessions ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
