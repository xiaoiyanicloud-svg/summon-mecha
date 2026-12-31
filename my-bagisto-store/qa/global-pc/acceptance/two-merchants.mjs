import assert from 'node:assert/strict'
import {run,legacy,qa,save,emit,sha} from './run.mjs'
import {store,buyer,preview,order,pay,market,pc,state,uuid} from './storefront.mjs'
import {server,fixture} from './http.mjs'
import {paymentEvent,hooks} from './gateway-check.mjs'
import {office,audit} from './office.mjs'

const access={maker:['finance.read','finance.account.record','finance.account.review','finance.record','finance.review','order.read'],
  checker:['finance.read','finance.account.review','finance.review','order.read']}
async function other(s){
  const ref=uuid()
  const config={...s.config,beneficiary:'Second QA merchant',merchant:'QA-'+uuid(),credentials_ref:'intl.acceptance.'+uuid(),approval_ref:uuid()}
  const keys={...s.keys,key:uuid()+uuid(),account:ref}
  const gateway={...s.gateway,approval_ref:config.approval_ref}
  const duplicate=uuid()
  assert.notEqual(s.config.merchant,config.merchant)
  const sig=JSON.stringify({[market]:{[ref]:config,[s.ref]:s.config,[duplicate]:{...config,merchant:s.config.merchant}}})
  const auth=JSON.stringify({[ref]:gateway,[s.ref]:s.gateway})
  const hookFlags={...s.hookFlags,PC_INTL_SIGNATORIES:sig,PC_GATEWAY_KEYS:JSON.stringify({[s.config.credentials_ref]:s.keys,
    [config.credentials_ref]:keys})}
  const flags={...s.flags,PC_INTL_SIGNATORIES:sig,PC_GATEWAY_POLICIES:auth}
  Object.assign(s,{hookFlags,flags})
  await office(s,async(maker,checker)=>{
    for(const attempt of [duplicate,s.ref]){
      const code=await maker.post('payment-accounts',{account_ref:attempt,evidence_ref:uuid(),reason:'QA reject duplicate'},409)
      assert.equal(code,'ACCOUNT_UNAVAILABLE')
    }
    emit('duplicate-accounts',{sameMerchant:409,sameReference:409})
    const item=await maker.post('payment-accounts',{account_ref:ref,evidence_ref:uuid(),reason:'Synthetic receipt scope'},201)
    const endpoint='payment-accounts/'+ref+'/review'
    assert.equal(item.status,'submitted')
    await maker.post(endpoint,audit(item.version),403)
    const approved=await checker.post(endpoint,audit(item.version),200)
    assert.equal(approved.status,'approved')
    emit('accounts',{buyerMarket:market,sandboxAccounts:2,differentMerchants:true,self:403,review:approved.status})
  },'pc_enroll',{PC_ACCOUNT_ENROLL_MARKETS:market})
  const sales={...s.sales,methods:{sandbox:{enabled:true,kind:'provider',account_ref:ref,approval_ref:config.approval_ref}}}
  return {...s,config,ref,keys,gateway,sales,flags:{...flags,PC_SALES_POLICY:s.map(sales)}}
}
async function sample(s,api){
  const {a,address_ref}=await buyer(s,api)
  const row=await order(a,await preview(s,a,address_ref))
  const attempt=await pay(a,row)
  const event=paymentEvent(s,attempt)
  return {event,row,read:()=>a('orders/'+row.ref)}
}
await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn),legacyChecks=await legacy(cn,old)
  const s=await store(intl,{access})
  const alt=await other(s)
  await server(intl,async first=>server(intl,async second=>{
    const a=await sample(s,first),b=await sample(alt,second)
    assert.notEqual(a.row.ref,b.row.ref)
    const number=a.event.merchant_order_no
    const positions=(t,action='read',extra={})=>fixture(t,'merchant',action,{number,...extra})
    const local=positions(cn,'local-copy')
    assert.equal(local.legacy.length,1)
    assert.equal(local.legacy[0].status,'pending')
    const initial=positions(intl,'same-number',{other:b.event.merchant_order_no})
    assert.equal(initial.legacy.length,0)
    const [left,right]=initial.local
    assert.notEqual(left.account_id,right.account_id)
    assert.notEqual(left.order_id,right.order_id)
    const saved=state(intl)
    const docA=a.event
    const docB={...b.event,merchant_order_no:number,event_id:docA.event_id,tx:docA.tx}
    await hooks(s,async postA=>hooks(alt,async postB=>{
      await postA(docB,403)
      await postB(docA,403)
      await postA({...docA,merchant:'QA-other'},403)
      await postB(docB,403,{'X-Settlement-Signature':'0'.repeat(64)})
      assert.deepEqual(state(intl),saved)
      assert.deepEqual(positions(cn),local)
      await postB(docB)
      const mid=positions(intl)
      const paidB=await b.read(),pendingA=await a.read()
      assert.equal(mid.ledger.length,1)
      assert.equal(mid.ledger[0].account_id,right.account_id)
      assert.equal(mid.ledger[0].order_id,right.order_id)
      assert.equal(paidB.payment_state,'confirmed')
      assert.notEqual(pendingA.payment_state,'confirmed')
      assert.deepEqual(positions(cn),local)
      emit('single-match',{number:sha(number).slice(0,16),first:pendingA.payment_state,second:paidB.payment_state,domestic:'pending'})
      await Promise.all([postA(docA),postB(docB)])
      await postA(docA)
      const result=positions(intl)
      const ledger=state(intl)
      assert.equal(ledger.cases.length,0)
      assert.equal(ledger.receipts.length,2)
      assert.equal(result.ledger.length,2)
      assert.deepEqual(result.ledger.map(x=>x.order_id),[right.order_id,left.order_id])
      assert.deepEqual(result.ledger.map(x=>x.account_id),[right.account_id,left.account_id])
      assert.deepEqual(result.ledger.map(x=>x.attempt_id),[right.id,left.id])
      assert.deepEqual(result.ledger.map(x=>[x.currency,x.signed_minor]),[['USD',76000],['USD',76000]])
      assert.equal(result.legacy.length,0)
      assert.deepEqual(positions(cn),local)
      assert.equal((await a.read()).payment_state,'confirmed')
      assert.equal((await b.read()).payment_state,'confirmed')
      assert.deepEqual(ledger.inventory,saved.inventory)
      save('dual-merchant',{old:local,initial,mid,result,receipts:ledger.receipts})
      emit('two-matches',{number:sha(number).slice(0,16),sameEventAndTransaction:true,denied:[403,403],acknowledged:4,
        legacyPending:local.legacy.length,ledger:result.ledger,buyers:['confirmed','confirmed'],doublePost:0,unmapped:0})
      const wrong={...docB,event_id:uuid(),tx:'qa-'+uuid(),amount:{...docB.amount,currency:'EUR'}}
      const missing={...docA,event_id:uuid(),tx:'qa-'+uuid(),merchant_order_no:b.event.merchant_order_no}
      await postB(wrong)
      await postB(wrong)
      await postA(missing)
      const after=state(intl)
      assert.deepEqual(after.cases.map(x=>[x.reason,x.order_id]),[['PROVIDER_MISMATCH',right.order_id],['UNMAPPED_PAYMENT',null]])
      assert.equal(after.receipts.length,4)
      for(const k of ['facts','reserved','inventory','holds','rights','shipments'])assert.deepEqual(after[k],ledger[k],k)
      assert.deepEqual(positions(cn),local)
      const resultA=await a.read(),resultB=await b.read()
      assert.equal(resultA.payment_state,'confirmed')
      assert.equal(resultB.payment_state,'reconciling')
      emit('wrong-currency',{verificationRejected:[403,403],cases:after.cases,postings:after.facts.length,
        replays:1,first:resultA.payment_state,second:resultB.payment_state,legacy:'pending'})
    }))
  },pc(alt)),pc(s))
  assert.deepEqual(await legacy(cn,old),legacyChecks)
})
