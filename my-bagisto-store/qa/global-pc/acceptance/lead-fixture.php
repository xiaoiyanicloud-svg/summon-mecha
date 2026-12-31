<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl', 'LOCAL_INTAKE_ONLY');
    $in=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
    $ref=$in['ref']??null;
    demand(is_string($ref)&&preg_match('/^[0-9a-f-]{36}$/D',$ref),'QA_REF');
    $pdo->beginTransaction();
    $condition=" WHERE ref=? AND market_id=1 AND origin_key='pc-web.v1' AND source LIKE 'pc.verify.%'";
    $read=$pdo->prepare("SELECT ref,version,status,stage,kind,customer_id,spam,received_at,dup_count,last_merged_at,
        LEFT(SHA2(facts,256),16) body_hash,LEFT(SHA2(contact,256),16) contact_hash,deleted_at,first_followed_at,first_quoted_at,
        TIMESTAMPDIFF(MICROSECOND,received_at,UTC_TIMESTAMP(6)) age_us FROM pc_inquiries".$condition);
    $get=static function() use($read,$ref) {
        $read->execute([$ref]);
        $rows=$read->fetchAll(\PDO::FETCH_ASSOC);
        demand(count($rows)===1,'SINGLE_ROW');
        return $rows[0];
    };
    $row=$get();
    if ($argv[1]!=='read') {
        demand(!$row['spam'] && $row['deleted_at']===null,'ACTIVE_TEST_ONLY');
        // 不调整系统时间。仅对当前合成受理编号预置精确窗口或软删除状态。
        $mutation=match ($argv[1]) {
            'before' => "received_at=UTC_TIMESTAMP(6)-INTERVAL 1439 MINUTE",
            'boundary' => "received_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY",
            'closed' => "status='closed',stage='lost',version=version+1",
            'tombstone' => "deleted_at=UTC_TIMESTAMP(6),version=version+1",
            default => throw new \RuntimeException('STAGE'),
        };
        demand($row['kind']===(in_array($argv[1],['before','boundary'],true)?'client':'project'),'KIND');
        $sql=$pdo->prepare('UPDATE pc_inquiries SET '.$mutation.$condition);
        $sql->execute([$ref]);
        demand($sql->rowCount()===1,'ONE_TEST_RECORD');
    }
    $data=$get();
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
