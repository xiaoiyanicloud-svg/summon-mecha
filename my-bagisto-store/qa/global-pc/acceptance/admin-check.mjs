import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {randomUUID} from 'node:crypto'
import {emit,save,run,out,sha,legacy,qa,deploy,registration,safeError} from './run.mjs'
import {fixture,diagnosis} from './http.mjs'
import {initialize} from './identities.mjs'
const {withHttp}=await qa('backend')
const {prepareLegacy}=await qa('profile')
const {browserSession}=await qa('browser')
const {staffProfile,signIn}=await qa('admin-tools')
const counters=(t,mode='read')=>fixture(t,'admin',mode)
const foreign=/QA-INTL-ONLY|foreign-only|8,?794\.55|QA Foreign/i
const sample='QA-DOMESTIC-'+randomUUID().slice(0,9)
const results=[],failures=[]
async function step(name,work){
  try{await work();results.push([name,true]);emit('checked',name)}
  catch(error){const e=safeError(error);failures.push(error);results.push([name,false,e]);emit('failed-'+name,e)}
}
async function shopper(origin,old){
  const url=origin+'/api/'
  let bearer=''
  async function send(route,payload,status=200){
    const r=await fetch(url+route,{method:payload===undefined?'GET':'POST',headers:{
      'X-Guest-Key':old.guest,'Content-Type':'application/json',Accept:'application/json',
      ...(bearer?{Authorization:'Bearer '+bearer}:{})},body:payload===undefined?undefined:JSON.stringify(payload),
      redirect:'manual',signal:AbortSignal.timeout(24000)})
    assert.equal(r.status,status,route+' '+r.status)
    return r.json()
  }
  const login=await send('customer/login',{email:'case01@example.invalid',password:old.password})
  assert.ok(login.data?.token)
  bearer=login.data.token
  const create=async n=>{
    const data={product_id:old.product,type:'buy',qty:1,name:'合成甲',phone:'10000000001',city:'合成城市',
      address:'本地合成地址',submission_key:sample+'-'+n}
    assert.equal((await send('tob-order/preview',data)).data.grand_total,125)
    const id=(await send('tob-order',data)).order_id
    assert.ok(id>0)
    assert.equal((await send('tob-order',data)).order_id,id)
    return id
  }
  const ship=await create(1)
  const cancel=await create(2)
  assert.notEqual(ship,cancel)
  const started=(await send('payment/orders/'+ship,{})).data
  assert.ok(started?.params?.mock===true&&started.out_trade_no)
  for(let i=0;i<2;i++)await send('callback/payment',{out_trade_no:started.out_trade_no,mock_paid:1,amount:125})
  const read=async id=>(await send('customer/orders/'+id)).data
  const paid=await read(ship)
  emit('mobile-buyer',{ship,cancel,amount:125,mock:true,duplicate:true,order:paid.status,hasShipping:!!paid.shipping_address})
  return {read,ship,cancel}
}
async function desk(cn,old,origin,actor,label,work){
  const base=origin+'/'+old.prefix
  const navigation=[],urls=[]
  const result=await browserSession({allowed:[origin],width:1440,height:960},async(page,_,context)=>{
    await signIn(page,base,actor,old.password)
    const snap=async name=>{
      const content=await page.locator('body').innerText()
      assert.ok(!foreign.test(content),'foreign page')
      await page.screenshot({path:path.join(out,label+'-'+name+'.jpg'),type:'jpeg',quality:80,animations:'disabled'})
      return content
    }
    const visit=async suffix=>{
      const res=await page.goto(base+'/'+suffix,{waitUntil:'networkidle',timeout:45000})
      navigation.push([suffix,res.status()])
      assert.equal(res.status(),200,suffix+' '+res.status())
      assert.equal(new URL(page.url()).pathname,new URL(base+'/'+suffix).pathname)
    }
    const call=async(suffix,method='GET',data,as=[200],options={})=>{
      const token=await page.locator('meta[name="csrf-token"]').first().getAttribute('content')
      const response=await context.request.fetch(base+'/'+suffix,{method,headers:{
        'X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':token,Origin:origin,Referer:page.url(),Accept:'application/json'},
        data,maxRedirects:0,timeout:30000,...options})
      const code=response.status()
      urls.push([method,suffix,code])
      const str=await response.text()
      assert.ok(as.includes(code),method+' '+suffix+' HTTP '+code)
      assert.ok(!foreign.test(str),'foreign API')
      const h=response.headers()
      const json=h['content-type']?.includes('json')?JSON.parse(str):null
      await response.dispose()
      return {code,json,h,str}
    }
    const get=async url=>(await call(url)).json
    try{
      assert.equal(await page.locator('[data-admin-regions]').count(),0)
      const menu=await page.evaluate(()=>Array.from(document.querySelectorAll('a[href]')).map(el=>new URL(el.href,location.href).pathname).filter(u=>u.startsWith('/'+location.pathname.split('/')[1]+'/')).sort())
      await snap('home')
      emit('admin-home',{label,actor,menu:menu.length,sha:sha(JSON.stringify(menu))})
      await work({call,get,snap,visit,page,menu})
    }finally{
      save(label+'-http',{navigation,urls})
    }
  })
  assert.deepEqual(result.errors,[])
  emit('admin-browser',{label,submitted:urls.length,pages:navigation.length,blocked:result.blocked,errors:result.errors})
}

