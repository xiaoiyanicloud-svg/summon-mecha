import assert from 'node:assert/strict'
import {setTimeout as delay} from 'node:timers/promises'
import {emit,save,sha,run,safeError,legacy,qa} from './run.mjs'
import {client,server,fixture} from './http.mjs'
import {signed} from './identities.mjs'
import {callbacks,hooks,paymentEvent} from './gateway-check.mjs'
import {state,store,buyer,preview,input,order,pc,pay,uuid,market} from './storefront.mjs'

async function guestTrial(s,api,a,address_ref){
  const initial=state(s.t)
  const guest=client(api,market,'ja')
  await guest('context')
  const estimate=await guest('orders/preview',200,input(s))
  assert.equal(estimate.requires_login,true)
  assert.equal(estimate.can_submit,false)
  assert.ok(estimate.warnings.includes('ADDRESS_REQUIRED'))
  const snapshot=await preview(s,a,address_ref)
  assert.equal(await guest('orders/preview',401,input(s,address_ref)),'AUTH_REQUIRED')
  assert.equal(await guest('orders',401,snapshot.body),'AUTH_REQUIRED')
  const other=await signed(api,{...s.u,email:s.u.linked})
  assert.equal(await other('orders',409,snapshot.body),'RECONFIRM_REQUIRED')
  assert.deepEqual(state(s.t),initial)
  emit('guest-trial',{status:200,warning:estimate.warnings,requiresLogin:true,borrowedAddress:401,submit:401,
    otherUser:409,orders:initial.orders.length,holds:initial.holds.length,reserved:initial.reserved,charges:initial.attempts.length})
}

async function submit(s,a,address_ref,api2){
  const t=s.t
  const plan={quantity:1,flow:s.flow,mode:'onsite',area_ref:s.u.area}
  const token={public_id:s.item.product_ref,variant_ref:s.item.source.sku_ref,offer_ref:s.item.offer.ref}
  const available=await a('availability',200,{...token,plan})
  emit('offer',{decision:available.decision,reason:available.reason,area:available.area_ref,price:available.price?.money})
  assert.equal(available.decision,'CHECKOUT')
  const initial=state(t)
  const spare=await preview(s,a,address_ref)
  const changed=await preview(s,a,address_ref,2)
  const p=await preview(s,a,address_ref)
  const path='orders'
  const key=p.key
  const attempt=via=>a(path,201,p.body,{key,via})
  // 在写入订单、事件、库存之后模拟行快照写权限暂不可用。整个事务必须回滚。
  await server(t,async broken=>{
    const r=await a(path,503,p.body,{key,via:broken})
    assert.equal(r,'REGION_UNAVAILABLE')
    assert.deepEqual(state(t),initial)
    emit('T10.6-rollback',{status:503,orders:0,events:0,held:0,submissions:0,orphan:0})
  },pc(s,{account:'pc_snapshot'}))
  const repeat=process.argv.includes('second')
  const race=await Promise.all(repeat?[attempt(api2),attempt()]:[attempt(),attempt(api2)])
  const row=race[0]
  const after=state(t)
  save('double-submit',{initial,idempotency:sha(key),refs:race.map(x=>[x.ref,x.replayed]),after})
  assert.equal(row.ref,race[1].ref)
  assert.deepEqual(race.map(r=>r.replayed).sort(),[false,true])
  assert.equal(after.reserved[0].qty,initial.reserved[0].qty+1)
  assert.equal(after.holds[0].quantity,1)
  assert.equal(after.contexts[0].source,'pc.intl')
  assert.deepEqual([after.orders.length,after.submissions,after.incomplete,after.snapshots,after.contracts,after.events],[1,1,0,1,1,1])
  assert.equal(await a(path,409,changed.body,{key}),'IDEMPOTENCY_CONFLICT')
  assert.equal(await a(path,409,p.body),'PREVIEW_CONSUMED')
  assert.deepEqual(state(t),after)
  assert.equal((await a(path+'/'+row.ref)).ref,row.ref)
  emit('committed',{ref:row.ref,buyer:row.status,replays:race.map(r=>r.replayed),reserved:after.reserved,events:after.events})
  const other=await preview(s,a,address_ref,repeat?2:1)
  await order(a,other) // 模拟回执未交付给浏览器。
  const second=await order(a,other)
  assert.equal(second.replayed,true)
  assert.notEqual(row.ref,second.ref)
  const beforeCancel=state(t)
  assert.equal(beforeCancel.holds.at(-1).quantity,repeat?2:1)
  assert.equal(beforeCancel.reserved[0].qty,after.reserved[0].qty+(repeat?2:1))
  emit('independent-intent',{quantity:repeat?2:1,orders:beforeCancel.orders.length,reserved:beforeCancel.reserved[0].qty})
  const cancel={version:second.version,reason:'QA synthetic cancellation'}
  const cancelKey=uuid()
  const same=await Promise.all([a('orders/'+second.ref+'/cancel',200,cancel,{key:cancelKey}),
    a('orders/'+second.ref+'/cancel',200,cancel,{key:cancelKey,via:api2})])
  assert.equal(same[0].request_ref,same[1].request_ref)
  assert.deepEqual(same.map(r=>r.replayed).sort(),[false,true])
  assert.equal(same[0].inventory_released,true)
  assert.equal(await a('orders/'+second.ref+'/cancel',409,cancel),'STATE_CONFLICT')
  const released=state(t)
  assert.deepEqual(released.reserved,after.reserved)
  assert.deepEqual(released.holds.map(x=>x.status),['held','released'])
  save('cancel',{receipts:same,replay:second.replayed,released})
  emit('release-once',{repeated:409,reserved:released.reserved})
  return {p,spare,row}
}
async function stale(s,a,{p,spare,row}){
  const end=Math.max(Date.parse(spare.p.expires_at),Date.parse(p.p.expires_at))
  assert.ok(Number.isFinite(end)&&end-Date.now()<61000)
  if(Date.now()<end+1100)await delay(end+1100-Date.now())
  const before=state(s.t)
  const recovered=await order(a,p)
  assert.equal(recovered.ref,row.ref)
  assert.equal(recovered.replayed,true)
  assert.equal(await a('orders',409,spare.body,{key:spare.key}),'RECONFIRM_REQUIRED')
  assert.deepEqual(state(s.t),before)
  emit('T10.2',{ref:row.ref,expiredAt:new Date(end).toISOString(),retriedAt:new Date().toISOString(),replayed:true,uncommitted:409,
    submissions:before.submissions,events:before.events,reserved:before.reserved})
}

