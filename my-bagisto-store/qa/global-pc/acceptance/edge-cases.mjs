import assert from 'node:assert/strict'
import {spawnSync} from 'node:child_process'
import path from 'node:path'
import {qa,registration,emit,save,sha} from './run.mjs'
import {server} from './http.mjs'
import {state,market,preview,order,pay,uuid,pc} from './storefront.mjs'
import {office,overlap} from './office.mjs'
import {hooks,paymentEvent} from './gateway-check.mjs'
const {regionalRuntime}=await qa('regional')
export const edgeAccess={maker:['finance.read','finance.resolve','order.read','resource.read','fulfillment.read','fulfillment.assign'],
  checker:['finance.read','finance.resolve','order.read','fulfillment.read']}
const create=async(s,a,address)=>order(a,await preview(s,a,address))
async function timed(work){
  const start=Date.now()
  const response=await work()
  return {start,end:Date.now(),response}
}
function worker(s){
  const t=s.t
  const {pin}=registration(t)
  const run=regionalRuntime(t,{...pin,role:'worker',user:t.accounts.pc_settle.name},'worker','pc_settle')
  // 保持 PHP 出网封锁。发送结果未知必须转查询，严禁放行真实连接。
  assert.ok(run.args.some(x=>x.startsWith('disable_functions=')&&x.includes('curl_exec')))
  assert.equal(run.options.env.PAYMENT_GATEWAY,'mock')
  Object.assign(run.options.env,{PC_GATEWAY_KEYS:s.hookFlags.PC_GATEWAY_KEYS,PC_GATEWAY_WORKER:'true',
    PC_GATEWAY_POLICIES:s.flags.PC_GATEWAY_POLICIES,PC_INTL_SIGNATORIES:s.flags.PC_INTL_SIGNATORIES})
  const proc=spawnSync('php',[...run.args,path.join(t.app,'bootstrap/region-payment-worker.php')],{...run.options,timeout:30000})
  assert.equal(proc.status,0,'test-worker '+(/^[A-Z_]+$/.test(proc.stderr.trim())?proc.stderr.trim():'unavailable'))
  return JSON.parse(proc.stdout)
}
export async function timeout(s,a,address,other){
  const row=await create(s,a,address)
  const orderPath='orders/'+row.ref
  const path=orderPath+'/payment-attempts'
  const input={version:row.version,method:'sandbox',return_key:'order'}
  const before=state(s.t)
  const race=await server(s.t,via=>Promise.all([timed(()=>a(path,201,input)),timed(()=>a(path,201,input,{via}))]),pc(s))
  overlap(race)
  const p=race[0].response
  assert.equal(p.attempt_ref,race[1].response.attempt_ref)
  const ref=p.attempt_ref
  const query=()=>a(path+'/'+ref)
  const sent=state(s.t)
  assert.equal(sent.attempts.length,before.attempts.length+1)
  assert.equal(sent.dispatch.length,before.dispatch.length+1)
  await a('orders/'+other.ref+'/payment-attempts/'+ref,404)
  const code=await a(path+'/'+ref+'?result=success',null,undefined,{raw:true})
  assert.ok([200,422].includes(code.status))
  assert.deepEqual(state(s.t),sent)
  const results=[]
  for(let i=0;i<sent.dispatch.length+1;i++){
    const w=worker(s)
    results.push(w.status)
    if(w.status!=='idle')break
  }
  assert.equal(results.at(-1),'unknown')
  const conflict=await query()
  assert.equal(conflict.status,'reconciling')
  const unknown=state(s.t)
  assert.equal(unknown.dispatch.at(-1).status,'query')
  assert.equal(unknown.dispatch.at(-1).tries,1)
  assert.equal(unknown.dispatch.at(-1).last_error,'GATEWAY_UNKNOWN')
  assert.equal((await a(path,201,input)).attempt_ref,ref)
  assert.deepEqual(state(s.t).facts,before.facts)
  assert.equal(state(s.t).dispatch.length,sent.dispatch.length)
  const settled=paymentEvent(s,p)
  await hooks(s,post=>post(settled))
  const confirmed=await query()
  assert.equal(confirmed.status,'confirmed')
  const after=state(s.t)
  assert.equal(after.facts.length,before.facts.length+1)
  save('payment-attempts',{race,sent,results,unknown,conflict,confirmed,after})
  emit('unknown-outcome',{before:sent.dispatch.at(-1).status,guard:'curl_exec disabled',after:unknown.dispatch.at(-1).status,
    attempts:1,externalCalls:0,crossOrder:404,customerResult:code.status,verifiedByHook:confirmed.status})
}

