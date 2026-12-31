import assert from 'node:assert/strict'
import {run,qa,legacy,save,emit,safeError} from './run.mjs'
import {server} from './http.mjs'
import {store,buyer,order,preview,pay,state,market,input,uuid,pc} from './storefront.mjs'
import {paymentEvent,hooks} from './gateway-check.mjs'
import {office} from './office.mjs'
import {signed} from './identities.mjs'
const {applyPrice,localPrices,documentFor}=await qa('price-tools')
const {runMarket,asOperator}=await qa('market-tools')
const access={maker:['finance.read','finance.resolve','order.read'],checker:['finance.read','finance.resolve','order.read']}
async function interrupted(s,a,row){
  const attempt=await pay(a,row)
  const via='orders/'+row.ref
  const status=()=>a(via)
  const valid=paymentEvent(s,attempt)
  const initial=state(s.t)
  const malformed={...valid,event_id:uuid(),amount:{...valid.amount,amount_minor:'76001'}}
  await hooks(s,post=>post(malformed))
  const disputed=state(s.t)
  const issue=disputed.cases.at(-1)
  assert.equal(issue.reason,'PROVIDER_MISMATCH')
  assert.equal((await status()).payment_state,'reconciling')
  assert.deepEqual(disputed.facts,initial.facts)
  const evidence_ref=uuid()
  const match={case_ref:issue.ref,resolution:'no_transfer',region:'INTL'}
  await office(s,async(maker,checker)=>{
    const path='reconciliation/'+issue.ref+'/resolve'
    const item=(await maker.read('reconciliation?ref='+issue.ref)).items[0]
    assert.equal(item.order_ref,row.ref)
    const check=await maker.post(path,{version:item.version,reason:'QA no credit for invalid amount',resolution:'investigate',evidence_ref:uuid()},200)
    assert.equal(check.status,'reviewing')
    const close={version:check.version,reason:'QA invalid message has no corresponding transfer',resolution:'no_transfer',evidence_ref}
    await maker.post(path,close,403)
    assert.equal(await checker.post(path,{...close,resolution:'matched'},409),'EVIDENCE_REQUIRED')
    assert.equal((await checker.post(path,close,200)).status,'closed')
    await checker.post(path,close,409)
  },'pc_cases',{PC_FINANCE_EVIDENCE:JSON.stringify({[market]:{[evidence_ref]:match}})})
  const closed=state(s.t)
  assert.equal(closed.cases.at(-1).status,'closed')
  assert.ok(closed.cases.at(-1).owner_id)
  assert.notEqual((await status()).payment_state,'confirmed')
  for(const name of Object.keys(disputed).filter(x=>x!=='cases'))assert.deepEqual(closed[name],disputed[name],name)
  emit('case-split',{initial:0,wrong:76001,assigned:true,self:403,incorrectReason:409,closed:true,extraPosting:0})
  // 旧异常没有资金事实。另一个经核实的成功事件在收件落地时断开，按原事件重试。
  const failed=await hooks(s,post=>post(valid,503),'pc_hookfail')
  assert.deepEqual(state(s.t),closed)
  assert.notEqual((await status()).payment_state,'confirmed')
  const replay=await hooks(s,async post=>[await post(valid),await post(valid),await post({...valid,event_id:uuid()})])
  const final=state(s.t)
  assert.equal(final.receipts.length,closed.receipts.length+2)
  assert.equal(final.facts.length,closed.facts.length+1)
  const last=final.facts.at(-1)
  assert.equal(last.signed_minor,76000)
  assert.equal(last.currency,'USD')
  assert.equal(last.order_id,issue.order_id)
  assert.equal(last.attempt_id,issue.attempt_id)
  assert.deepEqual(closed.cases,final.cases)
  for(const k of ['inventory','reserved','holds','cancellations','rights','rental','shipments','fulfillments','units','notifications'])
    assert.deepEqual(initial[k],final[k],k)
  const view=await status()
  assert.equal(view.payment_state,'confirmed')
  assert.equal(view.status,'processing')
  assert.equal((await a(via+'/payment-attempts/'+attempt.attempt_ref)).status,'confirmed')
  save('reconciliation-recovery',{initial,disputed,closed,failed,replay,final})
  emit('recovered-posting',{failed:failed.ack,replay:replay.map(x=>x.ack),signed:last.signed_minor,order:view.status,buyer:view.payment_state,
    ledgerDelta:1,shipments:0,stockDelta:0})
}
async function changedConditions(s,a,b,addr){
  const snapshot=await preview(s,a,addr)
  const before=state(s.t)
  const failures=[]
  for(const [key,buyer,body,extra] of [
    ['another',b,snapshot.body,{}],
    ['address',a,{...snapshot.body,address_ref:uuid()},{}],
    ['price',a,{...snapshot.body,amount_minor:'1'},{}],
    ['approval',a,{...snapshot.body,approval_ref:'QA-invalid'},{}],
    ['account',a,{...snapshot.body,customer_id:1},{}],
    ['region',a,{...snapshot.body,region_override:'CN'},{}],
    ['db',a,{...snapshot.body,db:'invalid'},{}],
    ['csrf',a,snapshot.body,{'X-CSRF-TOKEN':''}],
    ['header',a,snapshot.body,{'X-Region':'CN'}]
  ]){
    const r=await buyer('orders',null,body,{raw:true,headers:extra})
    const observed={key,status:r.status,reason:r.json.error?.code}
    failures.push(observed)
    emit('reject-'+key,observed)
    assert.ok([400,401,403,404,409,419,422].includes(r.status))
    assert.deepEqual(state(s.t),before)
  }
  const sku=input(s,addr)
  for(const [label,change] of [['kit',{items:[...sku.items,{...sku.items[0],offer_ref:uuid(),variant_ref:uuid()}]}],
    ['different-area',{area_ref:uuid()}],['client-approval',{approval_ref:uuid()}]]){
    const r=await a('orders/preview',null,{...sku,...change},{raw:true})
    const observed={key:label,status:r.status,reason:r.json.error?.code}
    failures.push(observed)
    emit('reject-'+label,observed)
    assert.ok([400,403,404,409,422].includes(r.status))
    assert.deepEqual(state(s.t),before)
  }
  save('negative-orders',failures)
}
async function revised(s,a,addr,row){
  const before=state(s.t)
  const proof=await preview(s,a,addr)
  const change=documentFor(s.prices[market],81701,1,'transaction','exempt')
  change.price.unit='unit'
  change.price.deposit.amount_minor='0'
  change.price.scope.freight.amount_minor='0'
  change.price.scope.installation.amount_minor='0'
  const stop=applyPrice(s.t,s.users,{},market,'stop_price',{approval_ref:s.item.priceApproval})
  assert.equal(stop.status,'revoked')
  const review=applyPrice(s.t,s.users,s.prices,market,'prepare_price',{offer_ref:s.item.offer.ref,document:change})
  assert.equal(review.status,'pending')
  const reviewPrice=work=>runMarket(s.t,s.old,base=>asOperator(s.t,base,s.old,'approver',work,market),true,{prices:localPrices(s.t,s.prices)})
  await reviewPrice(async ({post})=>{
    const ok=await post('offers/'+s.item.offer.ref+'/prices',change,200)
    assert.equal(ok.version,2)
  })
  const expired=await a('orders',null,proof.body,{key:proof.key,raw:true})
  emit('changed-preview',{previous:proof.p.totals.order_due_minor,now:81701,attempt:expired.status,reason:expired.json.error?.code})
  assert.equal(expired.status,409)
  const updated=await preview(s,a,addr)
  assert.equal(String(updated.p.totals.order_due_minor),'81701')
  assert.deepEqual(state(s.t),before)
  const who=s.sample.qaPartner
  await reviewPrice(async({post})=>{
    const ack=await post('partners/'+who.ref+'/review',{version:who.version,decision:'pause',reason:'QA suspend provider',evidence_ref:uuid()},200)
    emit('paused',{version:ack.version,affected:ack.affected,flagged:ack.flagged})
  })
  const last=await a('orders',null,updated.body,{key:updated.key,raw:true})
  assert.ok([403,404,409].includes(last.status))
  const detail=await a('orders/'+row.ref)
  assert.equal(detail.totals.order_due_minor,'76000')
  assert.equal(detail.payment_state,'confirmed')
  const reject=await a('orders/preview',null,input(s,addr),{raw:true})
  assert.ok([403,404,409].includes(reject.status)||reject.json.data?.can_submit===false)
  const actual=state(s.t)
  for(const key of ['orders','holds','inventory','reserved','rights','facts','shipments','submissions'])assert.deepEqual(actual[key],before[key],key)
  emit('renewal-blocked',{submission:last.status,preview:reject.status,protectedAmount:detail.totals.order_due_minor,
    paid:detail.payment_state,holds:actual.holds.length,extra:actual.orders.length-before.orders.length})
}
await run(async(cn,t)=>{
  const {prepareLegacy}=await qa('profile')
  const focused=process.argv[6]==='address-recovery'
  const old=focused?await (await import('./mobile-address.mjs')).mobileAddress(cn):prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const s=await store(t,{access})
  const issues=[]
  const check=async(key,work)=>{
    try{await work();emit('checked',key)}
    catch(e){emit('failed-'+key,safeError(e));issues.push(e)}
  }
  await server(t,async api=>{
    const {a,address_ref:addr}=await buyer(s,api)
    const first=await order(a,await preview(s,a,addr))
    await check('recover',()=>interrupted(s,a,first))
    if(focused)return
    const b=await signed(api,{...s.u,email:s.u.linked})
    await check('conditions',()=>changedConditions(s,a,b,addr))
    await check('revised',()=>revised(s,a,addr,first))
  },pc(s))
  save('settle-final',state(t))
  assert.deepEqual(await legacy(cn,old),baseline)
  if(focused)emit('legacy-recheck',baseline)
  if(issues.length)throw new AggregateError(issues)
})
