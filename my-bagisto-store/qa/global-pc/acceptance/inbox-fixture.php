<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

require_once ini_get('auto_prepend_file');
try {
    [$t] = check();
    demand(PHP_SAPI === 'cli' && $t['role']==='region','QA_INBOX');
    require_once getcwd().'/vendor/autoload.php';
    if ($argv[1]==='generate') {
        $pair=sodium_crypto_box_keypair();
        $data=['pair'=>base64_encode($pair),'public'=>base64_encode(sodium_crypto_box_publickey($pair))];
    } else {
        demand($argv[1]==='read','ACTION');
        $in=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
        $msg=sodium_crypto_box_seal_open(base64_decode($in['envelope'],true),base64_decode($in['pair'],true));
        $data=json_decode($msg,true,8,JSON_THROW_ON_ERROR);
        demand($data['region']===strtoupper($t['region']) && str_ends_with($data['email'],'@example.invalid'),'QA_MESSAGE');
    }
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