export async function cancelRace(s,a,address,mode){
  const before=state(s.t)
  const row=await create(s,a,address)
  const path='orders/'+row.ref
  const current=()=>a(path)
  const p=await pay(a,row)
  const {version}=await current()
  const data={version,reason:'Synthetic time window'}
  const cancel=async()=>{
    const r=await a(path+'/cancel',null,data,{raw:true})
    return {status:r.status,result:r.json.data?.status,code:r.json.error?.code,released:r.json.data?.inventory_released}
  }
  const event=paymentEvent(s,p)
  const expired=paymentEvent(s,p,'expired')
  const held=state(s.t)
  assert.equal(held.reserved[0].qty,before.reserved[0].qty+1)
  const evidence=[]
  if(mode==='released'){
    await hooks(s,post=>post(expired))
    const first=await cancel()
    evidence.push(first)
    assert.deepEqual([first.status,first.result,first.released],[200,'canceled',true])
    assert.equal((await current()).status,'canceled')
    assert.deepEqual(state(s.t).reserved,before.reserved)
    await hooks(s,post=>post(event))
  }else{
    await hooks(s,post=>hooks(s,async second=>{
      const attempts=[['cancel',cancel],['expired',()=>post(expired)],['received',()=>second(event)]]
      if(process.argv.includes('second'))attempts.reverse()
      const observed=await Promise.all(attempts.map(([,call])=>timed(call)))
      const race=process.argv.includes('second')?[...observed].reverse():observed
      emit('race-order',{launch:attempts.map(([operation])=>operation),times:observed.map(x=>[x.start,x.end])})
      evidence.push(...race)
      overlap(race)
      assert.ok([200,409].includes(race[0].response.status))
    }))
  }
  const after=state(s.t)
  const view=await current()
  const latest=after.orders.at(-1)
  const related=after.cases.filter(c=>c.order_id===latest.id)
  const n=after.facts.length-before.facts.length
  const released=after.holds.at(-1).status==='released'
  const result={mode,ref:row.ref,status:view.status,payment:view.payment_state,moneyDelta:n,releaseDelta:Number(released),
    inventoryBefore:before.reserved[0].qty,held:held.reserved[0].qty,final:after.reserved[0].qty,
    windows:evidence.map(x=>[x.start,x.end,x.response?.status??x.response?.code]),cases:related.map(c=>c.reason)}
  save('timing-'+mode,{before,held,evidence,after,result})
  emit('cancel-'+mode,result)
  assert.equal(view.payment_state,'reconciling')
  assert.equal(view.status,latest.status)
  assert.equal(after.receipts.length,held.receipts.length+2)
  assert.ok([0,1].includes(n))
  assert.equal(related.length,1)
  assert.equal(related[0].status,'open')
  assert.ok(['CONFLICTING_RESULT','LATE_OR_CONFLICTING_RECEIPT'].includes(related[0].reason))
  assert.equal(after.reserved[0].qty,held.reserved[0].qty-Number(released))
  assert.equal(after.holds.at(-1).quantity,1)
  assert.equal(released,latest.status==='canceled')
  if(mode==='released')assert.equal(released,true)
  if(latest.status!=='processing')assert.equal(n,0)
  if(latest.status==='processing'){
    assert.equal(n,1)
    assert.equal(after.facts.at(-1).order_id,latest.id)
    assert.equal(after.facts.at(-1).signed_minor,76000)
  }
  for(const name of ['inventory','fulfillments','shipments','units'])assert.deepEqual(after[name],before[name])
  assert.equal((await cancel()).status,409)
  await hooks(s,post=>post(event))
  assert.deepEqual(state(s.t),after)
  return {row,issue:related[0]}
}

