import assert from 'node:assert/strict'
import {emit,save,sha,qa,run,legacy} from './run.mjs'
import {server} from './http.mjs'
import {money,office,audit} from './office.mjs'
import {state,buyer,preview,order,pay,pc,uuid} from './storefront.mjs'
import {hooks,paymentEvent} from './gateway-check.mjs'
import {part,balances,returned,remaining,verified} from './finance.mjs'
import {rental,dispatch,bills,inspect,statement,iso} from './rental.mjs'

const verifyBalance=process.argv.includes('deposit')
function receiptAt(order,refund,deduction,balance){
  const [d]=order.deposits
  assert.deepEqual(d.amount,money(20000))
  assert.equal(d.confirmed,true)
  assert.equal(d.returned,false)
  const state=balance===0?'settled':'open'
  assert.deepEqual(d.settlement,{deducted:money(deduction),refunded:money(refund),balance:money(balance),state})
  emit('booked-deposit',{refund,deduction,balance,state})
}
const action=(version,fields={})=>({version,evidence_ref:uuid(),...fields})
function snapshot(t,key){
  const facts=state(t),movement=inspect(t),finance=balances(t)
  save(key,{facts,movement,finance})
  emit(key,{reserved:facts.reserved[0].qty,held:facts.holds.map(x=>x.status),
    units:movement.units.map(x=>x.status),steps:movement.actions.length,money:facts.facts.map(x=>[x.kind,x.signed_minor])})
  return {facts,movement,finance}
}
async function reach(s,a,row,previous){
  const t=s.t
  const current=()=>a('orders/'+row.ref)
  const initial=await current()
  const slots=inspect(t).slots.filter(x=>x.kind==='robot')
  assert.equal(slots.length,2)
  assert.equal(new Set(slots.map(x=>x.sn)).size,2)
  assert.equal(initial.status,'pending')
  const start_at=iso(slots[0].occupies_from.slice(0,19).replace(' ','T')+'Z')
  const end_at=iso(slots[0].service_end.slice(0,19).replace(' ','T')+'Z')
  return dispatch(s,async(maker,checker)=>{
    const entry=(await maker.read('fulfillments?flow=rent')).items.find(x=>x.order_ref===row.ref)
    assert.ok(entry)
    const url='fulfillments/'+entry.ref
    const read=()=>maker.read(url)
    const get=await read()
    const {partner_ref,capability_ref,contract_ref}=get
    assert.equal(partner_ref,s.terms.partner_ref)
    assert.equal(capability_ref,s.item.source.capability_ref)
    assert.equal(get.timezone,s.terms.timezone)
    const refs=get.items[0].rental_refs
    assert.deepEqual([...refs].sort(),slots.map(x=>x.ref).sort())
    const assign={version:0,partner_ref,capability_ref,schedule:{start_at,end_at},resource_refs:refs}
    const deny=async(label)=>{
      const before=inspect(t)
      const code=await maker.post(url+'/assign',assign,409)
      assert.ok(['FULFILLMENT_BLOCKED','VERSION_CONFLICT'].includes(code))
      assert.deepEqual(inspect(t),before)
      assert.equal((await read()).funded,false)
      emit(label,{code,status:409,units:0})
    }
    await deny('shipment-unpaid')
    const charge=await pay(a,initial)
    assert.deepEqual(charge.amount,money(76000))
    const income=paymentEvent(s,charge)
    await hooks(s,post=>post(income))
    const partial=await current()
    assert.equal(partial.status,'pending_payment')
    assert.equal(partial.payment_part,'deposit')
    assert.ok(partial.deposits.some(x=>!x.confirmed&&x.amount.amount_minor==='20000'))
    if(verifyBalance)assert.equal(partial.deposits[0].settlement,undefined)
    await deny('shipment-deposit-missing')
    const advance=await pay(a,partial)
    assert.deepEqual(advance.amount,money(20000))
    const deposit=paymentEvent(s,advance,'success','charge_deposit')
    await hooks(s,async post=>{await post(deposit);await post(deposit)})
    const paid=await current()
    assert.equal(paid.status,'processing')
    assert.equal(paid.payment_state,'confirmed')
    assert.ok(paid.deposits.some(x=>x.confirmed&&x.amount.amount_minor==='20000'))
    if(verifyBalance)receiptAt(paid,0,0,20000)
    assert.equal((await read()).funded,true)
    await checker.post(url+'/assign',assign,403)
    assert.equal(await maker.post(url+'/assign',{...assign,partner_ref:uuid()},409),'SUPPLY_CHANGED')
    assert.equal(await maker.post(url+'/assign',{...assign,resource_refs:[uuid(),refs[1]]},409),'SCHEDULE_CONFLICT')
    assert.equal(inspect(t).units.length,0)
    const assigned=await maker.post(url+'/assign',assign,200)
    assert.equal(assigned.status,'assigned')
    const units=(await read()).units
    assert.equal(units.length,2)
    const shipment={version:assigned.version,order_ref:row.ref,contract_ref,carrier:'Local QA only',tracking_no:'QA-'+uuid(),
      units:units.map(x=>({ref:x.ref,serial:slots.find(z=>z.ref===x.resource_ref).sn}))}
    const bad=structuredClone(shipment)
    bad.units[1].serial='PC-QA-CALENDAR-NO-MATCH'
    const untouched=inspect(t)
    assert.equal(await maker.post(url+'/ship',bad,409),'UNIT_UNAVAILABLE')
    assert.deepEqual(inspect(t),untouched)
    assert.equal(Number(balances(t).items[0].qty_shipped),0)
    const key=uuid()
    const ship=()=>maker.post(url+'/ship',shipment,200,{'Idempotency-Key':key})
    const sent=await ship()
    assert.equal(sent.status,'shipped')
    const after=snapshot(t,'dispatched')
    assert.equal(Number(after.finance.items[0].qty_shipped),2)
    assert.equal((await ship()).version,sent.version)
    assert.equal(await maker.post(url+'/ship',shipment,409),'VERSION_CONFLICT')
    assert.equal(await maker.post(url+'/ship',{...shipment,version:sent.version},409),'SUPPLY_CHANGED')
    assert.deepEqual(inspect(t),after.movement)
    const visible=await current()
    assert.equal(visible.fulfillment_state,'shipped')
    assert.equal(visible.shipment.tracking_no,shipment.tracking_no)
    const cancel=await a('orders/'+row.ref+'/cancel',409,{version:visible.version,reason:'QA already shipped'})
    assert.equal(cancel,'STATE_CONFLICT')
    const ids=units.map(x=>x.ref)
    if(process.argv.includes('second'))ids.reverse()
    emit('return-sequence',{first:ids[0],second:ids[1],reverse:process.argv.includes('second')})
    const handover=action(sent.version,{handover_ref:uuid(),unit_refs:ids})
    assert.equal(await maker.post(url+'/handover',{...handover,unit_refs:ids.slice(0,1)},409),'UNIT_UNAVAILABLE')
    const active=await maker.post(url+'/handover',handover,200)
    assert.equal(active.status,'in_use')
    assert.equal((await current()).fulfillment_state,'in_use')
    const before=state(t)
    assert.equal(before.reserved[0].qty,previous+2)
    save('shipment-customer',{tracking:visible.shipment.tracking_no,carrier:visible.shipment.carrier,order_ref:row.ref,
      status:visible.fulfillment_state,idempotency:sha(key),cancel,contract_ref,partner_ref})
    const received=await maker.post(url+'/return',action(active.version,{units:[ids[0]]}),200)
    assert.equal(received.status,'in_use')
    const first=snapshot(t,'first-return')
    assert.deepEqual(first.movement.units.map(x=>x.status).sort(),['in_use','inspection'])
    assert.equal(first.facts.reserved[0].qty,previous+2)
    const wrong={units:[ids[0]],inspection_result:'maintenance',deductions:{damage:money(3000),overdue:money(0),approval_ref:uuid()}}
    assert.equal(await maker.post(url+'/inspect',action(received.version,wrong),409),'DEDUCTION_NOT_APPROVED')
    assert.deepEqual(inspect(t),first.movement)
    assert.deepEqual(state(t),first.facts)
    return {current,url,ids,contract_ref,partner_ref,charge,income,advance,deposit,received,line_ref:get.items[0].line_ref}
  })
}

