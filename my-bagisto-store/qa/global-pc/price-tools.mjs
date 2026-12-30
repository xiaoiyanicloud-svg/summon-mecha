import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import {spawnSync} from 'node:child_process'
import path from 'node:path'
import {here} from './lab.mjs'
import {registration,regionalRuntime} from './regional.mjs'
import {local} from './staff.mjs'
import {intake} from './catalog-tools.mjs'
import {asOperator,command,decision,listingBody,marketState,offerBody,record,supply} from './market-tools.mjs'

export const policy=(currency,exponent)=>({terms_ref:randomUUID(),currency,exponent,read:true,write:true,all_inclusive:currency==='CNY'})
export const setup=()=>({'test-cn':policy('CNY',2),'test-a':policy('USD',2),'test-b':policy('JPY',0)})
export const localPrices=(t,prices)=>Object.fromEntries(Object.entries(prices).filter(([m])=>(t.region==='cn')===(m==='test-cn')))
export const authorized=(t,prices)=>({PC_PRICE_MARKETS:JSON.stringify(localPrices(t,prices))})
export const applyPrice=(t,users,prices,market,mode,data,expected=null,overrides={})=>
  record(t,{...command(t,users.localuser,mode,data),market,...overrides},expected,'market',authorized(t,prices))

export function query(t,prices,checks) {
  const run=regionalRuntime(t,registration(t).pin)
  Object.assign(run.options.env,authorized(t,prices),{PC_PARTNER_MARKETS:t.region==='cn'?'test-cn':'test-a,test-b'})
  const proc=spawnSync('php',[...run.args,path.join(here,'price-access.php')],{
    ...run.options,input:JSON.stringify(checks),timeout:30000})
  const answer=JSON.parse(proc.stdout)
  assert.ok(proc.status===0 && answer.ok,JSON.stringify(answer))
  return answer.checks
}

export function second(t,users,sample) {
  const {areas}=marketState(t,'price-seed')
  const market='test-b',region='INTL',ref=randomUUID()
  const options={PC_CATALOG_LOCAL_DESK:JSON.stringify({region,market,issuer:'qa-staff',environment:'testing'})}
  const pending=intake(t,{mode:'submit',market,region,ref,subject:users.localuser,item:{...sample.item,version:1}},null,options)
  const link=intake(t,{mode:'approve',market,region,ref,subject:users.approver,digest:pending.digest},null,options)
  assert.equal(link.status,'approved',String(link.reason))
  assert.equal(link.public_ref,sample.product_ref)
  const translations=Object.fromEntries(Object.entries(sample.translations).map(([k,v])=>[k,{...v,
    ref:randomUUID(),seo_title:'QA '+k+' '+market}]))
  return {...sample,areas,translations,market}
}

export async function bind(t,base,old,users,sample) {
  const market=sample.market||local(t)
  const {product_ref,translations}=sample
  const put=(mode,data)=>record(t,{...command(t,users.localuser,mode,data),market})
  const locale=put('localize',{product_ref,translations})
  const source=await supply(t,base,old,users,sample)
  put('source',source)
  let listing,offer
  await asOperator(t,base,old,'localuser',async ({read,post})=>{
    listing=await post('listings',{...listingBody(product_ref,locale.translation_refs),
      channel:market==='test-b'?'qa-b':'default'},201)
    offer=await post('offers',offerBody(listing.ref,source),201)
    assert.equal((await read('listings?q='+listing.ref)).items[0].can_review,false)
  },market)
  await asOperator(t,base,old,'approver',async ({read,post})=>{
    assert.equal((await read('listings?q='+listing.ref)).items[0].can_review,true)
    assert.equal((await post('listings/'+listing.ref+'/publish',decision(2),200)).status,'published')
  },market)
  return {listing,source,offer,market,ref:offer.ref}
}

export function documentFor(policy,amount,version=0,kind='transaction',tax='excluded',from='2021-01-01T00:00:00Z',to='2096-01-01T00:00:00Z') {
  const {currency,exponent,terms_ref}=policy
  const money=n=>n===null?null:{currency,exponent,amount_minor:String(n)}
  return {version,approval_ref:randomUUID(),terms_ref,tier:'standard',valid_from:from,valid_to:to,
    price:{kind,unit:'unit_day',money:money(amount),deposit:money(kind==='inquiry'?null:4500),price_version:version+1,valid_until:to,
      tax_mode:tax,scope:{tax_bps:tax==='unknown'?null:tax==='exempt'?0:750,rounding:'half_up',freight:money(120),installation:money(80)}}}
}