async function reports({visit,snap,get,call},before){
  await visit('reporting/sales')
  await snap('reports')
  const date=offset=>new Date(Date.now()+86400000*offset).toISOString().slice(0,10)
  const q='?type=total-orders&start='+date(-2)+'&end='+date(2)+'&period=day'
  const {statistics}=await get('reporting/sales/stats'+q)
  const tab=(await get('reporting/sales/view/stats'+q)).statistics
  const file=await call('reporting/sales/export'+q+'&format=csv')
  assert.match(file.h['content-disposition']??'',/attachment/i)
  const content=file.str.replace(/^\uFEFF/,'').trim().split(/\r?\n/)
  const records=tab.records.map(row=>Number(row.count))
  const csv=content.slice(1).map(line=>Number(line.split(',').at(-1).replace(/"/g,'')))
  const real=before.orders.filter(v=>v.created_at&&v.created_at.slice(0,10)>=date(-2)&&v.created_at.slice(0,10)<=date(2)).length
  save('report',{statistics,tab,real,csv,sha256:sha(file.str)})
  assert.deepEqual(records,csv)
  assert.equal(records.reduce((n,x)=>n+x,0),real)
  assert.ok(real>=2)
  fs.writeFileSync(path.join(out,'cn-total-orders.csv'),file.str,{flag:'wx'})
  emit('CN-stats',{total:real,records,csv})
}

async function conduct(cn,intl,old,origin,phone,app,marker){
  const {call,get,visit,snap,page}=app
  const {cancel,ship,read}=phone
  const formed=counters(cn)
  save('created',formed)
  assert.equal(formed.orders.length,3)
  assert.equal(formed.payments.length,1)
  const stock=formed.stock[0],source=stock.inventory_source_id
  assert.equal(stock.qty,8)
  assert.equal(formed.reserved[0].qty,2)
  const line=id=>formed.lines.find(item=>item.order_id===id).id
  const number=formed.orders.find(r=>r.id===ship).increment_id
  await step('customer-order-search',async()=>{
    await visit('customers')
    const customers=await get('customers?pagination[page]=1&pagination[per_page]=10')
    assert.equal(customers.records.length,1)
    const known=await get('customers/search?query=case01')
    assert.equal(known.data.length,1)
    assert.equal(known.data[0].email,'case01@example.invalid')
    assert.equal((await get('customers/search?query=foreign-only')).data.length,0)
    await snap('customers')
    await visit('customers/view/'+known.data[0].id)
    await snap('customer-detail')
    await visit('sales/orders')
    const grid=await get('sales/orders?pagination[page]=1&pagination[per_page]=10')
    assert.equal(grid.records.length,3)
    assert.equal((await get('sales/orders/search?query=QA-INTL-ONLY')).data.length,0)
    const byNo=await get('sales/orders/search?query='+encodeURIComponent(number))
    assert.ok(byNo.data.some(r=>r.id===ship))
    assert.equal((await get('sales/orders/search?query=case01')).data.length,2)
    await snap('orders')
    save('search',{domesticCustomers:customers.records.length,domesticGrid:grid.records.length,
      domesticPhoneOrders:2,byNo:byNo.data.map(x=>x.id),intlOrders:0,intlCustomers:0})
  })
  await step('stock-edit',async()=>{
    await visit('catalog/products/edit/'+old.product)
    await snap('product-before')
    const route='catalog/products/edit/'+old.product+'/inventories'
    await call(route,'PUT',{inventories:{[source]:-1}},[422])
    assert.deepEqual(counters(cn).stock,formed.stock)
    const changed=await call(route,'PUT',{inventories:{[source]:9}})
    assert.equal(Number(changed.json.updatedTotal),9)
    const actual=counters(cn).stock
    assert.equal(actual[0].qty,9)
    await visit('catalog/products/edit/'+old.product)
    await snap('product-after')
    await call(route,'PUT',{inventories:{[source]:8}})
    assert.deepEqual(counters(cn).stock,formed.stock)
    emit('stock-editor',{initial:8,negative:422,updated:9,restored:8})
  })
  await step('report-and-export',()=>reports(app,formed))
  await step('cancel',async()=>{
    await visit('sales/orders/view/'+cancel)
    await snap('before-cancel')
    const cancelUrl='sales/orders/cancel/'+cancel
    await call(cancelUrl,'POST',{},[302])
    const after=counters(cn)
    save('after-cancel',after)
    assert.equal(after.orders.find(r=>r.id===cancel).status,'canceled')
    assert.equal(after.reserved[0].qty,1)
    assert.equal(after.stock[0].qty,8)
    await call(cancelUrl,'POST',{},[302])
    assert.deepEqual(counters(cn).reserved,after.reserved)
    await visit('sales/orders/view/'+cancel)
    await snap('canceled')
    assert.equal((await read(cancel)).status,'canceled')
    emit('cancel-visible',{id:cancel,reserved:1,status:'canceled',repeatDelta:0})
  })
  await step('shipment',async()=>{
    await visit('sales/orders/view/'+ship)
    await snap('before-shipment')
    const url='sales/shipments/create/'+ship
    const details=(id,n)=>({shipment:{carrier_title:'QA-local',track_number:sample,source,
      items:{[line(id)]:{[source]:n}}}})
    const untouched=counters(cn)
    for(const [id,n] of [[cancel,1],[ship,2]]){
      await call(url,'POST',details(id,n),[302,422])
      assert.deepEqual(counters(cn),untouched)
    }
    await call(url,'POST',details(ship,1),[302])
    const sent=counters(cn)
    save('shipped',sent)
    assert.equal(sent.shipments.length,1)
    assert.equal(sent.shipments[0].order_id,ship)
    assert.ok(sent.shipments[0].order_address_id>0)
    assert.equal(sent.shipments[0].track_number,sample)
    assert.equal(sent.stock[0].qty,7)
    assert.equal(sent.reserved[0].qty,0)
    assert.equal(sent.shipping.length,1)
    assert.equal(Number(sent.shipping[0].qty),1)
    await call(url,'POST',details(ship,1),[302,422])
    assert.deepEqual(counters(cn),sent)
    await visit('sales/orders/view/'+ship)
    await snap('shipped')
    await visit('sales/shipments')
    await snap('shipments')
    const visible=await read(ship)
    assert.equal(visible.status,sent.orders.find(r=>r.id===ship).status)
    emit('shipment-visible',{id:ship,buyer:visible.status,inventory:7,reserved:0,shipped:1,repeatDelta:0,
      buyerTracking:JSON.stringify(visible).includes(sample),shippingAddress:!!visible.shipping_address})
  })
  await step('notifications',async()=>{
    await visit('notifications')
    await snap('notifications')
    const response=await get('get-notifications')
    const current=counters(cn)
    assert.ok(current.notices.length>=2)
    assert.ok(current.notices.every(item=>[ship,cancel].includes(item.order_id)))
    assert.equal(response.order_unread,current.notices.filter(item=>!item.viewed).length)
    await call('read-all-notifications','POST',{},[200])
    assert.equal((await get('get-notifications')).order_unread,0)
    const seen=counters(cn)
    assert.ok(seen.notices.every(item=>item.viewed===1))
    save('read-notices',{before:current.notices,after:seen.notices})
  })
  assert.deepEqual(counters(intl),marker)
  emit('intl-side-effects',{customerChanges:0,sentinelOrderChanged:false,notifications:0,shipments:0})
}

await run(async(cn,intl)=>{
  const old=prepareLegacy(cn)
  initialize(intl,['admin.access','admin.transfers'])
  const marker=counters(intl,'counterexample')
  save('international-sentinel',marker)
  const initial=await legacy(cn,old)
  const menus={}
  const inspect=async(origin,actor,stage,work)=>{
    const label=stage+'-'+actor
    await desk(cn,old,origin,actor,label,async app=>{
      if(stage==='legacy')menus[actor]=app.menu
      else await step('menu-'+actor,async()=>assert.deepEqual(app.menu,menus[actor]))
      if(actor==='ordinary'){
        for(const path of ['sales/orders','catalog/products','customers','reporting/sales'])
          await app.call(path,'GET',undefined,[401,403])
      }
      if(work)await work(app)
    })
  }
  await withHttp(cn,async origin=>{
    for(const actor of ['ordinary','all'])await step('legacy-'+actor,()=>inspect(origin,actor,'legacy'))
  })
  deploy(cn,registration(cn).pin)
  deploy(cn,{...registration(cn).pin,modules:['admin.access','admin.transfers']})
  try{
    await withHttp(cn,async origin=>{
      const phone=await shopper(origin,old)
      await step('ordinary',()=>inspect(origin,'ordinary','enabled'))
      await step('privileged',()=>inspect(origin,'all','enabled',app=>conduct(cn,intl,old,origin,phone,app,marker)))
    },staffProfile(cn))
  }finally{
    save('permissions-and-actions',{menus,results})
    save('final-cn',counters(cn))
    assert.deepEqual(counters(intl),marker)
    if(failures.length)emit('logs',diagnosis(cn))
  }
  const off=await legacy(cn,old)
  assert.deepEqual(off,initial)
  emit('rollback',off)
  if(failures.length)throw new AggregateError(failures,'admin coverage see individual assertions')
  emit('T03.2',{actions:results.map(x=>x[0]),all:true,crossRegionChanges:0})
})