async function restore(s,a,row,d,previous){
  const {current,url,ids,contract_ref,received,line_ref,advance}=d
  const t=s.t
  const evidence_ref=uuid(),approval_ref=uuid()
  const approval={region:'INTL',result:'deduction_approved',unit_ref:ids[0],contract_ref,evidence_ref,
    clause_ref:s.clause_ref,reviewer_id:s.sample.staff.users.approver,amount:money(3000)}
  const deductions={damage:money(3000),overdue:money(0),approval_ref}
  const refunds='orders/'+row.ref+'/refunds'
  await office(s,async maker=>{
    const attempt=part(await current(),advance,line_ref,20000)
    assert.equal(await maker.post(refunds,attempt,409),'INSPECTION_REQUIRED')
    assert.equal(balances(t).allocations.length,0)
  })
  await dispatch(s,async maker=>{
    const maintenance={version:received.version,units:[ids[0]],inspection_result:'maintenance',evidence_ref,deductions}
    const wrong={...maintenance,deductions:{...deductions,damage:money(3001)}}
    assert.equal(await maker.post(url+'/inspect',wrong,409),'DEDUCTION_NOT_APPROVED')
    const m=await maker.post(url+'/inspect',maintenance,200)
    assert.equal(m.status,'in_use')
    const blocked=snapshot(t,'in-repair')
    assert.equal(blocked.facts.reserved[0].qty,previous+2)
    assert.deepEqual(blocked.movement.units.map(x=>x.status).sort(),['in_use','maintenance'])
    assert.ok(blocked.movement.units.every(x=>!x.inactive))
    assert.equal(blocked.facts.facts.at(-1).signed_minor,-3000)
    const ret=await maker.post(url+'/return',action(m.version,{units:[ids[1]]}),200)
    assert.equal(ret.status,'inspection')
    const ok=action(ret.version,{units:[ids[1]],inspection_result:'released'})
    const pass=await maker.post(url+'/inspect',ok,200)
    assert.equal(pass.status,'maintenance')
    const half=snapshot(t,'partial-restock')
    assert.equal(half.facts.reserved[0].qty,previous+1)
    assert.equal(half.movement.units.find(x=>x.status==='maintenance').inactive,0)
    assert.equal(half.movement.units.find(x=>x.status==='released').inactive,1)
    assert.equal(await maker.post(url+'/inspect',{...ok,version:pass.version},409),'UNIT_UNAVAILABLE')
    assert.equal(await maker.post(url+'/complete',{version:pass.version,receipt_ref:uuid()},409),'FULFILLMENT_BLOCKED')
    assert.deepEqual(half.facts,state(t))
    const repaired=action(pass.version,{units:[ids[0]],inspection_result:'repaired'})
    const done=await maker.post(url+'/inspect',repaired,200)
    assert.equal(done.status,'returned')
    const all=snapshot(t,'all-restocked')
    assert.equal(all.facts.reserved[0].qty,previous)
    assert.equal(all.facts.holds[0].status,'released')
    assert.ok(all.movement.units.every(x=>x.inactive===1&&x.status==='released'))
    assert.ok(all.movement.slots.every(x=>x.status==='released'))
    assert.equal(await maker.post(url+'/inspect',{...repaired,version:done.version},409),'STATE_CONFLICT')
    assert.equal(await maker.post(url+'/complete',{version:done.version,receipt_ref:uuid()},409),'FULFILLMENT_BLOCKED')
    assert.deepEqual(state(t),all.facts)
    assert.equal((await current()).fulfillment_state,'returned')
    d.complete={version:done.version,receipt_ref:uuid()}
  },{[approval_ref]:approval})
  await office(s,async(maker,checker)=>{
    const latest=await current()
    if(verifyBalance)receiptAt(latest,0,3000,17000)
    const request=value=>part(latest,advance,line_ref,value)
    assert.equal(await maker.post(refunds,request(17001),409),'REFUND_EXCEEDED')
    await remaining(maker,advance,17000)
    const key=uuid()
    const claim=await maker.post(refunds,request(17000),202,{'Idempotency-Key':key})
    assert.equal((await maker.post(refunds,request(17000),202,{'Idempotency-Key':key})).refund_ref,claim.refund_ref)
    await remaining(maker,advance,0)
    await remaining(maker,d.charge,76000)
    await verified(maker,checker,claim)
    assert.equal(await maker.post(refunds,request(1),409),'REFUND_EXCEEDED')
    if(verifyBalance)receiptAt(await current(),0,3000,17000)
    const held=snapshot(t,'deposit-outstanding')
    assert.equal(held.finance.allocations[0].kind,'deposit_return')
    assert.equal(held.finance.allocations[0].status,'held')
    assert.deepEqual(held.facts.facts.map(x=>x.signed_minor),[76000,20000,-3000])
    const back=d.refund=returned(s,claim,17000,'deposit_return',d.deposit.tx)
    await hooks(s,async post=>{await post(back);await post(back)},'pc_return')
    const posted=snapshot(t,'deposit-posted')
    assert.deepEqual(posted.facts.facts.map(x=>x.signed_minor),[76000,20000,-3000,-17000])
    assert.equal(posted.finance.allocations[0].status,'confirmed')
    assert.ok(posted.facts.facts.slice(2).every(x=>x.original_entry_id===posted.facts.facts[1].id))
    assert.equal(posted.finance.allocations[0].source_id,posted.facts.facts[1].id)
    assert.equal(Number(posted.finance.items[0].qty_refunded),0)
    assert.equal(await maker.post(refunds,request(1),409),'REFUND_EXCEEDED')
    await remaining(maker,advance,0)
    await remaining(maker,d.charge,76000)
    const visible=await current()
    if(verifyBalance)receiptAt(visible,17000,3000,0)
    save('buyer-deposit',{deposits:visible.deposits,fulfillment_state:visible.fulfillment_state,payment_state:visible.payment_state})
    emit('deposit-reconciled',{in:20000,damage:3000,out:17000,net:0,orderPayment:76000,buyer:visible.deposits})
  })
}

