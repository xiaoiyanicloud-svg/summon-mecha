import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import {qa,emit,save,registration,deploy,sha} from './run.mjs'
import {fixture,client,server} from './http.mjs'
import {identity,signed,policy} from './identities.mjs'
const {reservePort}=await qa('lab')
const {withWorkspace}=await qa('workspace')
const {actors}=await qa('catalog-tools')
const {region,local}=await qa('staff')
const {asOperator,bootstrap,marketState,record,command,listingBody,offerBody,decision,runMarket,withOperators}=await qa('market-tools')
const {setup,documentFor,authorized,applyPrice,localPrices}=await qa('price-tools')
const future='2099-01-01T00:00:00Z'
const valid_until='2098-01-01T00:00:00Z'
export const market='test-a'
export const levels=['display','consult','quote','order','fulfill']
export const contact={name:'Synthetic QA',phone:'0000000000'}
export const state=t=>fixture(t,'trade','state')
export const uuid=randomUUID
export const pc=(s,adjust={})=>({account:'pc_trade',flags:s.flags,caps:s.caps,events:['order.created'],...adjust})
export const hostHook='payments.example.invalid'

// 沿用项目已有的供给登记、审核与发布顺序。购买和租赁使用各自的能力和凭证。
async function supply(t,base,old,users,sample,flow) {
  const cn=t.region==='cn',market=sample.market??local(t)
  const {areas,product_ref}=sample
  const legal_ref=randomUUID(), contact_ref=randomUUID()
  const data={market,legal_ref,contact_ref,type:cn?'merchant':'provider',display_name:'QA '+market}
  const proof=(kind,claims)=>{
    const ref=randomUUID()
    const evidence={region:region(t),market,mode:'record',subject:users.localuser,legal_ref,kind,ref,claims,valid_until:future}
    assert.equal(record(t,evidence,null,'partner').ref,ref)
    return ref
  }
  const application_ref=proof('application',{type:data.type,contact_ref,display_name:data.display_name,shop_code:cn?'QA-SHOP':null})
  const agreement_ref=proof('agreement',{application_ref,contract_ref:randomUUID(),verification_ref:randomUUID()})
  const facts={area_ref:areas[0],flow,mode:'onsite',scope_key:product_ref,
    limits:{max_units:2,staff_refs:[randomUUID(),randomUUID()],parts_refs:[randomUUID()]},
    valid_from:'2021-01-01T00:00:00Z',valid_to:'2098-01-01T00:00:00Z'}
  const evidence_ref=proof('capacity',{...facts,agreement_ref})
  let partner,cap
  await asOperator(t,base,old,'localuser',async ({post})=>{partner=await post('partners',data,201)},market)
  const path='partners/'+partner.ref
  await asOperator(t,base,old,'approver',async ({post})=>{
    const ack=await post(path+'/review',{version:1,decision:'approve',reason:'QA scope checked',evidence_ref:agreement_ref},200)
    cap=await post(path+'/capabilities',{...facts,evidence_ref,version:ack.version},200,{},'PUT')
  },market)
  sample.qaPartner={ref:partner.ref,version:cap.version}
  return {product_ref,capability_ref:cap.capability_ref,sku_ref:randomUUID(),sku_code:'QA-LINK-501',source_ref:randomUUID(),
    source_code:flow==='skills'?cap.capability_ref:'QA-WH',seller_ref:legal_ref,evidence_ref:randomUUID(),
    stock_kind:flow==='skills'?'service':cn?'merchant':'warehouse',valid_until:'2097-01-01T00:00:00Z'}
}
async function approved(t,base,old,users,sample,prices,flow,amount,deposit){
  const {product_ref,translations}=sample
  const put=(mode,data)=>record(t,command(t,users.localuser,mode,data))
  const locale=put('localize',{product_ref,translations})
  const source=await supply(t,base,old,users,sample,flow)
  put('source',source)
  let listing,offer
  await asOperator(t,base,old,'localuser',async ({post})=>{
    listing=await post('listings',{...listingBody(product_ref,locale.translation_refs),flow},201)
    emit('listing',{flow,listing:listing.ref})
    offer=await post('offers',offerBody(listing.ref,source),201)
  })
  const doc=documentFor(prices[market],amount,0,'transaction','exempt')
  doc.price.unit=flow==='rent'?'unit_day':'unit'
  doc.price.deposit.amount_minor=String(deposit)
  doc.price.scope.freight.amount_minor='0'
  doc.price.scope.installation.amount_minor='0'
  await asOperator(t,base,old,'approver',async ({post})=>{
    assert.equal((await post('listings/'+listing.ref+'/publish',decision(2),200)).status,'published')
    emit('offer-published',{offer:offer.ref})
    const prepared=applyPrice(t,users,prices,market,'prepare_price',{offer_ref:offer.ref,document:doc})
    assert.equal(prepared.status,'pending')
    assert.equal((await post('offers/'+offer.ref+'/prices',doc,200)).version,1)
  })
  return {listing,source,offer,product_ref,priceApproval:doc.approval_ref}
}

