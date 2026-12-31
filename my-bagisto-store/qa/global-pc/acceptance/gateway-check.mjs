import assert from 'node:assert/strict'
import {createHmac,randomUUID} from 'node:crypto'
import {emit,save,sha} from './run.mjs'
import {server} from './http.mjs'
import {market,hostHook,state,pay} from './storefront.mjs'
const canonical=v=>Array.isArray(v)?v.map(canonical):v&&typeof v==='object'?Object.fromEntries(Object.keys(v).sort().map(k=>[k,canonical(v[k])])):v
export function paymentEvent(s,p,status='success',operation='charge',original_tx=null){
  const tx=status==='success'?'qa-'+randomUUID():null
  return {region:'INTL',market,account:s.ref,merchant:s.config.merchant,merchant_order_no:'I'+p.attempt_ref.replaceAll('-',''),
    amount:p.amount,operation,event_id:randomUUID(),tx,original_tx,status,occurred_at:new Date().toISOString().split('.')[0]+'Z'}
}
export function hooks(s,work,role='py01_hook'){
  return server(s.t,async api=>{
    const send=async(doc,expected=200,overrides={})=>{
      const raw=JSON.stringify(canonical(doc))
      const ts=String(Math.floor(Date.now()/1000)),nonce=randomUUID()
      const signature=createHmac('sha256',s.keys.key).update(['sandbox.v1','INTL','hook',s.ref,ts,nonce,raw].join('\n')).digest('hex')
      const result=await api.send('/payment-hooks/v1/sandbox/'+s.ref,'POST',raw,{Host:hostHook,'Content-Type':'application/json',
        'X-Settlement-Time':ts,'X-Settlement-Nonce':nonce,'X-Settlement-Signature':signature,...overrides})
      const sample={role,operation:doc.operation,status:doc.status,event:sha(doc.event_id).slice(0,12),digest:sha(raw),
        code:result.status,ack:['ACK','RETRY'].includes(result.text)?result.text:'invalid'}
      emit('PY01',sample)
      assert.equal(result.status,expected,'hook '+result.status+' expected '+expected)
      assert.equal(result.text,expected===200?'ACK':'RETRY')
      assert.match(result.headers['cache-control'],/no-store/)
      return sample
    }
    return work(send)
  },{flags:s.hookFlags,account:role})
}
export async function callbacks(s,a,row){
  const t=s.t
  const current=()=>a('orders/'+row.ref)
  const attempt=await pay(a,row)
  const query=()=>a('orders/'+row.ref+'/payment-attempts/'+attempt.attempt_ref)
  const pending=await query()
  assert.equal(pending.status,attempt.status)
  assert.equal(attempt.amount.amount_minor,'76000')
  const before=state(t)
  const event=paymentEvent(s,attempt)
  const rejections=[]
  await hooks(s,async post=>{
    for(const bad of [{market:'test-b'},{region:'CN'},{merchant:'QA-other'}])
      rejections.push(await post({...event,...bad},403))
    rejections.push(await post(event,404,{Host:'pc-intl.example.invalid'}))
  })
  assert.deepEqual(state(t),before)
  const failed=await hooks(s,post=>post(event,503),'pc_hookfail')
  const rollback=state(t)
  assert.deepEqual(rollback,before)
  emit('hook-rollback',{receiptDelta:0,factDelta:0,code:failed.code})
  await hooks(s,post=>hooks(s,async other=>{
    const simultaneous=await Promise.all(process.argv.includes('second')?[other(event),post(event)]:[post(event),other(event)])
    const once=state(t)
    assert.equal(once.receipts.length,before.receipts.length+1)
    assert.equal(once.facts.length,before.facts.length+1)
    assert.equal(once.facts.at(-1).signed_minor,76000)
    assert.equal(once.facts.at(-1).currency,'USD')
    const visible=await current()
    assert.equal(visible.payment_state,'confirmed')
    assert.equal(visible.status,'processing')
    const confirmed=await query()
    const retried=await post(event)
    assert.deepEqual(once,state(t))
    const reversed=await post({...event,event_id:randomUUID(),status:'pending',tx:null})
    const sameTx=await post({...event,event_id:randomUUID()})
    const late=state(t)
    assert.deepEqual(late.facts,once.facts)
    assert.equal(late.receipts.length,once.receipts.length+2)
    assert.equal((await current()).payment_state,'confirmed')
    const conflict=await other({...event,amount:{...event.amount,amount_minor:'77000'}})
    const last=state(t)
    assert.equal(last.cases.at(-1)?.reason,'EVENT_CONFLICT')
    assert.equal(last.cases.length,before.cases.length+1)
    assert.deepEqual(late.receipts,last.receipts)
    const reconciled=await current()
    assert.equal(reconciled.payment_state,'reconciling')
    assert.equal((await query()).status,'reconciling')
    for(const k of ['reserved','inventory','holds','rights','shipments','fulfillments','notifications','events'])
      assert.deepEqual(last[k],before[k])
    assert.deepEqual(last.facts,once.facts)
    save('gateway',{before,pending,rejections,failed,rollback,simultaneous,once,confirmed,retried,reversed,sameTx,late,conflict,last,
      buyer:[visible,reconciled].map(x=>({ref:x.ref,payment:x.payment_state,order:x.status}))})
    emit('T11.3',{race:simultaneous.map(x=>x.ack),netReceipts:last.receipts.length-before.receipts.length,
      incoming:76000,postingDelta:1,cases:last.cases.map(x=>x.reason),rightsDelta:0,shipmentDelta:0,buyer:reconciled.payment_state})
  }))
}
