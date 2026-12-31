import assert from 'node:assert/strict'
import {emit,save} from './run.mjs'
import {client,fixture,primary} from './http.mjs'
import {uuid} from './storefront.mjs'
import {policy,consent_rev} from './identities.mjs'

export const inspect=(t,stage='read')=>fixture(t,'advisor',stage)
export const turn='advisor/turn'
export const session=q=>'advisor/sessions/'+q.session_ref
export const next=(q,more)=>({session_ref:q.session_ref,version:q.version,locale:q.locale,flow:q.flow,turn_ref:uuid(),...more})
export function rules(t,flags={},caps,business=false){
  const markets=t.region==='cn'?['test-cn']:['test-a','test-b']
  const p={region_core:true,minutes:30,max_turns:30,flows:{buy:true,rent:true},business_tools:true,
    metrics:true,model:false,knowledge:{technical:false,business},handoff:true}
  const intake={writer:'pc-web.v1',intake:true,client:true,project:true}
  return {account:'pc_advisor',caps,events:['inquiry.received'],flags:{...flags,PC_ADVISOR_POLICY:policy(t,p,markets),
    PC_INQUIRY_POLICY:policy(t,intake,markets)}}
}
export const messages={zh:'QA retail 采购 1 台',en:'QA retail buy 1 unit',ja:'QA retail 1 台を購入'}
export const choice=s=>({public_id:s.item.product_ref,offer_ref:s.item.offer.ref,variant_ref:s.item.source.sku_ref})
export const ask=(area_ref,selection,locale='zh')=>({flow:'buy',locale,turn_ref:uuid(),utterance:messages[locale],
  ...(area_ref?{area_ref}:{}),...(selection?{selection}:{})})
