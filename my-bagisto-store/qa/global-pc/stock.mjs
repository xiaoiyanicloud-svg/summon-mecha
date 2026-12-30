import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import {setTimeout as delay} from 'node:timers/promises'
import {withLab,takeOffline} from './lab.mjs'
import {preparePair} from './pair.mjs'
import {prepareLegacy} from './profile.mjs'
import {legacy} from './regional.mjs'
import {actors} from './catalog-tools.mjs'
import {asOperator,bootstrap,command,headers,marketState,record,runMarket,withOperators} from './market-tools.mjs'
import {bind} from './price-tools.mjs'
import {checkStock,resources} from './stock-tools.mjs'

const [source,output,...manifest]=process.argv.slice(2)
const dir=fs.mkdtempSync(path.join(fs.realpathSync(output),'stock-'))
console.log('evidence',path.basename(dir))
const users=actors(),report={cn:{},intl:{},browser:[],legacy:{},denied:[]}
const run=(t,old,work,pause=true)=>runMarket(t,old,work,true,resources(t,pause))
const deny=async(value,expected)=>{
  assert.equal(await value,expected)
  report.denied.push(expected)
}
const wait=page=>page.waitForFunction(()=>document.querySelector('dialog.sm-listings[open] [data-listing-market]')?.disabled===false)
async function openDesk(page,create=false) {
  const menu=page.locator('[data-admin-regions]:not([open]) > summary')
  if(await menu.count())await menu.click()
  await page.locator('[data-listing-open]:visible').first().click()
  const pane=page.locator('dialog.sm-listings[open]')
  await pane.waitFor()
  await wait(page)
  if(create) {
    await pane.locator('[data-listing-new]').click()
    await wait(page)
  }
  await pane.locator('[data-listing-list] button').first().click()
  await wait(page)
  assert.equal(await pane.locator('[data-listing-message][data-error]').count(),0,await pane.innerText())
  return pane
}
async function shot(page,slug,width) {
  await page.setViewportSize({width,height:900})
  await page.evaluate(()=>document.fonts.ready)
  const stats=await page.locator('dialog.sm-listings[open]').evaluate(e=>({
    overflow:[e,...e.querySelectorAll('.pd-directory,.pd-sheet,.pd-heading,.pd-card')].some(x=>x.scrollWidth>x.clientWidth+2),
    top:Math.floor(e.getBoundingClientRect().top),width:e.clientWidth,
    missing:/admin::|undefined|\[object Object\]/.test(e.innerText),
    heading:e.querySelector('strong').innerText,
    blocked:e.querySelectorAll('.pd-warn').length
  }))
  assert.ok(!stats.overflow && !stats.missing && stats.top>=0 && stats.width<=width,JSON.stringify(stats))
  await page.screenshot({path:path.join(dir,slug+'.jpg'),type:'jpeg',quality:88})
  report.browser.push({slug,width,...stats})
}
async function clickWrite(page,button,method,status) {
  page.once('dialog',dialog=>dialog.accept())
  const [res]=await Promise.all([
    page.waitForResponse(r=>r.request().method()===method&&/\/regional\/v1\/(?:resources|listings|offers)/.test(r.url())),
    button.click()
  ])
  const value=await res.json().catch(()=>null)
  assert.equal(res.status(),status,'UI '+JSON.stringify(value?.error))
  await page.waitForFunction(()=>!document.querySelector('dialog.sm-listings[open] [data-listing-market]')?.disabled)
  assert.equal(await page.locator('[data-listing-message][data-error]').count(),0)
  return value.data
}



const preview=(t,x,units=1,on=true)=>checkStock(t,{stock:{market:x.market,ref:x.ref,units}},on).stock
const state=t=>marketState(t,'stock-proof')
const change=(t,scenario)=>marketState(t,'stock-change',{scenario})
const pathFor=ref=>'resources/'+ref+'/pause'
const stop=(version,until=null)=>({version,reason:'QA reconcile stock',until})
const save=()=>fs.writeFileSync(path.join(dir,'progress.json'),JSON.stringify(report,null,2)+'\n')