async function complete(s,a,row,d){
  const {current,url,line_ref}=d
  const now=await current()
  const ticket=await a('orders/'+row.ref+'/after-sales',202,{version:now.version,line_ref,
    quantity:1,reason:'QA pending dispute',type:'complaint'})
  await dispatch(s,async maker=>{
    assert.equal(await maker.post(url+'/complete',d.complete,409),'FULFILLMENT_BLOCKED')
    assert.equal((await current()).fulfillment_state,'returned')
  })
  await office(s,async(maker,checker)=>{
    const item=(await checker.read('order-claims')).items.find(x=>x.ref===ticket.ticket_ref)
    assert.equal(item.status,'reviewing')
    const review=await checker.post('order-claims/'+item.ref+'/review',audit(item.version,'reject'),200)
    assert.equal(review.status,'rejected')
    assert.equal((await a('after-sales/'+item.ref)).status,'rejected')
  })
  await dispatch(s,async maker=>{
    const ack=await maker.post(url+'/complete',d.complete,200)
    assert.equal(ack.status,'completed')
    const done=await current()
    assert.equal(done.status,'completed')
    assert.equal(done.fulfillment_state,'completed')
    assert.equal(await maker.post(url+'/complete',d.complete,409),'VERSION_CONFLICT')
    const summary=snapshot(s.t,'completion')
    assert.equal(summary.movement.actions.filter(x=>x.action==='ship').length,1)
    assert.equal(summary.movement.actions.filter(x=>x.action==='complete').length,1)
    emit('dispute-and-receipt',{pending:409,decision:'rejected',owner:done.status,fulfillment:done.fulfillment_state})
  })
}
async function settle(s,row,d){
  const ref=d.url.split('/')[1]
  const path='settlements/'+ref
  const draft={version:0,evidence_ref:uuid(),reason:'Synthetic evidence only'}
  const proof=uuid()
  const evidence=await bills(s,async(maker,checker)=>{
    assert.equal(await maker.post(path+'/prepare',draft,409),'RECONCILIATION_REQUIRED')
    statement(s,[d.income,d.deposit,d.refund])
    const first=await maker.post(path+'/prepare',draft,200)
    assert.equal(first.status,'prepared')
    const review=v=>({version:v,bill_ref:first.bill_ref,reason:'QA supervised agreement',evidence_ref:uuid()})
    await maker.post(path+'/review',review(first.version),403)
    const pending=await checker.post(path+'/review',review(first.version),200)
    assert.equal(pending.status,'awaiting_partner')
    const view=await checker.read(path)
    assert.equal(view.payout,'manual_only')
    const f=view.statements[0]
    assert.equal(f.status,'awaiting_partner')
    assert.equal(f.notice_status,'manual_delivery')
    assert.equal(f.facts.contract_ref,d.contract_ref)
    assert.equal(f.facts.terms.agreement_ref,s.terms.agreement_ref)
    assert.equal(f.facts.terms.partner_ref,d.partner_ref)
    assert.equal(f.facts.terms.currency,'USD')
    assert.deepEqual(f.facts.basis,money(76000))
    assert.deepEqual(f.facts.payable,money(47500))
    assert.equal(f.delta_minor,'47500')
    assert.equal(f.facts.items.length,4)
    assert.equal(f.facts.items.reduce((a,x)=>a+Number(x.signed_minor),0),76000)
    assert.equal(f.facts.items.reduce((a,x)=>a+Number(x.basis_minor),0),76000)
    assert.equal(await checker.post(path+'/ack',review(pending.version),409),'EVIDENCE_REQUIRED')
    save('settlement-review',view)
    return {region:'INTL',result:'partner_acknowledged',partner_ref:d.partner_ref,notice_ref:f.notice_ref,
      digest:f.digest,bill_ref:f.bill_ref}
  })
  await bills(s,async(maker,checker)=>{
    const pending=await checker.read(path)
    const confirmation={version:pending.version,bill_ref:evidence.bill_ref,evidence_ref:proof,reason:'QA acknowledgment'}
    const ack=await checker.post(path+'/ack',confirmation,200)
    assert.equal(ack.status,'acknowledged')
    const confirmed=await checker.read(path)
    assert.equal(confirmed.statements[0].notice_status,'acknowledged')
    assert.equal(confirmed.statements[0].proof_ref,proof)
    assert.equal(await maker.post(path+'/prepare',{...draft,version:ack.version},409),'NO_ADJUSTMENT')
    assert.equal(inspect(s.t).bills.length,1)
    save('settlement-final',confirmed)
    emit('settlement',{order:row.ref,contract:d.contract_ref,partner:d.partner_ref,statementEntries:4,depositBalance:0,
      basis:76000,shareBps:6250,delta:47500,currency:'USD',mode:confirmed.payout,acknowledged:true,disbursed:false})
  },{[proof]:evidence})
}
await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const s=await rental(intl)
  try{
    await server(intl,async api=>{
      const {a,address_ref}=await buyer(s,api)
      const base=snapshot(intl,'start-rental')
      const previous=base.facts.reserved[0].qty
      const p=await preview(s,a,address_ref,2,s.window)
      assert.equal(p.p.totals.order_due_minor,'76000')
      assert.equal(p.p.totals.deposit_separate_minor,'20000')
      const row=await order(a,p)
      const ordered=snapshot(intl,'rental-created')
      assert.equal(ordered.facts.reserved[0].qty,previous+2)
      assert.equal(ordered.facts.orders[0].order_currency_code,'USD')
      assert.equal(Number(ordered.facts.orders[0].grand_total),760)
      const d=await reach(s,a,row,previous)
      await restore(s,a,row,d,previous)
      await complete(s,a,row,d)
      await settle(s,row,d)
      if(verifyBalance){
        const {depositScreen}=await import('./deposit-screen.mjs')
        const now=await d.current()
        receiptAt(now,17000,3000,0)
        await depositScreen(s,row,now)
      }
    },pc(s))
  }finally{
    snapshot(intl,'fulfillment-final')
    assert.deepEqual(await legacy(cn,old),baseline)
    emit('CN-restored',baseline)
  }
})
