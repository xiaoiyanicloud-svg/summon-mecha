import assert from 'node:assert/strict'
import path from 'node:path'
import {spawnSync} from 'node:child_process'
import {randomUUID} from 'node:crypto'
import {emit,qa,php,registration,deploy,marketRegistration,sha} from './run.mjs'
import {client,primary,fixture} from './http.mjs'
const {regionalRuntime}=await qa('regional')
export const consent_rev='qa-approved.v1'
export const address=(name,id)=>name+'-'+id+'@example.invalid'
export const policy=(t,settings,markets=[primary(t)])=>JSON.stringify(Object.fromEntries(markets.map(m=>[m,{
  region:t.region.toUpperCase(),approval_ref:randomUUID(),enabled:true,valid_until:'2099-01-01T00:00:00Z',
  consent_rev,...settings
}])))
export const loginData=(u,password=u.password,identifier=u.email)=>({method:'email_password',identifier,credential:password})
export async function signed(api,u,lang='zh',market=primary(api.t)){
  const a=client(api,market,lang)
  const before=await a('context')
  assert.equal(before.session_state,'guest')
  const got=await a('auth/login',200,loginData(u))
  assert.equal(got.session_state,'authenticated')
  const after=await a('context')
  assert.equal(after.session_state,'authenticated')
  assert.ok(after.csrf_token!==before.csrf_token)
  return Object.assign(a,{ref:got.ref})
}
export function initialize(t,modules){
  const dict=t.region==='intl'?{locales:['en','ja','zh_CN'],currencies:['USD','JPY']}:null
  const pin=registration(t).pin
  deploy(t,pin,dict)
  const result=php(t,'schema','entry-fixture.php')
  if(modules?.length)deploy(t,{...pin,modules})
  return result
}
export const count=t=>fixture(t,'account','counts')
export function identity(t,id){
  const u={t,email:address('case',id),linked:address('already',id),placeholder:'synthetic-'+id+'@wechat.local',
    id,area:randomUUID(),password:randomUUID(),next:randomUUID()}
  const {group}=fixture(t,'account','seed',{...u,t:undefined})
  const box=fixture(t,'inbox','generate',{},'region')
  const flags={PC_ACCOUNT_POLICY:policy(t,{email_password:true,register:true,link:true,reset:true,
    verified_delivery:true,relay_public_key:box.public,customer_group:group})}
  function inbox(expected,email=u.email){
    const market=primary(t)
    const pin={...marketRegistration(t).pin,role:'deploy',user:t.accounts.deploy.name}
    const {args,options}=regionalRuntime(t,pin,'deploy','deploy')
    Object.assign(options.env,flags,{PC_VERIFICATION_RELAY:'true'})
    const r=spawnSync('php',[...args,path.join(t.app,'bootstrap/region-pc-verification.php')],
      {...options,input:JSON.stringify({market}),timeout:30000})
    assert.equal(r.status,0,'relay refused '+t.region)
    const items=JSON.parse(r.stdout)
    assert.equal(items.length,expected?1:0)
    if(!expected)return
    const body=fixture(t,'inbox','read',{pair:box.pair,envelope:items[0].envelope},'region')
    assert.ok(body.email===email&&body.purpose===expected&&body.market===market&&body.ref===items[0].ref)
    emit('inbox-'+t.region,{type:expected,market,target:sha(email).slice(0,12),envelopes:items.length})
    return {proof:body.proof,challenge_ref:body.ref}
  }
  return Object.assign(u,{inbox,flags})
}
export function consume(t,role,events){
  const pin={...marketRegistration(t).pin,role:'worker',user:t.accounts[role].name,
    qa_events_enabled:true,qa_events_accept:false,event_scopes:{consume:{[primary(t)]:events}}}
  const {args,options}=regionalRuntime(t,pin,'worker',role)
  const r=spawnSync('php',[...args,'bootstrap/region-events.php','work'],{...options,timeout:55000})
  assert.equal(r.status,0,'worker '+role)
  return {exit:r.status,role,events}
}