async function inspect(t,old) {
  const cn=t.region==='cn',log=report[t.region]
  const sample=bootstrap(t,old.password,users,{modules:['market.resources'],approver:['resource.read','resource.pause']})
  marketState(t,'stock-seed')
  console.log(t.region,'seeded')
  let x,alias
  await run(t,old,base=>withOperators(t,base,old,async cached=>{
    x=await bind(t,base,cached,users,sample)
    alias=record(t,command(t,users.localuser,'source',{...x.source,source_ref:randomUUID(),sku_ref:randomUUID(),evidence_ref:randomUUID()}))
    log.before=state(t)
    log.aliasedMarket=preview(t,x)
    assert.equal(log.aliasedMarket.reason,'shared')
    assert.equal(log.aliasedMarket.available,undefined)
    marketState(t,'stock-separate')
    log.initial=preview(t,x)
    const path=cn?'merchant_product_skus':'product_ordered_inventories'
    assert.equal(log.initial.path,path,JSON.stringify(log.initial))
    assert.equal(log.initial.status,'available')
    assert.equal(log.initial.available,cn?5:7)
    assert.equal(log.initial.reserved,1)
    assert.equal(log.initial.version,0)
    assert.deepEqual(state(t),log.before)
    await deny(preview(t,x,1,false),'FEATURE_DISABLED')
    if(!cn)await deny(preview(t,{...x,market:'test-b'}),'NOT_FOUND')
    const route=pathFor(x.source.source_ref)
    await asOperator(t,base,cached,'localuser',async({post,read})=>{
      assert.equal((await read('offers')).items[0].stock,undefined)
      await deny(read('resources',403),'ACTION_DENIED')
      await deny(post(route,stop(0),403),'ACTION_DENIED')
    })
    await asOperator(t,base,cached,'approver',async({page,h,post,read})=>{
      const stocks=await read('resources?limit=1')
      assert.deepEqual(stocks.items[0].stock,log.initial)
      assert.equal(stocks.items[0].review_count,cn?0:null)
      const after=await read('resources?limit=1&cursor='+encodeURIComponent(stocks.next_cursor))
      assert.equal(after.items[0].ref,alias.ref)
      assert.equal(after.next_cursor,null)
      assert.deepEqual((await read('offers')).items[0].stock,log.initial)
      await deny(read('resources?market=other',400),'INVALID_REQUEST')
      await deny(read('resources',403,{'X-Admin-Scope':'0'.repeat(64)}),'ACTION_DENIED')
      if(!cn)await deny(read('resources',403,{'X-Admin-Market':'test-b'}),'ACTION_DENIED')
      await deny(post(pathFor(randomUUID()),stop(0),404),'NOT_FOUND')
      await deny(post(route,stop(4),409),'VERSION_CONFLICT')
      await deny(post(route,{...stop(0),reason:''},422),'VALIDATION_FAILED')
      await deny(post(route,{...stop(0),sku_id:501},422),'VALIDATION_FAILED')
      await deny(post(route,stop(0,'2010-01-01T00:00:00Z'),422),'VALIDATION_FAILED')
      const csrf=await page.context().request.post(base+'/regional/v1/'+route,{data:stop(0),maxRedirects:0,
        headers:{...headers(h),Origin:new URL(base).origin,Accept:'application/json'}})
      log.csrf=csrf.status()
      assert.equal(log.csrf,419)
      assert.deepEqual(marketState(t,'stock-pauses'),{pauses:[],audits:0})
    })
  }))
  console.log(t.region,'read and authorization')
  change(t,'short')
  log.short=preview(t,x,2)
  assert.equal(log.short.status,'insufficient')
  assert.equal(log.short.available,1)
  change(t,'conflict')
  log.conflict=preview(t,x)
  assert.equal(log.conflict.status,'unverified')
  assert.equal(log.conflict.available,undefined)
  change(t,'normal')
  change(t,'shared')
  log.shared=preview(t,x)
  assert.equal(log.shared.status,'unverified')
  assert.equal(log.shared.available,undefined)
  change(t,'solo')
  assert.deepEqual(preview(t,x),log.initial)
  assert.deepEqual(state(t),log.before)
  console.log(t.region,'reconciled')
  const ref=x.source.source_ref,route=pathFor(ref)
  await run(t,old,base=>asOperator(t,base,old,'approver',async ({page,post,read})=>{
    const pane=await openDesk(page)
    const card=pane.locator('[data-stock=available]')
    await card.locator('summary').click()
    await card.locator('[data-stock-reason]').fill('QA contract and reservation review')
    await card.locator('[data-submit=pause]').scrollIntoViewIfNeeded()
    await shot(page,t.region+'-available',cn?1440:1024)
    if(cn) {
      log.ack=await clickWrite(page,card.locator('[data-submit=pause]'),'POST',200)
      assert.equal(log.ack.version,1)
      assert.equal(log.ack.review_count,0)
      assert.equal(await pane.locator('[data-submit=pause]').count(),0)
      await pane.locator('[data-stock=paused]').scrollIntoViewIfNeeded()
      await shot(page,t.region+'-paused',1440)
    } else {
      await card.locator('[data-stock-reason]').fill('')
      await card.locator('summary').click()
      const key={'Idempotency-Key':randomUUID()}
      const until=new Date(Date.now()+8500).toISOString().split('.')[0]+'Z'
      const data=stop(0,until)
      const timed=await post(route,data,200,key)
      assert.equal(timed.version,1)
      assert.equal(timed.until,until)
      assert.equal(timed.review_count,null)
      log.timed=timed
      assert.equal(preview(t,x).status,'paused')
      assert.deepEqual((await read('resources')).items.map(r=>r.paused),[true,true])
      await deny(post(route,{...data,reason:'QA changed'},409,key),'IDEMPOTENCY_CONFLICT')
      await deny(post(route,stop(1),409),'STATE_CONFLICT')
      await delay(Math.max(Date.parse(until)-Date.now()+200,1))
      assert.deepEqual(await post(route,data,200,key),{...timed,replayed:true})
      assert.deepEqual(preview(t,x),{...log.initial,version:1})
      await run(t,old,async another=>{
        const body=stop(1)
        const race=async url=>asOperator(t,url,old,'approver',async({page,h})=>{
          if(++count===2)release()
          await Promise.race([gate,new Promise((_,reject)=>{setTimeout(()=>reject(new Error('second actor missing')),30000).unref()})])
          const result=await page.evaluate(async ({url,body,header})=>{
            const csrf=document.querySelector('input[name=_token]').value
            const response=await fetch(url,{method:'POST',headers:{...header,'Content-Type':'application/json',
              'X-CSRF-TOKEN':csrf,Accept:'application/json'},body:JSON.stringify(body)})
            const json=await response.json()
            return {status:response.status,result:json.data||json.error.code}
          },{url:url+'/regional/v1/'+pathFor(url===base?ref:alias.ref),body,header:headers(h)})
          log.race.push(result)
        })
        let count=0,release
        const gate=new Promise(resolve=>{release=resolve})
        log.race=[]
        await Promise.all([race(base),race(another)])
        log.race.sort((a,b)=>a.status-b.status)
        assert.deepEqual(log.race.map(r=>r.status),[200,409])
        assert.equal(log.race[1].result,'VERSION_CONFLICT')
        assert.equal(log.race[0].result.version,2)
      })
      page.once('dialog',dialog=>dialog.accept())
      await pane.locator('[data-listing-close]').click()
      await page.goto(base+'/dashboard?market=test-a&lang=ja',{waitUntil:'networkidle'})
      const jp=await openDesk(page)
      await jp.locator('[data-stock=paused]').scrollIntoViewIfNeeded()
      await shot(page,t.region+'-paused',1024)
    }
    const list=(await read('resources')).items
    assert.equal(list.length,2)
    assert.ok(list.every(r=>r.paused&&r.stock.status==='paused'&&r.version===(cn?1:2)))
  }))
  log.blocked=preview(t,x)
  assert.equal(log.blocked.status,'paused')
  log.audit=marketState(t,'stock-pauses')
  assert.equal(log.audit.audits,cn?1:2)
  assert.equal(log.audit.pauses.length,log.audit.audits)
  await runMarket(t,old,async base=>asOperator(t,base,old,'approver',async({read,post})=>{
    await deny(read('resources',503),cn?'FEATURE_DISABLED':503)
    await deny(post(route,stop(2),503),cn?'FEATURE_DISABLED':503)
    assert.equal((await read('offers')).items[0].stock,undefined)
  }))
  assert.equal(preview(t,x,1,false),'FEATURE_DISABLED')
  log.after=state(t)
  assert.deepEqual(log.after,log.before)
  assert.deepEqual(marketState(t,'stock-pauses'),log.audit)
  console.log(t.region,'pause, retained obligations and disable')
  save()
  return x
}

await withLab(async ([cn,intl])=>{
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const old=prepareLegacy(cn)
    report.legacy.before=await legacy(cn,old)
    const x=await inspect(cn,old)
    const y=await inspect(intl,old)
    await deny(preview(cn,{...x,ref:y.ref}),'NOT_FOUND')
    await deny(preview(intl,{...y,ref:x.ref}),'NOT_FOUND')
    assert.deepEqual(state(cn),report.cn.before)
    await takeOffline(intl)
    report.legacy.rollback=await legacy(cn,old)
    assert.deepEqual(report.legacy.rollback,report.legacy.before)
    fs.writeFileSync(path.join(dir,'stock.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.denied.length,report.intl.race.map(x=>x.status))
  }catch(error){
    save()
    console.log('stopped',error.name,error.message.slice(0,650).replace(/[a-f0-9]{40,}/g,'[digest]'),
      error.stack.split('\n').filter(x=>/\.mjs/.test(x)).map(x=>x.split('/').at(-1)).slice(0,9))
    throw new Error('STOCK_QA')
  }
})
