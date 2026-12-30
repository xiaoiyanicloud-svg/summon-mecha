import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import {withLab,takeOffline} from './lab.mjs'
import {preparePair} from './pair.mjs'
import {prepareLegacy} from './profile.mjs'
import {legacy} from './regional.mjs'
import {actors} from './catalog-tools.mjs'
import {asOperator,bootstrap,command,decision,headers,listingBody,marketState,offerBody,record,runMarket,supply} from './market-tools.mjs'

const [source,output,...manifest]=process.argv.slice(2)
const dir=fs.mkdtempSync(path.join(fs.realpathSync(output),'listings-'))
console.log('evidence',path.basename(dir))
const users=actors(),report={legacy:{},cn:{},intl:{},browser:[]}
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
    page.waitForResponse(r=>r.request().method()===method&&/\/regional\/v1\/(?:listings|offers)/.test(r.url())),
    button.click()
  ])
  const value=await res.json().catch(()=>null)
  assert.equal(res.status(),status,'UI '+JSON.stringify(value?.error))
  await page.waitForFunction(()=>!document.querySelector('dialog.sm-listings[open] [data-listing-market]')?.disabled)
  assert.equal(await page.locator('[data-listing-message][data-error]').count(),0)
  return value.data
}


async function exercise(t,old,cross=null) {
  const cn=t.region==='cn',log=report[t.region]
  const state=()=>marketState(t)
  const sample=bootstrap(t,old.password,users)
  const {product_ref,translations}=sample
  const start=state()
  const as=(base,name,work)=>asOperator(t,base,old,name,work)
  const cmd=(mode,data)=>command(t,users.localuser,mode,data)
  const deny=async(call,expected)=>{
    const result=await call
    assert.equal(result,expected)
    log.denied.push(result)
  }
  log.denied=[]
  const local=cmd('localize',{product_ref,translations})
  const wrong=(params,code)=>deny(record(t,params,code),code)
  const bad=(data,code)=>wrong(cmd('localize',{product_ref,translations:data}),code)
  await wrong({...local,subject:users.approver},'ACTION_DENIED')
  await bad({zh:translations.zh,en:translations.en},'VALIDATION_FAILED')
  await bad({...translations,ja:{...translations.ja,title:'QA incorrect'}},'TRANSLATION_STALE')
  assert.deepEqual(state(),start)
  const locale=record(t,local)
  assert.equal(locale.translation_refs.length,3)
  assert.equal(record(t,local).replayed,true)
  const body=listingBody(product_ref,locale.translation_refs)
  const other={'X-Admin-Market':'test-b'}
  let listing,offer,item,source,release
  console.log(t.region,'localizations')
  const pathTo=op=>'listings/'+listing.ref+'/'+op
  await runMarket(t,old,async base=>{
    source=await supply(t,base,old,users,sample)
    const check=(patch,code='SOURCE_INELIGIBLE')=>wrong(cmd('source',{...source,...patch}),code)
    await check({seller_ref:randomUUID()})
    await check({sku_code:'QA-LINK-503'})
    await check({source_code:'UNLISTED'})
    await check({stock_kind:cn?'warehouse':'merchant'})
    await check({capability_ref:randomUUID()},'CAPABILITY_INACTIVE')
    await check({valid_until:'2020-01-01T00:00:00Z'},'VALIDATION_FAILED')
    assert.equal(state().sources.length,0)
    assert.equal(record(t,cmd('source',source)).ref,source.source_ref)
    await check({},'EVIDENCE_USED')
    await as(base,'shared',async ({read,page})=>{
      await deny(read('listings',403),'ACTION_DENIED')
      await deny(read('offers',403),'ACTION_DENIED')
      assert.equal(await page.locator('[data-listing-open]').count(),0)
    })
    await as(base,'localuser',async ({read,post,page,h})=>{
      await deny(read('listings',403,{'X-Admin-Scope':'0'.repeat(64)}),'ACTION_DENIED')
      await deny(read('listings?market=other',400),'INVALID_REQUEST')
      await deny(post('listings',{...body,channel:'qa-b'},409),'SOURCE_INELIGIBLE')
      await deny(post('listings',{...body,source:'linked'},409),'SOURCE_INELIGIBLE')
      await deny(post('listings',{...body,translation_refs:locale.translation_refs.slice(1)},422),'VALIDATION_FAILED')
      await deny(post('listings',{...body,translation_refs:[...locale.translation_refs.slice(1),randomUUID()]},409),'TRANSLATION_STALE')
      if(!cn){
        assert.deepEqual((await read('listings?candidates=1',200,other)).items,[])
        await deny(post('listings',body,404,other),'NOT_FOUND')
        await deny(post('listings',cross.body,404),'NOT_FOUND')
      }
      const draft=await openDesk(page,true)
      assert.equal(await draft.locator('.ld-multi .pd-card').count(),3)
      listing=await clickWrite(page,draft.locator('[data-submit=create]'),'POST',201)
      assert.equal(listing.status,'draft')
      assert.equal(listing.version,1)
      item=offerBody(listing.ref,source)
      const prior=state()
      log.noCsrf=[]
      for(const [suffix,data] of [['listings',body],['offers',item],[pathTo('publish'),decision(1)],[pathTo('withdraw'),decision(1)]]) {
        const raw=await page.context().request.post(base+'/regional/v1/'+suffix,{data,maxRedirects:0,
          headers:{...headers(h),Origin:new URL(base).origin,Accept:'application/json'}})
        log.noCsrf.push(raw.status())
        assert.equal(raw.status(),419)
      }
      await deny(post('listings',body,409),'STATE_CONFLICT')
      await deny(post('offers',{...item,sku_ref:randomUUID()},409),'SOURCE_INELIGIBLE')
      await deny(post('offers',{...item,mode:'shipping'},409),'CAPABILITY_INACTIVE')
      await deny(post('offers',{...item,capability_ref:randomUUID()},409),'CAPABILITY_INACTIVE')
      await deny(post('offers',{...item,source_ref:cross?.item.source_ref||randomUUID()},409),'SOURCE_INELIGIBLE')
      await deny(post(pathTo('withdraw'),decision(1),403),'ACTION_DENIED')
      if(!cn) {
        assert.deepEqual((await read('listings',200,other)).items,[])
        await deny(post('offers',item,404,other),'NOT_FOUND')
        await deny(read('offers?listing_ref='+cross.listing.ref,404),'NOT_FOUND')
        await deny(read('offers?listing_ref='+listing.ref,404,other),'NOT_FOUND')
      }
      await as(base,'approver',async ({post})=>{
        await deny(post(pathTo('publish'),decision(1),409),'NO_SUPPLY')
      })
      assert.deepEqual(state(),prior)
      await shot(page,t.region+'-source',cn?1440:1024)
      offer=await clickWrite(page,draft.locator('[data-submit=attach]'),'POST',201)
      assert.equal(offer.status,'ready')
      assert.equal(offer.version,2)
      assert.equal(await draft.locator('[data-submit=attach]').count(),0)
      await deny(post('offers',item,409),'STATE_CONFLICT')
      await deny(post(pathTo('publish'),decision(2),403),'ACTION_DENIED')
      const bound=(await read('offers')).items[0]
      assert.equal(bound.ceiling,'display')
      assert.equal(bound.blocked_at,'consult')
      assert.equal(bound.source_code,'QA-WH')
      log.ceiling=bound.ceiling
      if(!cn)assert.deepEqual((await read('offers',200,other)).items,[])
      await draft.locator('[data-listing-close]').click()
    })
    console.log(t.region,'bound')
    await as(base,'approver',async ({page,post,read})=>{
      await deny(read('listings?candidates=1',403),'ACTION_DENIED')
      if(!cn)await deny(read('listings',403,other),'ACTION_DENIED')
      await deny(post(pathTo('publish'),decision(1),409),'VERSION_CONFLICT')
      await deny(post(pathTo('publish'),{...decision(2),effective_at:source.valid_until},409),'SOURCE_INELIGIBLE')
      marketState(t,'source',{enabled:false})
      await deny(post(pathTo('publish'),decision(2),409),'SOURCE_INELIGIBLE')
      assert.equal((await read('offers')).items[0].blocked,'SOURCE_INELIGIBLE')
      assert.equal(state().listings[0].row_version,2)
      marketState(t,'source',{enabled:true})
      for(const lang of cn?['zh_CN']:['en','ja']) {
        if(!cn)await page.goto(base+'/dashboard?market=test-a&lang='+lang,{waitUntil:'networkidle'})
        const pane=await openDesk(page)
        await shot(page,t.region+'-review-'+lang,lang==='en'?1024:1440)
        if(lang==='en') {
          await pane.locator('[data-listing-close]').click()
          continue
        }
        await pane.locator('[data-listing-sheet] form input').fill('QA checked')
        release=await clickWrite(page,pane.locator('[data-submit=publish]'),'POST',200)
        assert.equal(release.status,'published')
        assert.equal(release.release_rev,1)
      }
      await deny(post(pathTo('publish'),decision(3),409),'STATE_CONFLICT')
      await deny(post(pathTo('withdraw'),{...decision(3),effective_at:source.valid_until},422),'VALIDATION_FAILED')
    })
    log.published=state()
    assert.equal(log.published.offers[0].state,'active')
    assert.equal(log.published.offers[0].price_source,cn?'domestic':'regional')
    assert.equal(log.published.listings[0].product_id,501)
    record(t,cmd('stop_source',{ref:source.source_ref}))
    await as(base,'approver',async ({read})=>{
      assert.equal((await read('offers')).items[0].blocked,'SOURCE_INELIGIBLE')
    })
    record(t,cmd('stop_locale',{ref:locale.translation_refs[2]}))
  })
  await runMarket(t,old,async base=>{
    await as(base,'localuser',async ({post,read})=>{
      assert.equal((await read('listings')).items[0].blocked,'TRANSLATION_STALE')
      for(const [route,value] of [['listings',body],['offers',item],[pathTo('publish'),decision(3)]])
        await deny(post(route,value,503),cn?'FEATURE_DISABLED':503)
    })
    if(cn) {
      await as(base,'approver',async ({page,post})=>{
        const pane=await openDesk(page)
        assert.equal(await pane.locator('[data-submit=publish]').count(),0)
        await pane.locator('[data-listing-sheet] form input').fill('QA stop')
        await shot(page,'cn-stop',1024)
        const stop=await clickWrite(page,pane.locator('[data-submit=withdraw]'),'POST',200)
        assert.equal(stop.release_rev,2)
        await deny(post(pathTo('withdraw'),decision(3),409),'VERSION_CONFLICT')
      })
    } else {
      await runMarket(t,old,async another=>{
        let release
        const gate=new Promise(resolve=>{release=resolve})
        let count=0
        const race=async url=>as(url,'approver',async ({page,h})=>{
          if (++count===2) release()
          await Promise.race([gate,new Promise((_,reject)=>{setTimeout(()=>reject(new Error('second actor missing')),30000).unref()})])
          const result=await page.evaluate(async ({url,body,header})=>{
            const csrf=document.querySelector('input[name=_token]').value
            const response=await fetch(url,{method:'POST',headers:{...header,'Content-Type':'application/json',
              'X-CSRF-TOKEN':csrf,Accept:'application/json'},body:JSON.stringify(body)})
            const json=await response.json()
            return {status:response.status,result:json.data||json.error.code}
          },{url:url+'/regional/v1/'+pathTo('withdraw'),body:{version:3,reason:'QA stop'},header:headers(h)})
          log.race.push(result)
        })
        log.race=[]
        await Promise.all([race(base),race(another)])
        log.race.sort((a,b)=>a.status-b.status)
        assert.deepEqual(log.race.map(row=>row.status),[200,409])
        assert.equal(log.race[1].result,'VERSION_CONFLICT')
      },false)
    }
  },false)
  log.final=state()
  assert.equal(log.final.listings[0].status,'withdrawn')
  assert.equal(log.final.offers[0].state,'withdrawn')
  assert.deepEqual(log.final.decisions.map(x=>x.action),['create','attach','publish','withdraw'])
  assert.deepEqual(log.final.links,start.links)
  assert.deepEqual(log.final.product,start.product)
  assert.equal(log.final.events,start.events)
  return {body,item,listing}
}

await withLab(async ([cn,intl])=>{
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const old=prepareLegacy(cn)
    report.legacy.before=await legacy(cn,old)
    const data=await exercise(cn,old)
    await exercise(intl,old,data)
    assert.deepEqual(marketState(cn),report.cn.final)
    await takeOffline(intl)
    report.legacy.rollback=await legacy(cn,old)
    assert.deepEqual(report.legacy.rollback,report.legacy.before)
    fs.writeFileSync(path.join(dir,'listings.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.cn.denied.length,report.intl.denied.length,report.intl.race.map(x=>x.status))
  } catch(e) {
    console.log('stopped',e.name,e.message.slice(0,560).replace(/[a-f0-9]{40,}/g,'[digest]'),
      e.stack.split('\n').filter(x=>/\.mjs/.test(x)).map(x=>x.split('/').at(-1)).slice(0,7))
    throw new Error('LISTING_QA')
  }
})
