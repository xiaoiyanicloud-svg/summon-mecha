import assert from 'node:assert/strict'
import {emit,save,sha} from './run.mjs'
import {fixture,server} from './http.mjs'
import {paymentEvent,hooks} from './gateway-check.mjs'
import {state,pay,uuid,market,pc} from './storefront.mjs'
import {office,audit,money,competing,overlap} from './office.mjs'

export const balances=t=>fixture(t,'balances','state')
export const part=(row,attempt,line_ref,value,ticket_ref)=>({
  version:row.version,attempt_ref:attempt.attempt_ref,lines:[{line_ref,...(ticket_ref?{ticket_ref}:{}),amount:money(value)}],
  amount:money(value),reason:ticket_ref?'Synthetic return':'Synthetic deposit release'
})
export const returned=(s,attempt,value,operation,tx,status='success')=>paymentEvent(s,
  {attempt_ref:attempt.refund_ref,amount:money(value)},status,operation,tx)
export async function verified(maker,checker,record,decision='approve'){
  const review='payments/'+record.refund_ref+'/review'
  const data=audit(record.version,decision)
  const denied=await maker.post(review,data,403)
  const response=await checker.post(review,data,200)
  assert.equal(response.status,decision==='approve'?'pending':'rejected')
  emit('dual-control',{ref:record.refund_ref,denied,decision,state:response.status})
  return response
}
export async function remaining(admin,attempt,value){
  const data=await admin.read('payments')
  const entry=data.items.find(x=>x.ref===attempt.attempt_ref)
  assert.ok(entry?.remaining)
  assert.equal(entry.status,'confirmed')
  assert.deepEqual(entry.remaining,money(value))
  return entry.remaining
}