export async function sweep(api,market,area,selection,verified=false){
  const tests=[]
  for(const lang of Object.keys(messages)){
    const a=client(api,market,lang)
    const directory=await a('service-areas?mode=onsite&limit=24')
    const selected=directory.items.find(x=>x.area_ref===area)
    assert.ok(selected,'fixture area not offered by G02')
    const trusted=await a('context?area_ref='+selected.area_ref)
    assert.equal(trusted.area.area_ref,area)
    emit('advisor-directory',{lang,market,instance:api.t.region,area:trusted.area.area_ref,chosen:true})
    await a('context')
    const absent=await a(turn,200,ask(undefined,selection,lang))
    assert.ok(absent.reason_codes.includes('ASK_LOCATION'))
    assert.equal(absent.verification.cards.length,0)
    assert.equal(absent.handoff,null)
    const accepted=await a(turn,null,ask(trusted.area.area_ref,selection,lang),{raw:true})
    if(accepted.status!==200)emit('advisor-area-rejection',{market,lang,area,code:accepted.json.error?.code,status:accepted.status})
    assert.equal(accepted.status,200)
    const q=accepted.json.data
    assert.equal(q.locale,lang)
    assert.equal(q.mode,'local')
    assert.equal(q.area_ref,area)
    assert.equal(q.confirmed.quantity,1)
    const cards=q.verification.cards
    emit('advisor-'+market+'-'+lang,{region:api.t.region,locationRequired:absent.reason_codes,area:q.area_ref,
      mode:q.mode,status:q.verification.status,reasons:q.reason_codes,cards:cards.map(c=>[c.public_id,c.price?.money])})
    assert.equal(cards.length,verified?1:0)
    if(verified){
      assert.equal(cards[0].public_id,selection.public_id)
      assert.equal(cards[0].price.money.currency,'USD')
      assert.equal(String(cards[0].price.money.amount_minor),'76000')
    }
    tests.push({lang,card:cards[0],reasons:q.reason_codes,area:q.area_ref,ref:q.session_ref})
  }
  save('advisor-'+market,tests)
  return tests
}
export async function conflicts(s,a,via){
  const before=inspect(s.t)
  const selection=choice(s)
  const body=ask(s.u.area,selection)
  const [x,y]=await Promise.all([a(turn,200,body),a(turn,200,body,{via})])
  assert.equal(x.session_ref,y.session_ref)
  assert.deepEqual([x.replayed,y.replayed].sort(),[false,true])
  assert.equal(x.version,1)
  assert.equal(await a(turn,409,{...body,locale:'en'}),'IDEMPOTENCY_CONFLICT')
  const other=await Promise.all([2,3].map((quantity,i)=>a(turn,null,
    next(x,{answer:{field:'quantity',value:quantity}}),{...(i?{via}:{}),raw:true})))
  assert.deepEqual(other.map(r=>r.status).sort(),[200,409])
  assert.equal(other.find(r=>r.status===409).json.error.code,'VERSION_CONFLICT')
  const q=other.find(r=>r.status===200).json.data
  assert.equal(q.version,2)
  assert.ok(q.invalidated.includes('rateEstimate'))
  assert.equal(await a(turn,409,body),'VERSION_CONFLICT')
  const corrected=await a(turn,200,next(q,{answer:{field:'quantity',value:1},locale:'ja'}))
  assert.equal(corrected.confirmed.quantity,1)
  const skipped=await a(turn,200,next(corrected,{skipped:['budget']}))
  assert.ok(skipped.skipped.includes('budget'))
  const refused=await a(turn,200,next(skipped,{answer:{field:'quantity',value:'__reject__'}}))
  assert.equal(refused.confirmed.quantity,undefined)
  assert.ok(refused.invalidated.includes('quantity'))
  assert.equal(refused.verification.cards.length,0)
  const read=await a(session(x))
  assert.equal(read.version,5)
  assert.equal(read.locale,'zh')
  assert.equal(read.history.length,5)
  assert.deepEqual(read.verification.cards,[])
  const alias=client(via)
  await alias('context')
  assert.equal(await alias(session(x),404),'SESSION_UNAVAILABLE')
  assert.equal(await a(session(x)+'?area_ref='+uuid(),409),'LOCATION_CHANGED')
  const after=inspect(s.t)
  for(const [k,n] of Object.entries({advisor_sessions:1,advisor_decisions:5,advisor_turn_keys:5,pc_inquiries:0,orders:0})){
    assert.equal(after[k]-before[k],n)
  }
  emit('advisor-turns',{duplicate:[x.replayed,y.replayed],parallel:other.map(r=>r.status),revisions:read.history.map(v=>v.version),
    edited:corrected.confirmed.quantity,skipped:skipped.skipped,removed:refused.invalidated,otherSession:404,changedLocation:409})
}
export async function submit(a,s,answer){
  const h=answer.handoff
  assert.ok(h&&!h.submitted)
  const project={v:1,revision:h.version,original:answer.draft.original,facts:{quantity:1},selected_ids:h.selected_ids,customer_confirmed:true}
  const mark={session_ref:h.session_ref,version:h.version,review_digest:h.review_digest}
  const body={kind:'project',source:'pc.advisor',consent_rev,flow:h.flow,area_ref:s.u.area,locale:'zh',contact:{name:'QA',email:s.u.email},
    message:project.original,project,advisor:mark,submission_id:primary(s.t)+'.'+uuid()}
  const before=inspect(s.t)
  const event={session_ref:h.session_ref,event_ref:uuid(),event:'review',entry:'product',flow:h.flow,occurred_at:new Date().toISOString()}
  for(const via of [1,2]){
    const got=await a('advisor/events',202,event)
    assert.equal(got.event_ref,event.event_ref)
  }
  await a('advisor/events',409,{...event,event:'handoff'})
  await a('inquiries',409,{...body,advisor:{...mark,review_digest:'0'.repeat(64)}})
  await a('inquiries',422,{...body,project:{...project,customer_confirmed:false}})
  const middle=inspect(s.t)
  assert.equal(middle.pc_inquiries,before.pc_inquiries)
  assert.equal(middle.advisor_interactions,before.advisor_interactions+1)
  assert.equal(middle.advisor_receipts,before.advisor_receipts)
  const key=uuid()
  const ok=await a('inquiries',202,body,{key})
  assert.equal((await a('inquiries',202,body,{key})).ref,ok.ref)
  assert.ok((await a(session(answer))).handoff.submitted)
  const final=inspect(s.t)
  assert.equal(final.advisor_receipts,before.advisor_receipts+1)
  assert.equal(final.pc_inquiries,before.pc_inquiries+1)
  assert.equal(final.orders,before.orders)
  emit('advisor-handoff',{events:1,duplicates:1,conflict:409,stale:409,unconfirmed:422,beforeSubmit:middle.pc_inquiries,
    afterSubmit:final.pc_inquiries,inquiry:ok.ref,receipts:final.advisor_receipts,ordersAdded:0})
}
