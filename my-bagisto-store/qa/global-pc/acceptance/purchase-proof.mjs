import assert from 'node:assert/strict'
import {emit,save} from './run.mjs'
import {buyer,order,input,pay,preview,state} from './storefront.mjs'
import {review,amount} from './certificate.mjs'
import {hooks,paymentEvent} from './gateway-check.mjs'

const checkPrice=(src,expected=amount)=>assert.equal(String(src),String(expected))
function compare(s,proof,db,view){
  const {p}=proof
  assert.equal(db.sales.length,1)
  assert.equal(db.items.length,1)
  assert.equal(db.lines.length,1)
  assert.equal(db.contracts.length,1)
  const [saved]=db.lines,[header]=db.sales,[line]=db.items,[agreement]=db.contracts
  assert.equal(line.order_id,header.id)
  assert.equal(saved.order_item_id,line.id)
  assert.equal(agreement.context_id,saved.context_id)
  assert.equal(agreement.template_ref,s.settings.template_ref)
  assert.equal(header.order_currency_code,'USD')
  assert.equal(header.order_type,'skill')
  assert.equal(JSON.parse(line.additional).skill.version_id,s.info.version)
  assert.equal(JSON.parse(line.additional).skill.device_id,s.info.device)
  const quote=p.items[0]
  assert.equal(quote.offer_ref,s.item.offer.ref)
  assert.equal(quote.public_id,s.item.product_ref)
  const terms=JSON.parse(agreement.terms)
  assert.equal(terms.approval_ref,s.settings.approval_ref)
  assert.deepEqual(terms.items,p.items)
  assert.deepEqual(terms.totals,p.totals)
  assert.deepEqual(JSON.parse(agreement.price_versions),p.price_versions)
  assert.deepEqual(JSON.parse(saved.sku_snapshot),quote)
  assert.equal(saved.rate_rev,String(p.price_versions[0]))
  const fixed=JSON.parse(saved.terms).price
  assert.equal(fixed.price_version,p.price_versions[0])
  assert.equal(fixed.money.currency,'USD')
  assert.equal(Number(line.qty_ordered),1)
  checkPrice(fixed.money.amount_minor)
  checkPrice(quote.unit_minor)
  checkPrice(quote.line_minor)
  checkPrice(p.totals.order_due_minor)
  checkPrice(JSON.parse(saved.amounts).goods_minor)
  checkPrice(view.lines[0].amounts.goods_minor)
  checkPrice(Math.round(Number(header.grand_total)*100))
  checkPrice(Math.round(Number(line.total)*100))
  assert.equal(db.skill_entitlements,1)
  assert.equal(db.pc_skill_purchases,1)
  assert.equal(db.rights[0].skill_version_id,s.info.version)
  assert.equal(db.rights[0].order_item_id,line.id)
  assert.equal(db.rights[0].delivery_channel,'app')
  assert.equal(db.pc_market_holds,0)
  assert.equal(db.deploy_task,0)
  emit('accepted-order',{order:view.ref,approved:s.settings.approval_ref,rate:saved.rate_rev,quantity:saved.quantity,
    orderMinor:p.totals.order_due_minor,snapshotMinor:JSON.parse(saved.amounts).goods_minor,buyerMinor:view.lines[0].amounts.goods_minor,
    digest:saved.digest,contract:agreement.digest,rights:db.skill_entitlements,tasks:db.deploy_task})
}
export async function purchase(s,api){
  const {a,address_ref}=await buyer(s,api)
  const dev=(await a('me/assets?kind=devices')).items
  assert.equal(dev.length,1)
  const device_ref=dev[0].ref
  const request=input(s,address_ref,1,{device_ref})
  const initial=state(s.t)
  const blocked=await a('orders/preview',null,request,{raw:true})
  emit('stock-enabled',{status:blocked.status,error:blocked.json?.error?.code,warnings:blocked.json?.data?.warnings,can:blocked.json?.data?.can_submit})
  assert.ok(blocked.status===409||blocked.status===200&&blocked.json.data.can_submit===false)
  assert.deepEqual(state(s.t),initial)
  for(const stage of ['digital','wrong-channel','market-channel']){
    const {attribute,effective,lookup}=review(s,stage)
    emit('effective-'+stage,{attribute,effective,lookup})
    assert.equal(Number(attribute.boolean_value),0)
    assert.equal(Number(attribute.value_per_channel),1)
    assert.equal(effective,stage!=='market-channel')
    if(stage==='market-channel')break
    const denied=await a('orders/preview',null,request,{raw:true})
    emit('denied-'+stage,{status:denied.status,code:denied.json.error?.code,can:denied.json.data?.can_submit})
    assert.ok(denied.status===409||denied.status===200&&denied.json.data.can_submit===false)
    assert.deepEqual(state(s.t),initial)
  }
  const options=new URLSearchParams({area_ref:s.u.area,device_ref,offer_ref:s.item.offer.ref})
  const endpoint='skills/'+s.item.product_ref+'/eligibility?'+options
  const denied=await a(endpoint+'&firmware=qa-invalid')
  assert.equal(denied.purchasable,false)
  emit('firmware-denied',{visible:denied.display,purchasable:denied.purchasable,reasons:denied.reasons})
  review(s,'missing')
  try{
    const absent=await a(endpoint)
    emit('missing-local-receipt',{purchasable:absent.purchasable,reasons:absent.reasons})
    assert.equal(absent.purchasable,false)
  }finally{review(s,'restored')}
  const fit=await a(endpoint)
  emit('eligibility',{level:fit.level,allowed:fit.allowed_channels,can:fit.purchasable,reasons:fit.reasons,wrongFirmware:denied.reasons})
  assert.equal(fit.level,'L1')
  assert.deepEqual(fit.allowed_channels,['app'])
  assert.equal(fit.purchasable,true)
  const proof=await preview(s,a,address_ref,1,{device_ref})
  assert.equal(proof.p.flow,'skills')
  const row=await order(a,proof)
  assert.equal((await order(a,proof)).ref,row.ref)
  const url='orders/'+row.ref
  const created=state(s.t)
  emit('inventory-on-create',{before:initial.reserved,after:created.reserved,stock:created.inventory})
  save('digital-inventory',{initial,created})
  assert.deepEqual(created.inventory,initial.inventory)
  assert.deepEqual(created.reserved,initial.reserved)
  const pending=await a(url)
  const db=review(s)
  save('proof-snapshot',{quote:proof.p,snapshot:db,order:pending})
  const receipt=await a('me/assets?kind=entitlements')
  const pre=receipt.items[0]
  if(pre) {
    const before=await a('entitlements/'+pre.ref+'?device_ref='+device_ref)
    assert.deepEqual(before.allowed_actions,[])
    assert.ok(!before.asset_ref)
  }
  emit('payment-required',{canDownload:false,pending:pending.status,visible:!!pre})
  const attempt=await pay(a,row)
  const event=paymentEvent(s,attempt)
  await hooks(s,async post=>{await post(event);await post(event)})
  const after=state(s.t)
  emit('inventory-after-payment',{reserved:after.reserved,stock:after.inventory,entries:after.facts.length})
  assert.equal(after.facts.length,1)
  checkPrice(after.facts[0].signed_minor)
  assert.deepEqual(after.reserved,initial.reserved)
  assert.deepEqual(after.inventory,initial.inventory)
  const paid=await a(url)
  assert.equal(paid.payment_state,'confirmed')
  const rights=(await a('me/assets?kind=entitlements')).items
  assert.equal(rights.length,1)
  const ref=rights[0].ref
  const detail=await a('entitlements/'+ref+'?device_ref='+device_ref)
  emit('owner-eligible',{version:detail.skill_version,manual:detail.manual,actions:detail.allowed_actions,
    reason:detail.reason,entitlement:detail.ref,claim:detail.device_ref})
  assert.ok(detail.allowed_actions.includes('acknowledge'))
  assert.equal(detail.asset_ref,s.batch.tech.asset_ref)
  assert.equal(detail.skill_version,s.batch.tech.skill_version)
  const now=review(s)
  save('paid-claim',{snapshot:now,order:paid,detail})
  const compareOrder=()=>{
    assert.deepEqual(now.lines,db.lines)
    assert.deepEqual(now.contracts,db.contracts)
    compare(s,proof,db,paid)
  }
  return {a,api,detail,ref,device_ref,row,compareOrder,inventory:initial}
}