// 使用同一测试市场的另一张订单，核对已签名但内容错配的入账事实。
export async function mismatch(s,a,address){
  const row=await create(s,a,address)
  const p=await pay(a,row)
  const valid=paymentEvent(s,p)
  const before=state(s.t)
  await hooks(s,async post=>{
    await post(valid,403,{'X-Settlement-Signature':'0'.repeat(64)})
    await post({...valid,account:uuid()},403)
    assert.deepEqual(state(s.t),before)
    await post({...valid,amount:{...valid.amount,currency:'ZZZ'}})
    await post({...valid,event_id:uuid(),amount:{...valid.amount,amount_minor:'77002'}})
    await post({...valid,event_id:uuid(),merchant_order_no:'I'+uuid().replaceAll('-','')})
  })
  const after=state(s.t)
  assert.deepEqual(after.facts,before.facts)
  assert.deepEqual(after.orders,before.orders)
  assert.deepEqual(after.holds,before.holds)
  const current=await a('orders/'+row.ref)
  assert.equal(current.payment_state,'reconciling')
  const extra=after.cases.slice(before.cases.length)
  assert.deepEqual(extra.map(r=>r.reason),['PROVIDER_MISMATCH','PROVIDER_MISMATCH','UNMAPPED_PAYMENT'])
  assert.equal(extra[0].order_id,after.orders.at(-1).id)
  assert.equal(extra[2].order_id,null)
  emit('wrong-settlement',{badProof:403,badAccount:403,issues:extra.map(r=>r.reason),postingDelta:0,orderDelta:0})
  save('wrong-settlement',{before,after})
  return {row,issue:extra[0]}
}
export async function freezeDispatch(s,inputs){
  assert.ok(inputs.length)
  const from=state(s.t)
  const check=await office(s,async maker=>{
    const list=(await maker.read('fulfillments?flow=buy')).items
    const codes=[]
    for(const {row} of inputs){
      const item=list.find(x=>x.order_ref===row.ref)
      assert.ok(item)
      const url='fulfillments/'+item.ref
      const details=await maker.read(url)
      assert.equal(details.funded,false)
      const stamp=sec=>new Date(Date.now()+sec*1000).toISOString().split('.')[0]+'Z'
      const result=await maker.post(url+'/assign',{version:details.version,partner_ref:details.partner_ref,
        capability_ref:details.capability_ref,schedule:{start_at:stamp(600),end_at:stamp(4200)},resource_refs:[]},409)
      assert.ok(['VERSION_CONFLICT','FULFILLMENT_BLOCKED'].includes(result))
      codes.push(result)
    }
    return codes
  },'pc_dispatch',{PC_FULFILLMENT_MARKETS:market,PC_FULFILLMENT_START_MARKETS:market})
  assert.deepEqual(state(s.t),from)
  emit('blocked-dispatch',{count:inputs.length,rejected:check,shipments:0})
}
export async function cases(s,inputs){
  const proofs={}
  const assign=inputs.map(({row,issue})=>{
    const ref=uuid()
    const resolution='no_transfer'
    proofs[ref]={case_ref:issue.ref,resolution,region:'INTL'}
    return {row,issue,evidence_ref:ref}
  })
  const start=state(s.t)
  const facts=await office(s,async(maker,checker)=>{
    const list=await maker.read('reconciliation')
    const processed=[]
    for(const {row,issue,evidence_ref} of assign){
      const entry=list.items.find(x=>x.ref===issue.ref)
      assert.ok(entry)
      assert.equal(entry.order_ref,row.ref)
      assert.equal(entry.assigned,false)
      const path='reconciliation/'+issue.ref+'/resolve'
      const change=await maker.post(path,{version:entry.version,evidence_ref:uuid(),reason:'QA review required',resolution:'investigate'},200)
      assert.equal(change.status,'reviewing')
      const record=(await checker.read('reconciliation?ref='+issue.ref)).items[0]
      assert.equal(record.assigned,true)
      assert.equal(record.version,entry.version+1)
      // 仅对明确没有转账的错币种样本做双人关闭。迟到入账的案例继续核查。
      if(issue.reason==='PROVIDER_MISMATCH'){
        const body={version:record.version,resolution:'no_transfer',reason:'No transfer for synthetic negative case',evidence_ref}
        await maker.post(path,body,403)
        assert.equal(await checker.post(path,{...body,evidence_ref:uuid()},409),'EVIDENCE_REQUIRED')
        const closed=await checker.post(path,body,200)
        assert.equal(closed.status,'closed')
        assert.equal(await checker.post(path,body,409),'VERSION_CONFLICT')
      }
      processed.push({order:row.ref,case:issue.ref,assigned:record.assigned,reason:record.reason})
    }
    return processed
  },'pc_cases',{PC_FINANCE_EVIDENCE:JSON.stringify({[market]:proofs})})
  const after=state(s.t)
  for(const k of ['orders','facts','reserved','holds','inventory','units','shipments'])assert.deepEqual(start[k],after[k])
  save('case-review',{facts,before:start.cases,after:after.cases})
  emit('case-review',{count:facts.length,owners:after.cases.filter(x=>x.owner_id).length,
    closed:after.cases.filter(x=>x.status==='closed').length,changedPostings:0})
}
