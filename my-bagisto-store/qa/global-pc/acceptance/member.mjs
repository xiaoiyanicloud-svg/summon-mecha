import assert from 'node:assert/strict'
import {randomUUID as uuid} from 'node:crypto'
import {run,qa,legacy,deploy,registration,emit,save,sha,safeError} from './run.mjs'
import {server,fixture,primary} from './http.mjs'
import {signed,initialize,policy} from './identities.mjs'
import {screen} from './member-screen.mjs'
import {markets} from './address-race.mjs'
import {flags as publicFlags,visible} from './visible-catalog.mjs'

const {withHttp}=await qa('backend')
const {prepareLegacy}=await qa('profile')
const email='case01@example.invalid'
const modules=['pc.identity','pc.assets','pc.orders']
const probe=(t,stage='read')=>fixture(t,'member',stage)
const flags=t=>({...publicFlags(t),PC_ASSET_WRITE_MARKETS:primary(t),PC_ASSET_MARKETS:primary(t),
  PC_ACCOUNT_POLICY:policy(t,{email_password:true,postcode:'six_digits'})})
const credentials=(t,password)=>({email,password,t})
const profile=t=>({account:'pc_member',flags:flags(t)})
const number=x=>Number(x)
const count=a=>a.filter(x=>!!x.default).length
const example={first_name:'合成',last_name:'甲',address:['手机临时地址'],city:'City2',country:'ZZ',state:'S',postcode:'000000',phone:'10000000001',default_address:true}
const baseAddress=(area_ref,line)=>({recipient:'合成乙',country:'ZZ',subdivision:'S',city:'City2',postcode:'000000',phone:'10000000002',area_ref,line})
async function phone(origin,old){
  let token=''
  async function send(route,data,method=data?'POST':'GET'){
    const r=await fetch(origin+'/api/'+route,{method,headers:{Accept:'application/json','Content-Type':'application/json',
      'X-Guest-Key':old.guest,...token?{Authorization:'Bearer '+token}:{}},body:data?JSON.stringify(data):undefined,
      redirect:'manual',signal:AbortSignal.timeout(22000)})
    if(!r.ok){
      const err=await r.json().catch(()=>({}))
      emit('legacy-denied',{route,code:r.status,fields:Object.keys(err.errors||{})})
      throw Error('legacy '+method+' '+route+' '+r.status)
    }
    return r.json()
  }
  const auth=await send('customer/login',{email,password:old.password})
  token=auth.data?.token
  assert.ok(token)
  const call=async(route,data,method)=>(await send('customer/'+route,data,method)).data
  const initial=await call('addresses')
  assert.equal(initial.length,0)
  await call('addresses',example)
  const before=await call('addresses')
  assert.equal(before.length,1)
  assert.equal(number(before[0].default_address),1)
  const order={product_id:old.product,type:'buy',qty:1,name:'合成甲',city:'合成城市',address:'下单时快照',phone:'10000000001',submission_key:uuid()}
  assert.equal((await send('tob-order/preview',order)).data.grand_total,125)
  const no=(await send('tob-order',order)).order_id
  assert.ok(no)
  const details=async()=>call('orders/'+no)
  const customer=await details()
  const read=async()=>({
    addresses:await call('addresses'),
    products:await call('wishlist'),
    events:await call('favorites?type=event'),
    content:await call('favorites?type=content')
  })
  const start=await read()
  assert.ok([start.products,start.events,start.content].every(Array.isArray))
  emit('legacy-order-address',{id:old.customer,orders:[no],guest:old.guestOrder,addresses:start.addresses.length,saved:start.products.length,
    event:start.events.length,content:start.content.length,fields:Object.keys(customer),amount:customer.grand_total})
  return {read,start,call,details,customer,no}
}