export async function store(t,{flow='buy',amount=76000,deposit=0,access,prepare,extra=[]}={}){
  assert.equal(t.region,'intl')
  const old={password:randomUUID()},users=actors(),prices=setup()
  const permissions={localuser:['pricing.read','pricing.write','pricing.prepare','pricing.stop',...access?.maker??[]],
    approver:['pricing.read','pricing.write',...access?.checker??[]],modules:['market.prices']}
  const sample=bootstrap(t,old.password,users,permissions)
  const more=['market.resources','market.calendars','pc.identity','pc.assets','pc.inquiries','pc.orders',
    'pc.cancellations','pc.rentals','pc.claims','intl.orders','intl.funds','intl.gateway','intl.refunds','intl.delivery','intl.settlements',...extra]
  deploy(t,{...registration(t).pin,modules:more})
  const u=identity(t,randomUUID().slice(0,8))
  sample.areas[0]=u.area
  marketState(t,'stock-seed')
  marketState(t,'stock-separate')
  const ref=randomUUID(),area=randomUUID(),merchant='QA-'+randomUUID()
  const config={provider:'sandbox',currency:'USD',beneficiary:'QA seller',region:'INTL',methods:['sandbox'],merchant,
    credentials_ref:'intl.acceptance.'+randomUUID(),legal_ref:randomUUID(),approval_ref:randomUUID(),start:true,valid_until}
  const before=fixture(t,'trade','seed',{ref,area,config,writer:sample.staff.users.localuser,reviewer:sample.staff.users.approver})
  emit('trade-init',{flow,orders:before.orders.length,stock:before.inventory,reserved:before.reserved})
  assert.equal(before.orders.length,0)
  const caps={[flow]:levels}
  let item
  await withWorkspace(t,async (_,base)=>{
    await withOperators(t,base,old,async cached=>{
      item=await approved(t,base,cached,users,sample,prices,flow,amount,deposit)
      if(prepare)await prepare({t,base,cached,users,sample,item,flow,config})
    })
  },true,(profile,env)=>{
    const pin=JSON.parse(env.PC_DEPLOYMENT)
    assert.equal(pin.region,'INTL')
    assert.equal(pin.environment,'testing')
    assert.equal(pin.database,'summon_mecha_step10_test')
    assert.equal(pin.user,t.accounts.staff.name)
    const approvedCaps={[flow]:['display']}
    emit('admin-authority',{previous:pin.feature_caps,approved:approvedCaps,market})
    profile.market_policy={partners:{[market]:{read:true,register:true}},listings:{[market]:{read:true,write:true}},
      prices:localPrices(t,prices),caps:approvedCaps}
    env.PC_DEPLOYMENT=JSON.stringify({...pin,feature_caps:approvedCaps})
  },'staff')
  const authority={region:'INTL',currency:'USD',exponent:2,valid_until,revision:1,approval_ref:randomUUID()}
  const settings={...authority,template_ref:randomUUID(),payee_ref:config.legal_ref,seller_ref:item.source.seller_ref,
    seller:'QA store',preview:true,create:true,terms:{zh:'合成验收',en:'Synthetic only',ja:'試験用'}}
  const methods={sandbox:{enabled:true,kind:'provider',account_ref:ref,approval_ref:config.approval_ref}}
  const sales={...authority,enabled:true,delivery_verified:true,methods}
  const keys={region:'INTL',market,account:ref,key:randomUUID()+randomUUID(),protocol:'sandbox.v1',port:await reservePort()}
  const gateway={region:'INTL',market,approval_ref:config.approval_ref,accept_new:true,protocol:'sandbox.v1'}
  const map=doc=>JSON.stringify({[market]:{[flow]:doc}})
  const flags={PC_ACCOUNT_POLICY:policy(t,{email_password:true,postcode:'six_digits'}),PC_ASSET_MARKETS:market,
    PC_ASSET_WRITE_MARKETS:market,PC_CATALOG_MARKETS:market,PC_PARTNER_MARKETS:market,PC_STOCK_MARKETS:market,
    PC_AVAILABILITY_MARKETS:market,PC_CANCEL_MARKETS:market,PC_CATALOG_MAX_AGE_SECONDS:'1800',
    ...authorized(t,prices),PC_INTL_SIGNATORIES:JSON.stringify({[market]:{[ref]:config}}),
    PC_INTL_CHECKOUT:map(settings),PC_SALES_POLICY:map(sales),PC_GATEWAY_POLICIES:JSON.stringify({[ref]:gateway})}
  const hookFlags={PC_INTL_SIGNATORIES:flags.PC_INTL_SIGNATORIES,PC_GATEWAY_HOST:hostHook,PC_PAYMENT_HOOK:'true',
    PC_GATEWAY_KEYS:JSON.stringify({[config.credentials_ref]:keys})}
  emit('approved',{market,flow,product:item.product_ref,offer:item.offer.ref,methods:Object.keys(methods),amount,deposit})
  return {t,ref,area,u,config,keys,gateway,settings,sales,item,flow,flags,caps,map,hookFlags,old,sample,users,prices}
}
export async function buyer(s,api){
  const a=await signed(api,s.u)
  const address={country:'ZZ',subdivision:'S',city:'City0',area_ref:s.area,line:'QA Street',recipient:contact.name,
    phone:contact.phone,postcode:'000000'}
  const result=await a('me/addresses',201,address)
  assert.equal(result.status,'saved')
  return {a,address_ref:result.ref}
}
export function input(s,address_ref,quantity=1,more={}){
  return {area_ref:s.u.area,flow:s.flow,mode:'onsite',items:[{quantity,offer_ref:s.item.offer.ref,
    variant_ref:s.item.source.sku_ref}],address_ref,...more}
}
export async function preview(s,a,address_ref,quantity=1,more={}){
  const request=input(s,address_ref,quantity,more)
  const p=await a('orders/preview',200,request)
  emit('preview',{flow:p.flow,amount:p.totals.order_due_minor,deposit:p.totals.deposit_separate_minor,
    can_submit:p.can_submit,warnings:p.warnings,expires:p.expires_at})
  assert.equal(p.can_submit,true)
  const body={preview_ref:p.preview_ref,terms_hash:p.terms_hash,confirmation:true,address_ref,contact}
  return {body,p,key:randomUUID()}
}
export async function order(a,p){
  return a('orders',201,p.body,{key:p.key})
}
export async function pay(a,row,status=201){
  return a('orders/'+row.ref+'/payment-attempts',status,{version:row.version,method:'sandbox',return_key:'order'})
}
