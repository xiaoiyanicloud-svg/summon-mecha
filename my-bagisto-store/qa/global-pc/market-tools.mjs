import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import {spawnSync} from 'node:child_process'
import path from 'node:path'
import {here,reservePort} from './lab.mjs'
import {withHttp,php} from './backend.mjs'
import {withWorkspace} from './workspace.mjs'
import {registration,regionalRuntime,deploy} from './regional.mjs'
import {approval,enroll,local,provision,region,registrationFor,adminCall} from './staff.mjs'
import {digest,session,observe,intake} from './catalog-tools.mjs'

const future='2099-01-01T00:00:00Z'
const fixture=(t,step,input={})=>php(t,'schema','partner-fixture.php',[step],input).values
export const marketState=(t,step='observe',input={})=>php(t,'schema','listings-fixture.php',[step],input).values
export const headers=(h,key=randomUUID())=>({...h,'Idempotency-Key':key})
export const command=(t,subject,mode,data)=>({region:region(t),market:local(t),ref:randomUUID(),subject,mode,data})

export function record(t,data,expect=null,type='market',change={}) {
  assert.ok(['market','partner'].includes(type))
  const {pin}=registration(t)
  const run=regionalRuntime(t,{...pin,role:'deploy',user:t.accounts.deploy.name},'deploy','deploy')
  const prefix='PC_'+type.toUpperCase()+'_'
  const desk={region:region(t),market:data.market,issuer:'qa-staff',environment:'testing'}
  const raw=JSON.stringify(data)
  Object.assign(run.options.env,{[prefix+'DESK']:JSON.stringify(desk),[prefix+'INPUT_SHA256']:digest(raw),
    [prefix+data.mode.toUpperCase()]:'true',...change})
  const proc=spawnSync('php',[...run.args,path.join(here,type+'-record.php')],{...run.options,input:raw,timeout:30000})
  const answer=JSON.parse(proc.stdout)
  if (expect) {
    assert.equal(proc.status,1)
    assert.equal(answer.code,expect,JSON.stringify(answer))
    return answer.code
  }
  assert.ok(proc.status===0 && answer.ok,'record '+JSON.stringify(answer))
  return answer.result
}

export function bootstrap(t,pw,users,extra={}) {
  const staff=provision(t,pw,users)
  const {pin}=registration(t)
  const modules=['catalog.versions','catalog.local','market.coverage','market.partners.'+t.region,'market.listings',...extra.modules||[]]
  for (const expected of ['installed','verified']) {
    const result=deploy(t,{...pin,modules})
    for(const name of modules)assert.equal(result.modules[name],expected)
  }
  const common=['regional.enter','market.read','partner.read','catalog.local.read','listing.read','offer.read','listing.publish']
  for (const name of ['localuser','approver']) {
    const permissions=name==='localuser'?['partner.create','partner.record','partner.revoke','catalog.local.submit',
      'listing.create','offer.create','listing.localize','offer.source','listing.stop','offer.stop']:
      ['partner.review','partner.capability','catalog.local.approve','listing.withdraw']
    const cmd=enroll(t,staff.users,users,name,[...common,...permissions,...extra[name]||[]])
    if (name==='approver') cmd.approved_by=staff.users.supervisor
    approval(t,cmd)
    if ((name==='localuser' || extra.second) && t.region==='intl') approval(t,{...cmd,approval_ref:randomUUID(),market_key:'test-b'})
  }
  const {areas}=fixture(t,'seed',{contract:randomUUID()})
  if(t.region==='cn')fixture(t,'verify')
  const product=observe(t,'local-seed',{fixture:[]})
  marketState(t,'seed')
  const item={origin:'local_only',local_id:501,sku:'QA-LINK-501',source_sku_id:'test-501',
    brand_id:product.brand,category_id:product.category,master_uuid:null,release_version:null,digest:null,version:0}
  const unique={region:region(t),market:local(t),ref:randomUUID()}
  const pending=intake(t,{...unique,mode:'submit',subject:users.localuser,item})
  const link=intake(t,{...unique,mode:'approve',subject:users.approver,digest:pending.digest})
  assert.equal(link.status,'approved',String(link.reason))
  const product_ref=link.public_ref
  assert.ok(product_ref)
  const translations=Object.fromEntries(['zh','en','ja'].map(lang=>[lang,{
    ref:randomUUID(),title:'QA name '+(lang==='zh'?'zh_CN':lang),
    description:{zh:'合成测试机型，仅限本地验收。',en:'Synthetic model for local checks.',ja:'試験用の機体です。'}[lang],
    seo_title:'QA '+lang+' '+local(t)
  }]))
  return {staff,areas,product_ref,translations,item}
}