async function scoped(s,a,address_ref,info,cn,fixtureCN,baseline){
  const original=state(s.t)
  const candidate=await preview(s,a,address_ref)
  const closed={...s.flags,PC_INTL_CHECKOUT:s.map({...s.settings,create:false})}
  await server(s.t,async via=>{
    const reason=await a('orders',403,candidate.body,{key:candidate.key,via})
    assert.equal(reason,'FEATURE_DISABLED')
    assert.equal((await a('orders/'+info.row.ref,200,undefined,{via})).ref,info.row.ref)
    assert.equal((await a('orders',201,info.p.body,{key:info.p.key,via})).replayed,true)
    emit('T14.2-close-entry',{status:403,reason,oldOrder:200,oldSubmission:201})
  },pc(s,{flags:closed}))
  const paused={...s.flags,PC_GATEWAY_POLICIES:JSON.stringify({[s.ref]:{...s.gateway,accept_new:false}})}
  await server(s.t,async via=>{
    const path='orders/'+info.row.ref
    const row=await a(path,200,undefined,{via})
    assert.ok(!row.payment_methods?.includes('sandbox'))
    const code=await a(path+'/payment-attempts',409,{version:row.version,return_key:'order',method:'sandbox'},{via})
    assert.equal(code,'PAYMENT_UNAVAILABLE')
    assert.deepEqual(await legacy(cn,fixtureCN),baseline)
    emit('T14.2-close-new-payment',{status:409,code,domestic:'unchanged',orders:200})
  },pc(s,{flags:paused}))
  assert.deepEqual(state(s.t),original)
}

await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const edge=process.argv.includes("finance")?await import("./edge-cases.mjs"):null
  const s=await store(intl,{access:edge?.edgeAccess})
  const errors=[]
  const check=async(name,work)=>{try{await work()}catch(e){emit('failed-'+name,safeError(e));errors.push(e)}}
  await server(intl,async api=>{
    const {a,address_ref}=await buyer(s,api)
    if(process.argv.includes('second'))await check('T02.3-PC',()=>guestTrial(s,api,a,address_ref))
    const info=await server(intl,api2=>submit(s,a,address_ref,api2),pc(s))
    await check('T14.2',()=>scoped(s,a,address_ref,info,cn,old,baseline))
    await check('T11.3',()=>callbacks(s,a,info.row))
    await check('T10.2-expiry',()=>stale(s,a,info))
    if(edge){
      const issues=[]
      await check('T11.2',()=>edge.timeout(s,a,address_ref,info.row))
      for(const mode of ['concurrent','released']){
        await check('T10.6-'+mode,async()=>issues.push(await edge.cancelRace(s,a,address_ref,mode)))
      }
      await check('T11.4',async()=>issues.push(await edge.mismatch(s,a,address_ref)))
      await check('T10.6-block',()=>edge.freezeDispatch(s,issues))
      await check('T11.6-account',()=>edge.cases(s,issues))
    }
  },pc(s))
  save('trade-final',state(intl))
  assert.deepEqual(await legacy(cn,old),baseline)
  emit('trade-rollback',baseline)
  if(errors.length)throw new AggregateError(errors,'see independent results')
})
