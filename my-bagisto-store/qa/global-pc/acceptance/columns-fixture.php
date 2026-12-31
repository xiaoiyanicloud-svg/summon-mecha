<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');
try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl','TRADE_QA_ONLY');
    $in=json_decode(stream_get_contents(STDIN),true,12,JSON_THROW_ON_ERROR);
    $pdo->beginTransaction();
    demand($argv[1]==='read' && !$in,'READ_ONLY');
    $data=[];
    $tables=['skill_assets','skill_entitlements','skill_delivery_logs','skill_compatibility_evidence','skill_compatibility_evidences',
        'skill_target_releases','skill_versions','devices','device_binding','device_model','deploy_task','product_flat','products',
        'product_categories','category_translations','categories','attributes','product_attribute_values','skill_risk_acknowledgments'];
    $rows=$pdo->query("SELECT table_name AS t,column_name AS c,IS_NULLABLE AS n,COLUMN_DEFAULT AS d,EXTRA AS x,COLUMN_TYPE AS f
        FROM information_schema.columns WHERE table_schema='summon_mecha_step10_test' ORDER BY table_name, ordinal_position");
    foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $r) {
        if (! in_array($r['t'],$tables,true) && !preg_match('/^skill_(?:risk|compatibility|target)/',$r['t'])) continue;
        $data[$r['t']][$r['c']]=[$r['n']==='NO'&&$r['d']===null&&$r['x']==='', $r['f']];
    }
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $issue=$e instanceof \PDOException ? [$e->errorInfo[1]??0] : [];
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e).implode('_',$issue)]);
    exit(1);
}