export async function runMarket(t,old,work,write=true,change={}) {
  const cn=t.region==='cn'
  const target='http://127.0.0.1:'+await reservePort()
  const markets=cn?[local(t)]:[local(t),'test-b']
  const policy={partners:Object.fromEntries(markets.map(m=>[m,{read:true,register:true}])),
    listings:Object.fromEntries(markets.map(m=>[m,{read:true,write}])),caps:{rent:['display']},...change}
  if(cn)return withHttp(t,origin=>work(origin+'/'+old.prefix),{...registrationFor(t,target),market_policy:policy})
  return withWorkspace(t,(_,base)=>work(base),true,p=>{p.market_policy=policy},'staff')
}

// 同一站点、同一身份复用已登录浏览器。独立并发场景仍单独登录，严格保留限流。
export function withOperators(t,base,old,work) {
  return session(t,base,old.password,'localuser',(page,h)=>
    session(t,base,old.password,'approver',(review,scope)=>
      work({...old,operators:{base,region:t.region,localuser:[page,h],approver:[review,scope]}})))
}

export function asOperator(t,base,old,name,work,market=local(t)) {
  const actor=old.operators
  const run=(page,h)=>{
    h={...h,'X-Admin-Market':market}
    const read=(suffix,expected=200,opts={})=>adminCall(page,base,suffix,'GET',null,expected,{...h,...opts})
    const post=(suffix,body,expected,opts={},method='POST')=>adminCall(page,base,suffix,method,body,expected,{...headers(h),...opts})
    return work({page,h,read,post})
  }
  if(actor && actor.base===base && actor.region===t.region && Object.hasOwn(actor,name) && Array.isArray(actor[name])) {
    return run(...actor[name])
  }
  return session(t,base,old.password,name,run)
}

export async function supply(t,base,old,users,sample) {
  const cn=t.region==='cn',market=sample.market??local(t)
  const {areas,product_ref}=sample
  const legal_ref=randomUUID(), contact_ref=randomUUID()
  const data={market,legal_ref,contact_ref,type:cn?'merchant':'provider',display_name:'QA '+market}
  const proof=(kind,claims)=>{
    const ref=randomUUID()
    const evidence={region:region(t),market,mode:'record',subject:users.localuser,legal_ref,kind,ref,claims,valid_until:future}
    assert.equal(record(t,evidence,null,'partner').ref,ref)
    return ref
  }
  const application_ref=proof('application',{type:data.type,contact_ref,display_name:data.display_name,shop_code:cn?'QA-SHOP':null})
  const agreement_ref=proof('agreement',{application_ref,contract_ref:randomUUID(),verification_ref:randomUUID()})
  const facts={area_ref:areas[0],flow:'rent',mode:'onsite',scope_key:product_ref,
    limits:{max_units:2,staff_refs:[randomUUID(),randomUUID()],parts_refs:[randomUUID()]},
    valid_from:'2021-01-01T00:00:00Z',valid_to:'2098-01-01T00:00:00Z'}
  const evidence_ref=proof('capacity',{...facts,agreement_ref})
  let partner,cap
  await asOperator(t,base,old,'localuser',async ({post})=>{partner=await post('partners',data,201)},market)
  const path='partners/'+partner.ref
  await asOperator(t,base,old,'approver',async ({post})=>{
    const ack=await post(path+'/review',{version:1,decision:'approve',reason:'QA scope checked',evidence_ref:agreement_ref},200)
    cap=await post(path+'/capabilities',{...facts,evidence_ref,version:ack.version},200,{},'PUT')
  },market)
  return {product_ref,capability_ref:cap.capability_ref,sku_ref:randomUUID(),sku_code:'QA-LINK-501',source_ref:randomUUID(),
    source_code:'QA-WH',seller_ref:legal_ref,evidence_ref:randomUUID(),stock_kind:cn?'merchant':'warehouse',valid_until:'2097-01-01T00:00:00Z'}
}

export const listingBody=(product_ref,translation_refs)=>({product_ref,translation_refs,
  source:'local_only',link_ref:null,channel:'default',flow:'rent'})
export const offerBody=(listing_ref,{capability_ref,sku_ref,source_ref,stock_kind})=>({
  listing_ref,capability_ref,sku_ref,source_ref,stock_kind,mode:'onsite'})
export const decision=version=>({version,reason:'QA checked',effective_at:'2021-01-01T00:00:00Z'})