export async function afterSale(s,a,row,attempt,event){
  const paid=await a('orders/'+row.ref)
  assert.equal(paid.payment_state,'confirmed')
  assert.equal(paid.lines.length,1)
  const line=paid.lines[0]
  assert.ok(line.claim_types.includes('refund'))
  const line_ref=line.line_ref
  const uri='orders/'+row.ref+'/after-sales'
  const data={version:paid.version,line_ref,quantity:1,reason:'QA refund review',type:'refund'}
  const key=uuid()
  const ticket=await a(uri,202,data,{key})
  const {ticket_ref}=ticket
  assert.ok(ticket_ref)
  assert.equal(ticket.status,'reviewing')
  assert.equal((await a(uri,202,data,{key})).ticket_ref,ticket_ref)
  const customer=()=>a('after-sales/'+ticket_ref)
  const check=async(amount=0,status)=>{
    const current=await customer()
    assert.equal(current.order_ref,row.ref)
    assert.deepEqual(current.refunded,money(amount))
    if(status)assert.equal(current.refund_state,status)
    return {ticket_ref,status:current.status,refund_state:current.refund_state,refunded:current.refunded}
  }
  const before=balances(s.t)
  save('claim',{before,receipt:await check(0,'none'),key:sha(key)})
  assert.equal(before.claims.filter(x=>x.type==='refund').length,1)
  assert.equal(before.links.at(-1).max_minor,76000)
  assert.equal(before.entries.length,1)
  assert.equal(before.entries[0].signed_minor,76000)
  emit('after-sale',{ticket_ref,claim:ticket.status,replay:true,max:76000})
  await office(s,async(maker,checker,peer)=>{
    const ref='order-claims/'+ticket_ref+'/review'
    const q=await checker.read('order-claims')
    const claim=q.items.find(x=>x.ref===ticket_ref)
    assert.equal(claim.ticket_ref,ticket_ref)
    assert.deepEqual(claim.max_amount,money(76000))
    const amount=process.argv.includes('second')?[30000,50000]:[50000,30000]
    const uri='orders/'+row.ref+'/refunds'
    const submit=value=>part(paid,attempt,line_ref,value,ticket_ref)
    const denied=await maker.post(uri,submit(50000),409)
    assert.equal(denied,'AFTER_SALE_REQUIRED')
    const checked=await checker.post(ref,audit(claim.version),200)
    assert.equal(checked.status,'approved')
    assert.equal((await check(0,'none')).status,'approved')
    await remaining(maker,attempt,76000)
    await checker.post(uri,submit(30000),403)
    assert.equal((await maker.post(uri,submit(76001),409)),'AFTER_SALE_REQUIRED')
    const replies=await peer(other=>Promise.all([competing(maker,uri,submit(amount[0])),competing(other,uri,submit(amount[1]))]))
    overlap(replies)
    assert.deepEqual(replies.map(x=>x.status).sort(),[202,409])
    const winner=replies.findIndex(x=>x.status===202)
    const first=replies[winner].data
    const failure=replies[1-winner].error
    const value=amount[winner]
    assert.ok(['AFTER_SALE_REQUIRED','REFUND_EXCEEDED'].includes(failure))
    assert.equal(first.status,'under_review')
    const held=balances(s.t)
    assert.equal(held.allocations.length,1)
    assert.equal(held.allocations[0].status,'held')
    assert.equal(held.allocations[0].amount_minor,value)
    const atRisk=await remaining(maker,attempt,76000-value)
    save('competing-refunds',{amount,replies,held,atRisk,customer:await check(0,'pending')})
    emit('overcommit-protection',{amount,winner:value,failure,atRisk,payments:held.entries.length})
    await verified(maker,checker,first,'reject')
    const unlocked=balances(s.t)
    assert.equal(unlocked.allocations[0].status,'failed')
    assert.deepEqual(unlocked.entries,before.entries)
    await remaining(maker,attempt,76000)
    const next=amount[1-winner]
    const second=await maker.post(uri,submit(next),202)
    await verified(maker,checker,second)
    const reviewed=balances(s.t)
    assert.deepEqual(reviewed.entries,before.entries)
    await remaining(maker,attempt,76000-next)
    const reserved=await check(0,'pending')
    assert.equal(await maker.post(uri,submit(value),409),'AFTER_SALE_REQUIRED')
    save('independent-review',{unlocked,reviewed,reserved})
    await hooks(s,async post=>{
      const failed=returned(s,second,next,'refund',event.tx,'failed')
      await post(failed)
      const released=balances(s.t)
      assert.deepEqual(released.entries,before.entries)
      assert.equal(released.allocations.at(-1).status,'failed')
      await remaining(maker,attempt,76000)
      save('refund-failure',{released,customer:await check(0,'failed')})
      const finalKey=uuid()
      const third=await maker.post(uri,submit(value),202,{'Idempotency-Key':finalKey})
      const again=await maker.post(uri,submit(value),202,{'Idempotency-Key':finalKey})
      assert.equal(again.refund_ref,third.refund_ref)
      await verified(maker,checker,third)
      const ok=returned(s,third,value,'refund',event.tx)
      await post(ok)
      const settled=balances(s.t)
      await post(ok)
      await post({...ok,event_id:uuid()})
      assert.deepEqual(balances(s.t),settled)
      assert.equal(settled.entries.length,2)
      assert.equal(settled.entries[1].kind,'refund')
      assert.equal(settled.entries[1].original_entry_id,settled.entries[0].id)
      assert.equal(settled.entries[1].signed_minor,-value)
      assert.deepEqual(settled.allocations.map(x=>x.status),['failed','failed','confirmed'])
      assert.equal(Number(settled.items[0].qty_refunded),1)
      assert.equal(settled.claims.at(-1).status,'refunded')
      assert.equal(settled.reviews[3].original_id,settled.reviews[0].id)
      assert.notEqual(settled.reviews[3].reviewed_by,settled.reviews[3].recorded_by)
      const net=await remaining(maker,attempt,76000-value)
      const receipt=await check(value,'refunded')
      save('refund-once',{settled,net,receipt})
      const late=returned(s,second,next,'refund',event.tx)
      await post(late)
      const flagged=state(s.t)
      assert.deepEqual(balances(s.t).entries,settled.entries)
      assert.equal(flagged.cases.at(-1).reason,'REFUND_CONFLICT')
      assert.equal((await a('orders/'+row.ref)).payment_state,'reconciling')
      assert.deepEqual(await check(value,'refunded'),receipt)
      save('refund-conflict',flagged)
      emit('refund-verified',{paid:76000,confirmed:value,failed:next,held:0,net,duplicatePostings:0,
        buyer:receipt.refund_state,late:flagged.cases.at(-1).reason})
    },'pc_return')
  })
}