async function assets(a){
  const me=await a('me')
  const entries={}
  for(const name of ['favorites','entitlements','devices','after_sales','addresses','orders']){
    const route=['addresses','orders'].includes(name)?name==='addresses'?'me/addresses':'orders':'me/assets?kind='+name
    const list=await a(route)
    assert.ok(Array.isArray(list.items),name)
    assert.equal(list.items.length,me.asset_counts[name],name)
    entries[name]=list.items
  }
  return {me,...entries}
}
function addressShape(list){return list.map(x=>({ref:x.ref,default:x.default,line:sha(x.line).slice(0,16)}))}
async function exercise(cn,api,mobile,entry,user,errors){
  const a=await signed(api,user)
  const begin=await assets(a)
  const start=probe(cn)
  assert.equal(begin.addresses.length,1)
  assert.equal(begin.addresses[0].default,true)
  assert.equal(begin.addresses[0].line,example.address[0])
  assert.equal(begin.orders.length,1)
  assert.equal(begin.orders[0].totals.grand_total.amount_minor,'12500')
  const detail=await a('orders/'+begin.orders[0].ref)
  assert.equal(detail.totals.grand_total.currency,'CNY')
  assert.deepEqual(start.orders.map(x=>number(x.is_guest)),[1,0])
  assert.equal(start.orders[1].id,mobile.no)
  emit('pc-legacy-record',{localId:start.id,counts:begin.me.asset_counts,order:detail.ref,minor:detail.totals.grand_total.amount_minor,
    original:addressShape(begin.addresses),guestVisible:false})
  const check=async(name,work)=>{
    try{await work();emit('verified-'+name,true)}
    catch(err){errors.push(err);emit('failed-'+name,safeError(err))}
  }
  await check('wishlist',async()=>{
    const key=uuid()
    const add=(k)=>a('me/favorites',200,{public_id:entry.product_ref},{key:k})
    const result=await add(key)
    assert.equal(result.status,'saved')
    assert.equal((await add(key)).ref,result.ref)
    assert.equal((await add(uuid())).ref,result.ref)
    const saved=await assets(a)
    assert.equal(saved.favorites.length,1)
    assert.deepEqual(saved.favorites,(await a('me/assets?kind=favorites')).items)
    assert.deepEqual(probe(cn).saved,[501])
    const phone=await mobile.read()
    assert.equal(phone.products.length,1)
    assert.deepEqual(phone.events,mobile.start.events)
    assert.deepEqual(phone.content,mobile.start.content)
    emit('shared-wishlist',{pc:saved.favorites.length,phone:phone.products.length,otherTypes:[phone.events.length,phone.content.length],id:501})
  })
  const view=async()=>(await a('me/addresses')).items
  const base=baseAddress(start.area,'PC 添加的默认地址')
  await check('rejected-addresses',async()=>{
    const previous=probe(cn)
    const attempts=[{area_ref:'wrong'},{area_ref:uuid()},{city:'unpublished'},{country:'XX'},{default:null},{default:'true'},{extra:1}]
    for(const failure of attempts)await a('me/addresses',422,{...base,...failure})
    assert.deepEqual(probe(cn),previous)
    emit('market-addresses',{uuidVersion:start.area[14],refused:attempts.length,writes:0})
  })
  await check('address-plain',async()=>{
    const add={...base,line:'普通地址'}
    const p=await a('me/addresses',201,add)
    assert.ok(p.ref&&p.version)
    const list=await view()
    assert.equal(count(list),1)
    assert.equal(list.find(x=>x.default).line,example.address[0])
    const edit=await a('me/addresses/'+p.ref,200,{...add,version:p.version,line:'PC 已编辑'},{method:'PUT'})
    assert.equal(edit.ref,p.ref)
    assert.equal((await view()).find(x=>x.ref===p.ref).line,'PC 已编辑')
    assert.equal(count(await view()),1)
  })
  await check('default-and-rollback',async()=>{
    const request={...base,default:true}
    const before=probe(cn)
    const baseline=await view()
    const key=uuid()
    const original=await server(cn,async via=>a('me/addresses',null,request,{via,key,raw:true}),{...profile(cn),account:'pc_addressfail'})
    emit('address-fault',{code:original.status,reason:original.json.error?.code,unchanged:JSON.stringify(before)===JSON.stringify(probe(cn)),scope:addressShape(await view())})
    assert.deepEqual(probe(cn),before)
    const saved=await a('me/addresses',201,request,{key})
    assert.equal(original.status,503)
    assert.equal((await a('me/addresses',201,request,{key})).ref,saved.ref)
    const list=await view()
    assert.equal(count(list),1)
    assert.equal(list.length,baseline.length+1)
    assert.equal(list.find(x=>x.default).ref,saved.ref)
    const current=(await mobile.read()).addresses
    assert.deepEqual(current.filter(x=>number(x.default_address)).map(x=>x.address[0]),[request.line])
    const old=baseline.find(x=>x.default)
    const prior=probe(cn)
    const url='me/addresses/'+old.ref
    const next={...request,line:'现在由 PC 设为默认',version:old.version}
    assert.equal(await a(url,409,next,{method:'PUT'}),'STATE_CONFLICT')
    await a(url,422,{...next,default:'true'},{method:'PUT'})
    assert.deepEqual(probe(cn),prior)
    const updated=await a(url,200,{...next,version:list.find(x=>x.ref===old.ref).version},{method:'PUT'})
    assert.equal(updated.ref,old.ref)
    const again=await view()
    assert.equal(count(again),1)
    assert.equal(again.find(x=>x.default).ref,old.ref)
    const phoneId=current.find(x=>x.address[0]===request.line).id
    await mobile.call('addresses/edit/'+phoneId,{...example,address:['手机重新选择默认']},'PUT')
    const fromPhone=await view()
    assert.equal(count(fromPhone),1)
    assert.equal(fromPhone.find(x=>x.default).line,'手机重新选择默认')
    emit('address-changes',{before:addressShape(baseline),after:addressShape(list),update:addressShape(again),mobile:addressShape(fromPhone)})
  })
  const last=probe(cn)
  save('customer-snapshots',{before:start,after:last})
  assert.deepEqual(last.ships,start.ships)
  assert.deepEqual(last.orders,start.orders)
  assert.deepEqual(await a('orders/'+detail.ref),detail)
  const exit=await a('auth/logout',200,{})
  assert.equal(exit.session_state,'anonymous')
  await a('me',401)
  const after=await mobile.details()
  assert.deepEqual(after.shipping_address,mobile.customer.shipping_address)
  assert.equal(after.id,mobile.customer.id)
  assert.equal(after.grand_total,mobile.customer.grand_total)
  emit('logout-independent',{pc:401,phone:200,orderUnchanged:true,shippingUnchanged:true})
}
await run(async(cn,intl)=>{
  const old=prepareLegacy(cn)
  const before=await legacy(cn,old)
  const errors=[]
  const user=credentials(cn,old.password)
  await withHttp(cn,async origin=>{
    const mobile=await phone(origin,old)
    const product=await visible(cn,old)
    deploy(cn,{...registration(cn).pin,modules})
    const setup=probe(cn,'init')
    assert.ok(setup.area)
    await server(cn,api=>exercise(cn,api,mobile,product,user,errors),profile(cn))
    try{await screen(cn,profile(cn),user,mobile)}
    catch(err){errors.push(err);emit('failed-pc-address-ui',safeError(err))}
  })
  const pw=uuid()
  initialize(intl,['pc.identity','pc.assets'])
  fixture(intl,'account','seed',{email,linked:'member-linked@example.invalid',placeholder:'synthetic-member@wechat.local',area:uuid(),password:pw})
  const overseas=probe(intl,'init')
  await server(intl,async api=>{
    const a=await signed(api,credentials(intl,pw),'ja')
    const other=await assets(a)
    assert.ok(Object.values(other.me.asset_counts).every(n=>n===0))
    emit('foreign-customer',{sameEmail:true,localId:overseas.id,counts:other.me.asset_counts})
  },profile(intl))
  if(process.argv.includes('race'))await markets(intl,credentials(intl,pw),overseas,baseAddress)
  assert.deepEqual(await legacy(cn,old),before)
  if(errors.length)throw errors[0]
})
