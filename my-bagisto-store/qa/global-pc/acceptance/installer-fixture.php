<?php

declare(strict_types=1);
namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Webkul\Installer\Http\Middleware\CanInstall;

require_once dirname(ini_get('auto_prepend_file')).'/laravel.php';
try {
    [$t]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && in_array($argv[1],['prior','matrix'],true),'ISOLATED_INSTALLATION_TEST');
    if ($argv[1]==='prior') {
        $input=json_decode(stream_get_contents(STDIN),true,5,JSON_THROW_ON_ERROR);
        $parent=$input['dir']??'';
        demand(preg_match('/^audit-[a-z0-9-]+$/D',$parent)===1,'REPORT_DIR');
        $file=__DIR__.DIRECTORY_SEPARATOR.$parent.DIRECTORY_SEPARATOR.'installer-prior.txt';
        demand(realpath($file)===$file && !is_link($file) && is_file($file),'PRIOR_SOURCE');
        $bytes=file_get_contents($file);
        demand(sha1('blob '.strlen($bytes)."\0".$bytes)==='169e7acede9f067fef767956896d37e7f7f9656b','PINNED_ORIGINAL_ONLY');
        require_once $file;
    }
    $app=launch();
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    // 单元测试只替换安装状态查询，不操作 installed 标记，不调用安装器。
    $guard=new class extends CanInstall {
        public bool $installed;
        public function isAlreadyInstalled(){return $this->installed;}
    };
    $pc='/pc-api/v1/test-a/entitlements/3172b9e6-4385-4282-8963-b590f4a0b7dd/installation-report';
    $cases=[
        'installer'=>['GET','/install',false],
        'installerStep'=>['POST','/install/step',false],
        'installerAjax'=>['POST','/install/step',true],
        'admin'=>['GET','/admin',false],
        'mobile'=>['GET','/api/orders',false],
        'normalPC'=>['POST',str_replace('installation-report','delivery',$pc),false],
        'receipt'=>['POST',$pc,false],
        'receiptAjax'=>['POST',$pc,true],
        'wrongMethod'=>['GET',$pc,false],
        'suffix'=>['POST',$pc.'/extra',false],
        'unrelated'=>['POST','/legacy/installation-report',false]
    ];
    $data=[];
    foreach (['ready'=>true,'missing'=>false] as $key=>$on){
        $guard->installed=$on;
        foreach($cases as $id=>[$method,$url,$ajax]){
            $request=Request::create($url,$method);
            if ($ajax)$request->headers->set('X-Requested-With','XMLHttpRequest');
            $response=$guard->handle($request,static fn()=>'business');
            $data[$key][$id]=is_string($response)?$response:parse_url($response->getTargetUrl(),PHP_URL_PATH);
        }
    }
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>$e->getLine(),'code'=>reason($e)]);
    exit(1);
}
