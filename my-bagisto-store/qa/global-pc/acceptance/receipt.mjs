import assert from 'node:assert/strict'
import path from 'node:path'
import {save,sha,emit,out,siteTest} from './run.mjs'
import {server,webBridge,choose} from './http.mjs'
import {uuid,pc,market} from './storefront.mjs'
import {signed} from './identities.mjs'
import {review,amount} from './certificate.mjs'

export async function issue(s,{a,api,detail,device_ref,ref}){
  const prefix='entitlements/'+ref
  const stranger=await signed(api,{...s.u,email:s.u.linked})
  await stranger(prefix,404)
  await server(s.t,async via=>{
    const act=(url,body,status=201,key=uuid())=>a(prefix+'/'+url,status,body,{key,via})
    const info=()=>a(prefix,200,undefined,{via})
    const identity=q=>({version:q.version,device_ref})
    const confirm=q=>({...identity(q),confirmed:true,digest:q.digest,checked:q.disclosure.items.map(x=>x.key)})
    const ack=q=>act('risk-acknowledgments',confirm(q))
    const body=(q,risk_ack_ref)=>({...identity(q),delivery_channel:'app',asset_ref:q.asset_ref,risk_ack_ref})
    const deliver=(q,proof,status=201,key)=>act('delivery',body(q,proof.risk_ack_ref),status,key)
    const download=id=>prefix+'/downloads/'+id.download_ref
    const read=(id,code)=>a(download(id),code,undefined,{raw:true,via})
    const stale=await act('delivery',{...body(detail,uuid()),version:'old'},409)
    assert.equal(stale,'VERSION_CONFLICT')
    const missing=await act('delivery',body(detail,uuid()),409)
    assert.equal(missing,'RISK_ACK_REQUIRED')
    const first=await ack(detail)
    const channel=await act('delivery',{...body(detail,first.risk_ack_ref),delivery_channel:'unavailable'},409)
    assert.equal(channel,'DELIVERY_BLOCKED')
    assert.equal(await act('delivery',{...body(detail,first.risk_ack_ref),asset_ref:uuid()},409),'DELIVERY_BLOCKED')
    const key1=uuid()
    const expired=await deliver(detail,first,201,key1)
    const again=await deliver(detail,first,201,key1)
    assert.equal(again.delivery_ref,expired.delivery_ref)
    assert.equal(again.download_ref,expired.download_ref)
    assert.equal(review(s).pc_skill_deliveries,1)
    assert.equal(await stranger(download(expired),404),'NOT_FOUND')
    review(s,'expire')
    await read(expired,404)
    const retry=await deliver(detail,first,409,key1)
    assert.equal(retry,'DELIVERY_EXPIRED')
    const q=await info()
    assert.equal(q.last_delivery.status,'expired')
    assert.ok(q.allowed_actions.includes('acknowledge'))
    emit('expired',{before:'issued',after:q.last_delivery.status,other:404,old:stale,channel,missing,retry})
    const approval=await ack(q)
    const key=uuid()
    const issued=await deliver(q,approval,201,key)
    assert.equal(issued.status,'issued')
    assert.equal((await deliver(q,approval,201,key)).delivery_ref,issued.delivery_ref)
    assert.equal((await info()).version,issued.version)
    for(const [stage,restore] of [['source','artifact'],['mismatch','original']]){
      review(s,stage)
      try{
        const r=await a(download(issued),null,undefined,{raw:true,via})
        emit('reject-'+stage,{status:r.status,error:r.json.error?.code})
        assert.ok([403,404,409].includes(r.status))
        assert.equal(r.headers['content-disposition'],undefined)
        assert.ok(!r.text.includes(s.sample))
        assert.equal(review(s).issued.at(-1).status,'issued')
      }finally{review(s,restore)}
    }
    const served=await read(issued,200)
    assert.equal(sha(served.text),s.info.digest)
    assert.equal(served.text,s.sample)
    assert.equal(served.headers['x-content-sha256'],s.info.digest)
    assert.equal(served.headers['x-pc-market'],market)
    assert.match(served.headers['cache-control'],/no-store/)
    assert.equal(Number(served.headers['content-length']),Buffer.byteLength(s.sample))
    await read(issued,404)
    emit('served-once',{reused:404,bytes:Buffer.byteLength(served.text),sha256:sha(served.text),entitlements:review(s).skill_entitlements})
    const request={version:issued.version,device_ref,delivery_ref:issued.delivery_ref,result:'not_installed'}
    const reportKey=uuid()
    if(process.argv.includes('installer')){
      assert.equal(await stranger(prefix+'/installation-report',404,request,{via}),'NOT_FOUND')
      assert.equal(await act('installation-report',{...request,delivery_ref:uuid()},409),'STATE_CONFLICT')
      assert.equal(await act('installation-report',{...request,result:'arbitrary'},422),'VALIDATION_FAILED')
      assert.equal(review(s).pc_installation_reports,0)
      emit('report-deny',{otherCustomer:404,wrongReceipt:409,invalidResult:422,persisted:0})
    }
    const report=await act('installation-report',request,201,reportKey).catch(async failure=>{
      if(process.argv.includes('diagnose-report')&&/503 REGION_UNAVAILABLE/.test(failure.message)){
        await server(s.t,async observe=>{
          const v=await a(prefix+'/installation-report',null,request,{via:observe,key:reportKey,raw:true})
          emit('replay-report-only',{status:v.status,code:v.json.error?.code,reports:review(s).pc_installation_reports})
        },pc(s,{account:'pc_receipt',inspect:true}))
      }
      throw failure
    })
    assert.equal(report.status,'customer_reported')
    assert.equal(report.verified_on_device,false)
    assert.equal((await act('installation-report',request,201,reportKey)).ref,report.ref)
    if(process.argv.includes('installer')){
      assert.equal(await act('installation-report',request,409),'STATE_CONFLICT')
      assert.equal(await act('installation-report',{...request,result:'failed'},409,reportKey),'IDEMPOTENCY_CONFLICT')
      emit('report-guard',{status:201,replayed:201,newKey:409,changed:409})
    }
    const current=await info()
    assert.equal(current.last_delivery.customer_report,request.result)
    assert.equal(current.last_delivery.status,'served')
    const data=review(s)
    assert.equal(data.pc_skill_deliveries,2)
    assert.equal(data.pc_installation_reports,1)
    assert.equal(data.pc_skill_purchases,1)
    assert.equal(data.skill_entitlements,1)
    assert.equal(data.deploy_task,0)
    const row=data.issued.find(x=>x.ref===issued.delivery_ref)
    assert.equal(row.digest,s.info.digest)
    assert.equal(row.asset_ref,s.batch.tech.asset_ref)
    assert.equal(row.status,'served')
    assert.equal(current.asset_ref,row.asset_ref)
    assert.equal(current.ref,ref)
    assert.equal(current.skill_version,s.batch.tech.skill_version)
    save('text-file-receipt',{report,current,after:data,bytes:Buffer.byteLength(served.text),sha256:sha(served.text)})
    emit('buyer-receipt',{order:current.order_ref,status:current.last_delivery.status,customer:request.result,
      sha256:row.digest,bytes:Buffer.byteLength(served.text),version:current.skill_version,report:report.status,verified:report.verified_on_device,
      tasks:data.deploy_task,entitlements:data.skill_entitlements,reused:404})
  },pc(s,{account:'pc_receipt',inspect:process.argv.includes('inspect')}))
}
export async function login(page,base,s){
  await choose(page,base,market,'/account/login/')
  const form=page.locator('#pc-content form').filter({has:page.locator('input[name="credential"]')})
  await form.locator('[name="identifier"]').fill(s.u.email)
  await form.locator('[name="credential"]').fill(s.u.password)
  await Promise.all([page.waitForURL(base+'/account/'),form.locator('[type="submit"]').click()])
}
export async function buyerScreen(s,order){
  const pages={catalog:true,services:{skills:true,rent:true},account:true,orders:true,entitlements:true}
  const proof=await siteTest(ws=>server(s.t,api=>webBridge({intl:api},pages,async(page,base)=>{
    try{
      await login(page,base,s)
      await page.goto(base+'/account/assets/?kind=entitlements',{waitUntil:'domcontentloaded'})
      const pane=page.locator('details.pc-stack').filter({hasText:'授权与人工安装'}).first()
      await pane.locator('summary').first().click()
      await pane.getByText(/最近交付记录.*served/).first().waitFor()
      await pane.getByText(/客户自报.*not_installed/).last().waitFor()
      const history=pane.locator('details').filter({hasText:'购买与交付记录'}).first()
      await history.locator('summary').click()
      const route='/account/orders/'+order.ref+'/'
      await history.locator('a[href="'+route+'"]').waitFor()
      await page.screenshot({path:path.join(out,'license-receipt.jpg'),quality:85,type:'jpeg',fullPage:true})
      await history.locator('a[href="'+route+'"]').click()
      await page.waitForURL(base+route)
      await page.locator('#pc-content').getByText(/USD/).first().waitFor()
      const display='USD '+(amount/100).toFixed(2)
      await page.locator('#pc-content strong').filter({hasText:display}).first().waitFor()
      emit('buyer-visible-total',{display})
      await page.screenshot({path:path.join(out,'license-order.jpg'),quality:85,type:'jpeg',fullPage:true})
    }catch(e){
      await page.screenshot({path:path.join(out,'license-screen-failure.jpg'),quality:80,type:'jpeg'})
      throw e
    }
  },fn=>fn(ws)),pc(s,{origin:ws.base})))
  save('buyer-browser',proof)
}
