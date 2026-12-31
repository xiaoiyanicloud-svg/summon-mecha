<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');

try {
    [$t,$pdo] = check();
    demand(PHP_SAPI === 'cli' && $t['role'] === 'schema', 'SYNTHETIC_ONLY');
    $input = json_decode(stream_get_contents(STDIN), true, 12, JSON_THROW_ON_ERROR);
    $pdo->beginTransaction();
    $data = [];
    switch ($argv[1]) {
        case 'seed':
            demand((int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn() === 0, 'CUSTOMER_FIXTURE');
            $stmt = $pdo->prepare('INSERT INTO customers (id,first_name,last_name,email,password,customer_group_id,channel_id,status,is_verified)
                VALUES (?,?,"QA",?,?,1,1,1,1)');
            foreach ([101=>$input['email'],102=>$input['linked'],103=>$input['placeholder']] as $id=>$email) {
                demand(str_ends_with($email,$id===103?'@wechat.local':'@example.invalid'), 'SYNTHETIC_EMAIL');
                $stmt->execute([$id,'Synthetic',$email,password_hash($input['password'],PASSWORD_BCRYPT,['cost'=>4])]);
            }
            $area = $pdo->prepare("UPDATE service_areas SET ref=? WHERE id=10 AND market_id=1 AND area_code='test-0' AND mode='onsite'");
            $area->execute([$input['area']]);
            demand($area->rowCount() === 1, 'QA_AREA');
            demand($pdo->exec("INSERT INTO market_features
                (market_id,area_key,entry,flow,feature,value,enabled,effective_at,expires_at,changed_by,created_at,updated_at)
                SELECT market_id,area_key,entry,flow,'consult',value,enabled,effective_at,NULL,changed_by,created_at,updated_at
                FROM market_features WHERE market_id=1 AND feature='display' AND flow='rent'")===3,'CONSULT');
            $data['group']=$pdo->query('SELECT code FROM customer_groups WHERE id=1')->fetchColumn();
            demand((bool) $data['group'], 'QA_GROUP');
            break;
        case 'expired':
            $st=$pdo->prepare("UPDATE pc_identity_challenges SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE
                WHERE customer_id=101 AND purpose='link' AND consumed_at IS NULL AND ref=?");
            $st->execute([$input['ref']]);
            demand($st->rowCount()===1,'EXPIRY');
            break;
        case 'counts':
            foreach ([
                'customers'=>'customers', 'links'=>'pc_customer_links', 'challenged'=>'pc_identity_challenges',
                'verified'=>'pc_identity_challenges WHERE consumed_at IS NOT NULL',
                'active'=>'pc_identity_challenges WHERE delivery IS NOT NULL',
                'inquiries'=>'pc_inquiries','projects'=>"pc_inquiries WHERE kind='project'",
                'merged'=>'pc_inquiries WHERE dup_count>0','locks'=>'pc_inquiry_locks',
                'publications'=>"business_outbox WHERE event_type='pc.inquiry.received'",
                'jobs'=>'jobs','notices'=>'pc_inquiry_notices'
            ] as $name=>$query) {
                $data[$name]=(int) $pdo->query('SELECT COUNT(*) FROM '.$query)->fetchColumn();
            }
            $data['leads']=$pdo->query('SELECT ref,kind,customer_id,dup_count,LEFT(SHA2(submission_id,256),16) submission_hash FROM pc_inquiries ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
            break;
        default:
            demand(false,'ACTION');
    }
    $pdo->commit();
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false, 'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
