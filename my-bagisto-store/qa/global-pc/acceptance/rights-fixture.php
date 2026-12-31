<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Webkul\Shop\Models\SkillAsset;
use Webkul\Shop\Services\SkillCompile\Portable\TargetProfileService;
use Webkul\Shop\Services\SkillDelivery\SkillEvidenceReview;
use Webkul\Shop\Services\SkillDelivery\CompatibilityService;

require_once dirname(ini_get('auto_prepend_file')).'/laravel.php';

// 只生成临时测试库中的纸面资格。没有外部地址、控制凭据、可执行内容或设备交互。
function syntheticReceipt(array $input): array
{
    $sample = $input['sample'] ?? '';
    demand(preg_match('/^Synthetic commercial licence [0-9a-f-]{36}\n$/D', $sample) === 1, 'TEXT_RECEIPT_ONLY');
    $digest = hash('sha256', $sample);
    $serial = 'PC-QA-MOCK-'.strtoupper(substr($digest, 0, 15));
    $did = 'synthetic-'.substr($digest, 0, 16);
    $model = 'mock';
    $firmware = '1.0.0';
    $snapshot = ['model_code'=>$model, 'firmware_version'=>$firmware, 'sdk_version'=>'1.0.0',
        'agent_version'=>null, 'development_version'=>null];
    $review = DB::table('admins')->where('status', 1)->orderByDesc('id')->value('id');
    demand(is_int($review) && DB::table('customers')->where('id', 101)->where('email', 'like', 'case-%@example.invalid')->exists(), 'QA_OWNER');
    demand(!DB::table('skill_versions')->where('product_id',501)->exists(), 'BLANK_SKILL');
    $bound = now('UTC')->subMinutes(2)->format('Y-m-d H:i:s');
    $modelId = DB::table('device_model')->insertGetId(['brand'=>'QA','model_code'=>$model,'model_name'=>'QA synthetic receipt',
        'comm_channels'=>'["manual"]','firmware_versions'=>'["1.0.0"]']);
    $device = DB::table('devices')->insertGetId(['customer_id'=>101,'sn'=>$serial,'model_code'=>$model,'display_name'=>'Synthetic test record',
        'bind_status'=>'bound','verify_status'=>'verified','firmware_version'=>$firmware,'bound_at'=>$bound]);
    $binding = DB::table('device_binding')->insertGetId(['did'=>$did,'sn'=>$serial,'model_id'=>$modelId,'owner_customer_id'=>101,
        'devices_id'=>$device,'bind_status'=>'bound','bound_at'=>$bound,'meta'=>json_encode(['synthetic'=>true,'capability_snapshot'=>$snapshot])]);
    DB::table('devices')->where('id',$device)->update(['binding_id'=>$binding]);
    $cat = DB::table('categories')->insertGetId(['status'=>1]);
    DB::table('category_translations')->insert(['category_id'=>$cat,'locale'=>'en','name'=>'QA synthetic','slug'=>'skill','url_path'=>'skill']);
    DB::table('product_categories')->insert(['product_id'=>501,'category_id'=>$cat]);
    DB::table('product_flat')->where(['product_id'=>501,'sku'=>'QA-LINK-501','channel'=>'default'])->update(['visible_individually'=>1]);
    $v = DB::table('skill_versions')->insertGetId(['product_id'=>501,'version'=>'1.0.0','channel'=>'stable','status'=>'published',
        'delivery_channels'=>'["manual"]','license_mode'=>'per_device','risk_level'=>'low','max_activations'=>1,'released_at'=>$bound,
        'compatibility'=>'{"models":[{"model":"mock","min_firmware":"1.0.0"}]}']);
    // 仅引用后台已批准样本的本区接收文件，避免另建私有盘副本。
    $target = target();
    $folder = $target['dir'].DIRECTORY_SEPARATOR.'pc.testing.intl'.DIRECTORY_SEPARATOR.'files';
    demand(canonical($folder)===$folder && !is_link($folder) && !is_link(dirname($folder)), 'REGIONAL_FOLDER');
    $folder = realpath($folder);
    demand(!is_link($folder.DIRECTORY_SEPARATOR.'.region-pin'), 'PIN_POINTER');
    $pin = file($folder.DIRECTORY_SEPARATOR.'.region-pin',FILE_IGNORE_NEW_LINES);
    demand(array_slice($pin,0,3)===['pc.testing.intl',$target['uuid'],'files'],'REGIONAL_PIN');
    demand(preg_match('/^[0-9a-f-]{36}$/D',$input['assetRef']??'')===1,'SAMPLE_REF');
    $file = 'catalog-in-'.$input['assetRef'];
    $path = $folder.DIRECTORY_SEPARATOR.$file;
    demand(!is_link($path) && realpath($path)===$path && filesize($path)===strlen($sample)
        && file_get_contents($path)===$sample, 'VERIFIED_TEXT_ONLY');
    config(['filesystems.disks.files'=>['driver'=>'local','root'=>$folder,'visibility'=>'private','serve'=>false,'throw'=>true],
        'skill_delivery.asset_disk'=>'files']);
    demand(Storage::disk(SkillAsset::disk())->get($file)===$sample,'QA_RECEIPT');
    $asset = DB::table('skill_assets')->insertGetId(['skill_version_id'=>$v,'carrier_type'=>'file','asset_role'=>'artifact','asset_key'=>$digest,
        'target_model_code'=>$model,'file_path'=>$file,'file_name'=>'qa-receipt.txt','file_size'=>strlen($sample),'file_hash'=>$digest,
        'review_status'=>'approved','build_key'=>$digest]);
    $profile = app(TargetProfileService::class)->getDigest('mock');
    demand(is_string($profile) && $profile!=='','SYNTHETIC_PROFILE');
    DB::table('skill_target_releases')->insert(['skill_version_id'=>$v,'target_model_code'=>$model,'artifact_asset_id'=>$asset,
        'build_key'=>$digest,'review_status'=>'approved','target_profile_digest'=>$profile,'reviewer_id'=>$review,'reviewed_at'=>$bound]);
    $e = DB::table('skill_compatibility_evidence')->insertGetId($snapshot + ['skill_version_id'=>$v,'product_id'=>501,'device_did'=>$did,
        'asset_id'=>$asset,'asset_hash'=>$digest,'carrier_type'=>'file','source'=>'device','evidence_type'=>'install','result'=>'match',
        'verified_by'=>'internal:key','test_context'=>'{"origin":"internal","synthetic":true,"hardware":false}',
        'summary'=>'Synthetic database precondition only, no installation','observed_at'=>now()->subMinute()]);
    app(SkillEvidenceReview::class)->approve($e,$review,['task_no'=>'QA-ONLY','reference'=>'synthetic-only','scope'=>'non-executable file receipt',
        'distribution_confirmed'=>true,'independent_install'=>true,'expires_at'=>now()->addDay()->toIso8601String()]);
    $match=app(CompatibilityService::class)->check(101,501,$device);
    demand($match['compatible'] && $match['adaptation_status']===CompatibilityService::STATUS_VERIFIED,'SYNTHETIC_COMPATIBILITY');
    return ['asset'=>$asset,'version'=>$v,'model'=>$model,'firmware'=>$firmware,'device'=>$device,
        'hardware_hash'=>hash('sha256',$serial),'owner_hash'=>hash('sha256',json_encode([$did,$serial,$binding,101,$device,$bound])),
        'digest'=>$digest,'test_fixture'=>true,'hardware_tested'=>false];
}

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl','LICENCE_QA_ONLY');
    $in=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
    $app=launch();
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    demand(DB::table('business_markets')->where(['id'=>1,'code'=>'test-a','country'=>'ZZ','currency'=>'USD'])->exists()
        && DB::table('products')->where(['id'=>501,'sku'=>'QA-LINK-501'])->exists(), 'QA_ONLY');
    $data=DB::transaction(function () use($in,$argv) {
        $stage=$argv[1];
        if ($stage==='seed') {
            return syntheticReceipt($in);
        }
        demand($in===[], 'NO_INPUT');
        if ($stage==='digital') {
            $a=DB::table('attributes')->where(['code'=>'manage_stock','type'=>'boolean'])->value('id');
            demand(DB::table('product_attribute_values')->where(['product_id'=>501,'attribute_id'=>$a,'boolean_value'=>1])
                ->update(['boolean_value'=>0])===1,'STOCK_TRANSITION');
        } elseif (in_array($stage,['wrong-channel','market-channel'],true)) {
            $a=DB::table('attributes')->where(['code'=>'manage_stock','type'=>'boolean','value_per_channel'=>1])->value('id');
            $channel=$stage==='wrong-channel'?'qa-b':'default';
            $market=$stage==='wrong-channel'?2:1;
            demand(DB::table('business_markets as m')->join('channels as c','c.id','=','m.channel_id')
                ->where(['m.id'=>$market,'c.code'=>$channel])->exists(),'QA_CHANNEL');
            demand(DB::table('product_attribute_values')->where(['product_id'=>501,'attribute_id'=>$a,'boolean_value'=>0])
                ->update(['channel'=>$channel,'unique_id'=>$channel.'|501|'.$a])===1,'ASSIGN_DIGITAL_TEST_ATTRIBUTE');
        } elseif (in_array($stage,['missing','restored'],true)) {
            $asset=DB::table('skill_assets')->where('file_name','qa-receipt.txt')->sole();
            demand(preg_match('/^catalog-in-[a-f0-9-]{36}(?:\.absent)?$/D',$asset->file_path)===1,'NONEXECUTABLE');
            $path=$stage==='missing'?$asset->file_path.'.absent':preg_replace('/\.absent$/D','',$asset->file_path);
            demand(DB::table('skill_assets')->where('id',$asset->id)->update(['file_path'=>$path])===1,'REFERENCE_TRANSITION');
        } elseif ($stage==='expire') {
            demand(DB::table('pc_skill_deliveries')->where(['status'=>'issued','market_id'=>1])
                ->update(['expires_at'=>now('UTC')->subSecond()])===1,'SINGLE_EXPIRY');
        } elseif (in_array($stage,['source','artifact'],true)) {
            demand(DB::table('skill_assets')->where('file_name','qa-receipt.txt')->where('asset_role',$stage==='source'?'artifact':'source')
                ->update(['asset_role'=>$stage])===1,'ASSET_CLASS');
        } elseif (in_array($stage,['mismatch','original'],true)) {
            demand(DB::table('skill_versions')->where('product_id',501)->where('version',$stage==='mismatch'?'1.0.0':'1.0.1')
                ->update(['version'=>$stage==='mismatch'?'1.0.1':'1.0.0'])===1,'VERSION_MISMATCH');
        } else {
            demand($stage==='read','UNKNOWN_COMMAND');
        }
        $r=[];
        foreach(['deploy_task','skill_entitlements','pc_skill_decisions','pc_skill_purchases','pc_skill_acknowledgments',
            'pc_skill_deliveries','pc_installation_reports','pc_order_contexts','pc_market_holds','pc_market_contracts','jobs'] as $table){
            $r[$table]=DB::table($table)->count();
        }
        $r['sales']=DB::table('orders')->where('customer_id',101)->get(['id','status','order_type','grand_total','order_currency_code']);
        $r['items']=DB::table('order_items')->where('product_id',501)->get(['id','order_id','price','total','qty_ordered','additional']);
        $r['contracts']=DB::table('pc_market_contracts')->get(['ref','context_id','terms','price_versions','template_ref','digest']);
        $r['lines']=DB::table('pc_order_line_snapshots')->get(['context_id','order_item_id','sku_snapshot','quantity','unit','rate_rev','amounts','terms','digest']);
        $r['rights']=DB::table('skill_entitlements')->get(['id','order_id','order_item_id','skill_version_id','status','delivery_channel','activations']);
        $r['issued']=DB::table('pc_skill_deliveries')->get(['ref','entitlement_id','asset_ref','digest','status','served_at']);
        if (in_array($stage,['digital','wrong-channel','market-channel'],true)) {
            $r['attribute']=DB::table('product_attribute_values as v')->join('attributes as a','a.id','=','v.attribute_id')
                ->where(['v.product_id'=>501,'a.code'=>'manage_stock'])->sole(['v.channel','v.boolean_value','a.value_per_channel','a.default_value']);
            $r['effective']=(bool) \Webkul\Product\Models\Product::query()->whereKey(501)->sole()->manage_stock;
            $r['lookup']=core()->getRequestedChannelCode();
        }
        return $r;
    });
    echo json_encode(['ok'=>true,'data'=>$data],JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    $issues=[];
    do {
        $places=array_values(array_filter($e->getTrace(),fn($f)=>basename($f['file']??'')===basename(__FILE__)));
        $issues[]=basename($e->getFile()).'-'.$e->getLine().'-'.reason($e).'-'.($e->errorInfo[1]??$e->getCode()).'-'.($places[0]['line']??0);
    } while ($e=$e->getPrevious());
    echo json_encode(['ok'=>false,'code'=>implode('_',$issues)]);
    exit(1);
}
