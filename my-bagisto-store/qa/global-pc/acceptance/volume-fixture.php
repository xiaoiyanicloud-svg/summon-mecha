<?php

declare(strict_types=1);

namespace GlobalPc\Qa;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload;

require_once dirname(ini_get('auto_prepend_file')).'/laravel.php';

function cloneRow(string $table, array $row, array $over): int
{
    unset($row['id']);
    return (int) DB::table($table)->insertGetId(array_replace($row,$over));
}

function fillCatalog(): array
{
    $source = (array) DB::table('site_listings')->where(['product_id'=>501,'market_id'=>1,'flow'=>'rent','status'=>'published'])->sole();
    $link = (array) DB::table('local_catalog_links')->where(['id'=>$source['link_id'],'local_id'=>501,'origin'=>'local_only'])->sole();
    $review = (array) DB::table('local_catalog_reviews')->where(['ref'=>$source['review_ref'],'state'=>'approved'])->sole();
    $translations = DB::table('catalog_localizations')->where(['link_id'=>$link['id'],'status'=>'approved'])->get();
    $brand = DB::table('product_attribute_values as v')->join('attributes as a','a.id','=','v.attribute_id')
        ->where(['v.product_id'=>501,'a.code'=>'brand'])->sole(['v.attribute_id','v.integer_value']);
    $data = json_decode($review['proposal'],true,8,JSON_THROW_ON_ERROR);
    $category=(int)$data['item']['category_id'];
    demand($translations->count()===3 && $data['item']['sku']==='QA-LINK-501' && $category>0,'PUBLISHED_SYNTHETIC');
    demand(!DB::table('products')->whereBetween('id',[81001,82002])->exists(),'EMPTY_RANGE');
    $visible=[$link['public_ref']];
    $skipped=[];
    // 复制同一获准合成样本的展示数据，保持三语以及排序字段相同。额外两条分别缺日文和未上架。
    for($i=1;$i<=1002;$i++){
        $id=81000+$i;
        $sku='QA-PAGE-'.$id;
        $external='page-'.$id;
        DB::table('products')->insert(['id'=>$id,'sku'=>$sku,'type'=>'simple','attribute_family_id'=>1]);
        DB::table('product_channels')->insert(['product_id'=>$id,'channel_id'=>$source['channel_id']]);
        DB::table('product_categories')->insert(['product_id'=>$id,'category_id'=>$category]);
        DB::table('product_attribute_values')->insert(['product_id'=>$id,'attribute_id'=>$brand->attribute_id,
            'integer_value'=>$brand->integer_value,'unique_id'=>$id.'|'.$brand->attribute_id]);
        foreach(['zh_CN','en','ja'] as $locale){
            if($i===1001 && $locale==='ja')continue;
            DB::table('product_flat')->insert(['product_id'=>$id,'sku'=>$sku,'channel'=>'default','locale'=>$locale,
                'name'=>'QA name '.$locale,'status'=>1,'price'=>235]);
        }
        $public=(string) Str::uuid();
        $lid=cloneRow('local_catalog_links',$link,['local_id'=>$id,'source_sku_id'=>$external,'public_ref'=>$public]);
        $ref=(string) Str::uuid();
        $doc=$data;
        $doc['item']=array_replace($doc['item'],['sku'=>$sku,'local_id'=>$id,'source_sku_id'=>$external]);
        cloneRow('local_catalog_reviews',$review,['ref'=>$ref,'link_id'=>$lid,
            'proposal'=>MasterPayload::encode($doc),'digest'=>MasterPayload::digest($doc)]);
        $translationRefs=[];
        foreach($translations as $row){
            $tr=(array)$row;
            $tr['ref']=$translationRefs[]=(string) Str::uuid();
            $tr['link_id']=$lid;
            $tr['review_ref']=$ref;
            $body=$tr;
            unset($body['id'],$body['created_at'],$body['digest'],$body['status']);
            foreach(['body','seo','media'] as $key)$body[$key]=json_decode($body[$key],true,6,JSON_THROW_ON_ERROR);
            cloneRow('catalog_localizations',$tr,['digest'=>MasterPayload::digest($body)]);
        }
        cloneRow('site_listings',$source,['ref'=>(string) Str::uuid(),'link_id'=>$lid,'product_id'=>$id,
            'review_ref'=>$ref,'translation_refs'=>MasterPayload::encode($translationRefs),'status'=>$i===1002?'draft':'published']);
        if($i<=1000)$visible[]=$public;
        else $skipped[]=$public;
    }
    return compact('visible','skipped');
}

try {
    [$t,$pdo]=check();
    demand(PHP_SAPI==='cli' && $t['role']==='schema' && $t['region']==='intl','CATALOG_QA_ONLY');
    $in=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);
    $app=launch();
    $app->make(Kernel::class)->bootstrap();
    verifyApp();
    demand(DB::table('business_markets')->where(['id'=>1,'code'=>'test-a','country'=>'ZZ','currency'=>'USD'])->exists()
        && DB::table('products')->where(['id'=>501,'sku'=>'QA-LINK-501'])->exists(), 'QA_ONLY');
    demand($in===[] && ($argv[1]??'')==='seed','SEED_ONLY');
    $data=DB::transaction(static fn()=>fillCatalog());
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
