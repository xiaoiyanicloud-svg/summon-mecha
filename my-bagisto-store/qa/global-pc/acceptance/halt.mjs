import assert from 'node:assert/strict'
import {emit,save,qa} from './run.mjs'
import {server} from './http.mjs'
import {state,pc,pay,market,uuid} from './storefront.mjs'
import {hooks} from './gateway-check.mjs'
import {audit,office} from './office.mjs'
const {asOperator}=await qa('market-tools')
const {withWorkspace}=await qa('workspace')

const claim=async(s,a,order)=>{
  const current=await a('orders/'+order.ref)
  const {line_ref}=current.lines[0]
  const data={version:current.version,quantity:1,type:'complaint',line_ref,reason:'QA complaint during suspension'}
  const ticket=await a('orders/'+order.ref+'/after-sales',202,data)
  assert.equal(ticket.status,'reviewing')
  await office(s,async(maker,checker)=>{
    const item=(await checker.read('order-claims')).items.find(x=>x.ref===ticket.ticket_ref)
    assert.equal(item.type,'complaint')
    const reviewed=await checker.post('order-claims/'+item.ref+'/review',audit(item.version,'reject'),200)
    assert.equal(reviewed.status,'rejected')
  })
  const receipt=await a('after-sales/'+ticket.ticket_ref)
  assert.equal(receipt.status,'rejected')
  assert.equal(receipt.type,'complaint')
  emit('appeal',{order:order.ref,ref:ticket.ticket_ref,submitted:ticket.status,review:receipt.status,owner:receipt.order_ref})
}
async function withdraw(s,a){
  const {t,item}=s
  const suffix='products/'+item.product_ref
  await a(suffix)
  const flags={PC_GATEWAY_POLICIES:s.flags.PC_GATEWAY_POLICIES}
  let reply
  await withWorkspace(t,(_,base)=>asOperator(t,base,s.old,'approver',async ({post})=>{
    const path='listings/'+item.listing.ref+'/withdraw'
    const payload={version:3,reason:'QA withdraw while payment initiation is unavailable'}
    const result=await post(path,payload,200)
    assert.equal(result.release_rev,2)
    assert.equal(await post(path,payload,409),'VERSION_CONFLICT')
    reply=result
    return result
  }),true,(profile,env)=>{
    const pin=JSON.parse(env.PC_DEPLOYMENT)
    assert.equal(pin.region,'INTL')
    assert.equal(pin.environment,'testing')
    assert.equal(pin.database,'summon_mecha_step10_test')
    assert.equal(pin.user,t.accounts.staff.name)
    const caps={[s.flow]:['display']}
    env.PC_DEPLOYMENT=JSON.stringify({...pin,feature_caps:caps})
    Object.assign(env,flags)
    profile.market_policy={caps,listings:{[market]:{read:true,write:true}}}
  },'staff')
  assert.equal(await a(suffix,404),'NOT_FOUND')
  emit('withdrawal',{market,product:item.product_ref,before:200,after:404,version:reply.version,conflict:409})
}
export function paused(s,work){
  const flags={...s.flags,PC_GATEWAY_POLICIES:JSON.stringify({[s.ref]:{...s.gateway,accept_new:false}})}
  const hookFlags={...s.hookFlags,PC_GATEWAY_POLICIES:flags.PC_GATEWAY_POLICIES}
  return server(s.t,via=>work({...s,flags,hookFlags},via),pc(s,{flags}))
}
export async function follow(s,a,row,attempt,event,check){
  await paused(s,async(stopped,via)=>{
    const owner=(suffix,status,body,opts)=>a(suffix,status,body,{...opts,via})
    const path='orders/'+row.ref
    const query=path+'/payment-attempts/'+attempt.attempt_ref
    const previous=await owner(query)
    const old=state(s.t)
    await hooks(stopped,post=>post(event))
    const current=await owner(query)
    assert.equal(current.status,'confirmed')
    const paid=await owner(path)
    assert.equal(paid.payment_state,'confirmed')
    assert.equal(old.attempts.length,state(s.t).attempts.length)
    save('pause',{old,previous,current,callback:state(s.t)})
    emit('paused-callback',{gatewayStart:false,attempts:old.attempts.length,before:previous.status,after:current.status})
    await check('appeal',()=>claim(stopped,owner,row))
    await check('withdrawal',()=>withdraw(stopped,owner))
    await check('historic-read',async()=>{
      assert.equal((await owner(path)).ref,row.ref)
      assert.equal((await owner(query)).status,'confirmed')
    })
    return check('refund',()=>stopped.afterSale(stopped,owner,row,attempt,event))
  })
}
