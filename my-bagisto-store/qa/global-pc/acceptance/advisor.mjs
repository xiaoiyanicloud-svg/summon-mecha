import assert from 'node:assert/strict'
import {run,qa,deploy,registration,emit,save,safeError,legacy} from './run.mjs'
import {server,client} from './http.mjs'
import {store,pc,buyer,order,preview,state,uuid} from './storefront.mjs'
import {signed} from './identities.mjs'
import {flags,visible} from './visible-catalog.mjs'
import {inspect,turn,session,next,rules,choice,ask,sweep,conflicts,submit} from './advisor-access.mjs'

async function facts(s,a,previewed){
  const selected=choice(s)
  const detail=await a('products/'+selected.public_id+'?flow=buy&area_ref='+s.u.area)
  const av=await a('availability',200,{...selected,plan:{flow:'buy',mode:'onsite',area_ref:s.u.area,quantity:1}})
  const answer=await a(turn,200,ask(s.u.area,selected))
  save('advisor-alignment',{detail,availability:av,answer,preview:previewed.p})
  const card=answer.verification.cards[0]
  emit('advisor-offer',{decision:av.decision,reason:av.reason_codes,card:card?.public_id,seen:answer.reason_codes,
    titleMatch:card?.title===detail.title,price:card?.price?.money,due:previewed.p.totals.order_due_minor})
  assert.equal(card.public_id,selected.public_id)
  assert.equal(card.title,detail.title)
  assert.equal(card.catalog_version,detail.catalog_rev)
  assert.equal(card.decision,'CHECKOUT')
  assert.equal(card.reserved,false)
  for(const field of ['area_ref','variant_ref','offer_ref','quantity','decision','price']){
    if(field==='quantity')assert.equal(card.quantity,1)
    else assert.deepEqual(card[field],av[field],field)
  }
  assert.equal(String(card.price.money.amount_minor),String(previewed.p.totals.order_due_minor))
  assert.equal(card.price.money.currency,'USD')
  assert.equal(answer.draft.customer_confirmed,false)
  assert.equal(answer.mode,'local')
  return answer
}

async function stale(s,a,previewed){
  const before=state(s.t)
  const base=await a(turn,200,ask(s.u.area,choice(s)))
  assert.equal(base.verification.cards.length,1)
  inspect(s.t,'empty')
  try{
    const current=await a(session(base))
    const changed=await a(turn,200,ask(s.u.area,choice(s)))
    save('advisor-out-of-stock',{base,current,changed})
    assert.deepEqual(current.verification.cards,[])
    assert.ok(current.invalidated.includes('candidateOptions'))
    assert.deepEqual(changed.verification.cards,[])
    assert.equal(changed.handoff?.selected_ids.length??0,0)
    const answer=await a('orders',null,previewed.body,{key:previewed.key,raw:true})
    emit('price-recheck',{status:answer.status,reason:answer.json.error?.code,restored:current.reason_codes,new:changed.reason_codes})
    assert.equal(answer.status,409)
    assert.equal(state(s.t).orders.length,0)
  }finally{inspect(s.t,'refill')}
  const after=state(s.t)
  for(const f of ['orders','inventory','reserved','facts'])assert.deepEqual(after[f],before[f])
}
async function tools(s,api,a,address_ref){
  const owned=await a(turn,200,ask(s.u.area,choice(s)))
  const via=await signed(api,{...s.u,email:s.u.linked})
  await via(session(owned),404)
  const first=await via(turn,200,ask(s.u.area,choice(s)))
  const row=await order(a,await preview(s,a,address_ref))
  const before=state(s.t)
  const command=(q,action)=>next(q,{tool:{action,object_ref:row.ref}})
  const cross=await via(turn,404,command(first,'order.status'))
  for(const action of ['order.pay','order.refund','product.price'])assert.equal(await a(turn,403,command(owned,action)),'TOOL_DENIED')
  const receipt=await a(turn,200,command(owned,'order.status'))
  assert.equal(receipt.order.ref,row.ref)
  const q=await a(turn,200,{...ask(s.u.area,choice(s)),model_consent:{given:true,revision:'qa.invalid'}})
  assert.equal(q.mode,'local')
  const r=await a(turn,200,next(q,{utterance:'QA retail',model_consent:{given:false}}))
  assert.equal(r.mode,'local')
  const after=state(s.t)
  for(const f of ['orders','inventory','reserved','facts'])assert.deepEqual(after[f],before[f])
  emit('advisor-tools',{orderRead:receipt.order.status,cross,pretend:[403,403,403],modes:[q.mode,r.mode],allowedProviders:0,newOrders:0})
}

