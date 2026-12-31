<?php
declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Webkul\Shop\Services\Scenes\SceneSchemaRegistry;

require_once dirname(ini_get('auto_prepend_file')).'/laravel.php';

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl','ONLY_TEST');
    $input=json_decode(stream_get_contents(STDIN),true,5,JSON_THROW_ON_ERROR);
    $app=launch();
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    demand(DB::table('business_markets')->where(['id'=>1,'code'=>'test-a','currency'=>'USD','country'=>'ZZ'])->exists()
        && DB::table('customers')->where('id',101)->where('email','like','case-%@example.invalid')->exists(),'LOCAL_USER');
    $data=DB::transaction(function() use($argv,$input) {
        if ($argv[1]==='seed') {
            demand(!DB::table('scene_requests')->exists(),'EMPTY');
            $content=['title'=>'Synthetic consultation only','channel'=>'QA'];
            $json=json_encode($content);
            $scene=DB::table('scenes')->insertGetId(['name'=>'QA synthetic reservation enquiry','status'=>1,'category'=>'enterprise']);
            $schema=app(SceneSchemaRegistry::class)->schema('enterprise');
            $keys=array_column($schema['fields'],'key');
            demand(!array_diff(['task_goal','city','timezone'],$keys),'SCHEMA_FIELDS');
            $revision=DB::table('scene_revisions')->insertGetId(['scene_id'=>$scene,'revision_no'=>1,'state'=>'published',
                'schema_version'=>2,'content'=>$json,'requirement_schema'=>json_encode($schema),'acceptance_template'=>'[]',
                'workflow'=>'[]','content_hash'=>hash('sha256',$json),'created_by'=>DB::table('admins')->min('id')]);
            DB::table('scenes')->where('id',$scene)->update(['active_revision_id'=>$revision]);
            return ['scene_id'=>$scene,'revision_id'=>$revision,'synthetic'=>true];
        }
        if ($argv[1]==='expire') {
            demand(DB::table('pc_private_attachments')->where(['market_id'=>1,'ref'=>$input['ref'],'purpose'=>'inquiry',
                'scan_state'=>'pending'])->update(['expires_at'=>now('UTC')->subMinute()])===1,'ONE_PENDING_FILE');
        } else {
            demand($argv[1]==='read','READ');
        }
        $result=[];
        foreach(['orders','payment_attempts','payment_transaction','scene_requests','scene_request_revisions','inquiry_links','inquiry_claims',
            'pc_scene_scopes','pc_cooperation_intakes','pc_private_attachments','pc_inquiries','inquiry_followups','product_ordered_inventories'] as $name) {
            $result[$name]=DB::table($name)->count();
        }
        $result['stock']=DB::table('product_inventories')->orderBy('product_id')->get(['product_id','qty']);
        $result['reserved']=DB::table('product_ordered_inventories')->orderBy('product_id')->get(['product_id','qty']);
        $result['cooperation']=DB::table('pc_cooperation_intakes')->get(['status','legacy_id','market_id','customer_id']);
        $result['trail']=DB::table('inquiry_followups')->orderBy('seq')->get(['seq','from_status','to_status']);
        return $result;
    });
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    echo json_encode(['ok'=>false,'at'=>basename($e->getFile()).'-'.$e->getLine(),'code'=>reason($e).'-'.($e->errorInfo[1]??0)]);
    exit(1);
}