const modules=['pc.advisor','pc.advisor.events','advisor.tools','advisor.receipts']
await run(async(cn,t)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const initial=await legacy(cn,old)
  const errors=[]
  const check=async(label,work)=>{
    try{const r=await work();emit('verified',label);return r}
    catch(e){emit('failed-'+label,safeError(e));errors.push(e)}
  }
  const mobile=process.argv.includes('pc-only')?null:(await import('./original.mjs')).original(cn,old)
  if(mobile)await mobile(check,'off')
  const local=await visible(cn,old)
  deploy(cn,{...registration(cn).pin,modules:['pc.identity','pc.assets','pc.inquiries',...modules]})
  const home=inspect(cn,'seed')
  const s=await store(t,{extra:modules})
  const global=inspect(t,'seed')
  const tests=rules(t,s.flags,s.caps)
  assert.equal(home.areas['test-cn'],local.area_ref)
  assert.equal(global.areas['test-a'],s.u.area)
  await server(cn,async left=>server(t,async api=>server(t,async sales=>{
    await check('cn',()=>sweep(left,'test-cn',local.area_ref,choice(s)))
    await check('a',()=>sweep(api,'test-a',s.u.area,choice(s),true))
    await check('b',()=>sweep(api,'test-b',global.areas['test-b'],choice(s)))
    if(mobile)await mobile(check,'active')
    // 地址与交易走独立订单岗。小召和受理岗不持有订单写权限，沿用相同买家 Cookie。
    const {a:scoped,address_ref}=await buyer(s,sales)
    const a=(url,status,body,opts={})=>scoped(url,status,body,{
      via:/^(?:advisor\/|inquiries(?:[/?]|$))/.test(url)?api:sales,...opts})
    await check('concurrent',()=>server(t,via=>conflicts(s,a,via),tests))
    const baseline=await preview(s,a,address_ref)
    const answer=await check('detail',()=>facts(s,a,baseline))
    if(answer)await check('events',()=>submit(a,s,answer))
    await check('changed',async()=>stale(s,a,await preview(s,a,address_ref)))
    await check('tools',()=>tools(s,api,a,address_ref))
    const previous=await a(turn,200,ask(s.u.area,choice(s)))
    await check('scope',async()=>{
      const other=client(left)
      await other('context')
      assert.equal(await other(session(previous),404),'SESSION_UNAVAILABLE')
      const otherMarket=client(api,'test-b')
      await otherMarket('context')
      assert.equal(await otherMarket(session(previous),404),'SESSION_UNAVAILABLE')
      assert.equal(await otherMarket(turn,403,ask(s.u.area,choice(s))),'MARKET_DENIED')
      assert.equal(previous.verification.cards.length,1)
      inspect(t,'revoke')
      const result=await a(session(previous))
      assert.equal(result.verification.cards.length,0)
      assert.equal(result.handoff?.selected_ids.length??0,0)
      emit('scope-recheck',{foreign:404,otherMarket:404,wrongArea:403,oldCards:1,afterCards:0,reasons:result.reason_codes})
    })
  },pc(s)),tests),rules(cn,flags(cn)))
  for(const target of [cn,t]){
    const end=inspect(target)
    assert.equal(end.advisor_turn_keys,end.advisor_decisions)
    assert.ok(end.stored.every(row=>row.plaintext===0))
    assert.equal(end.payment_transaction,0)
    save('advisor-state-'+target.region,end)
    emit('advisor-state-'+target.region,{sessions:end.advisor_sessions,turns:end.advisor_decisions,events:end.advisor_interactions,
      receipts:end.advisor_receipts,orders:end.orders,payments:end.payment_transaction})
  }
  assert.deepEqual(await legacy(cn,old),initial)
  if(mobile)await mobile(check,'commerce')
  if(errors.length)throw errors[0]
})
