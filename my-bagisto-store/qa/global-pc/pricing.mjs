import assert from 'node:assert/strict'
import {randomBytes,randomUUID} from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import {withLab,takeOffline,probe} from './lab.mjs'
import {preparePair} from './pair.mjs'
import {prepareLegacy} from './profile.mjs'
import {deploy,legacy,registration} from './regional.mjs'
import {actors} from './catalog-tools.mjs'
import {asOperator,bootstrap,headers,marketState,runMarket,withOperators} from './market-tools.mjs'
import {applyPrice,bind,documentFor,localPrices,query,second,setup} from './price-tools.mjs'

const [source,output,...manifest]=process.argv.slice(2)
const dir=fs.mkdtempSync(path.join(fs.realpathSync(output),'pricing-'))
console.log('evidence',path.basename(dir))
const intlOnly=manifest[0]==='--intl'
if(intlOnly)manifest.shift()
const users=actors(),prices=setup()
const report={scope:intlOnly?'intl+legacy':'all',legacy:{},browser:[],cn:{},intl:{},denied:[]}
const permissions={localuser:['pricing.read','pricing.write','pricing.prepare','pricing.stop'],approver:['pricing.read','pricing.write']}
const run=(t,old,work,edit=x=>x)=>runMarket(t,old,work,true,{prices:edit(localPrices(t,prices))})
const pathFor=(ref)=>'offers/'+ref+'/prices'
const deny=async (value,code)=>{
  const got=await value
  assert.equal(got,code)
  report.denied.push(code)
}
const read=t=>marketState(t,'prices')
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



async function domestic(t,old) {
  const log=report.cn
  const sample=bootstrap(t,old.password,users,permissions)
  assert.equal(deploy(t,{...registration(t).pin,modules:['market.prices']},null,true),'REGION_UNAVAILABLE')
  const {plan}=marketState(t,'price-seed')
  log.before=read(t)
  assert.equal(log.before.tables,0)
  let x
  await run(t,old,async base=>{
    x=await bind(t,base,old,users,sample)
    await asOperator(t,base,old,'approver',async({read,post,page})=>{
      const row=(await read('offers')).items[0]
      assert.equal(row.price.money?.amount_minor,'12345',JSON.stringify(row.price))
      assert.equal(row.price.deposit.amount_minor,'50000')
      assert.equal(row.pending_price,undefined)
      await deny(post(pathFor(x.ref),documentFor(prices[x.market],99),503),'FEATURE_DISABLED')
      const pane=await openDesk(page)
      assert.equal(await pane.locator('[data-submit=price]').count(),0)
      assert.ok((await pane.innerText()).includes('CNY 123.45'))
      await pane.locator('[data-rate]').scrollIntoViewIfNeeded()
      await shot(page,'cn-read-only',1440)
    })
  })
  const base={ref:x.ref,market:x.market,units:2,days:3,total:true}
  log.rules=query(t,prices,{standard:base,week:{...base,plan,days:7},plan:{...base,plan},
    wrong:{...base,plan:plan+1,total:false},over:{...base,days:366,total:false},
    other:{...base,tier:'other',total:false}})
  const {standard,week}=log.rules
  assert.equal(standard.totals.goods_minor,'74070')
  assert.equal(standard.totals.funds_required_minor,'174070')
  assert.equal(week.totals.goods_minor,'138600')
  assert.equal(week.totals.deposit_separate_minor,'30000')
  assert.equal(log.rules.plan.price.money.amount_minor,'11000')
  for (const key of ['wrong','over','other'])assert.equal(log.rules[key].price.kind,'inquiry')
  const notApproved={...prices,[x.market]:{...prices[x.market],all_inclusive:false}}
  const test=query(t,notApproved,{view:{...base,total:false},settle:base})
  assert.equal(test.view.price.kind,'reference')
  await deny(test.settle,'QUOTE_REQUIRED')
  log.off=query(t,{}, {base:{...base,total:false}}).base.price
  assert.equal(log.off.kind,'inquiry')
  assert.deepEqual(read(t),log.before)
  console.log('CN standard, plan, tier and inquiry')
}

async function international(t,old,cn) {
  const log=report.intl
  const sample=bootstrap(t,old.password,users,{...permissions,second:true,modules:['market.prices']})
  const secondMarket=second(t,users,sample)
  assert.equal(read(t).tables,2)
  let x,y
  const prepare=(which,document,expected=null,overrides={})=>applyPrice(t,users,prices,which.market,'prepare_price',
    {offer_ref:which.ref,document},expected,overrides)
  const stop=(which,doc)=>applyPrice(t,users,{},which.market,'stop_price',{approval_ref:doc.approval_ref})
  const a=documentFor(prices['test-a'],12345)
  const b=documentFor(prices['test-b'],18951,0,'transaction','included')
  await run(t,old,async base=>{
    await withOperators(t,base,old,async cached=>{
      x=await bind(t,base,cached,users,sample)
      y=await bind(t,base,cached,users,secondMarket)
    })
    console.log('international two channels')
    const bad=(change,code='VALIDATION_FAILED')=>{
      const copy=structuredClone(a)
      change(copy,copy.price,copy.price.scope)
      return deny(prepare(x,copy,code),code)
    }
    await bad((d,p)=>{p.money.amount_minor=12345})
    await bad((d,p)=>{p.money.amount_minor='12.345'})
    await bad((d,p)=>{p.money.amount_minor='000'})
    await bad((d,p)=>{p.money.currency='JPY'})
    await bad((d,p)=>{p.deposit.exponent=0})
    await bad((d,p)=>{p.unit='unit'})
    await bad((d,p)=>{p.deposit=null})
    await bad((d,p,s)=>{s.tax_bps=null})
    await bad((d,p,s)=>{s.rounding=null})
    await bad((d,p,s)=>{s.installation=null})
    await bad((d,p,s)=>{s.freight=null})
    await bad((d,p,s)=>{s.freight.amount_minor='-1'})
    await bad((d,p)=>{p.money.amount_minor='9223372036854775807'},'AMOUNT_OUT_OF_RANGE')
    await bad(d=>{d.terms_ref=prices[y.market].terms_ref})
    await bad(d=>{d.valid_from=d.valid_to})
    await deny(prepare(x,a,'ACTION_DENIED',{subject:users.approver}),'ACTION_DENIED')
    assert.equal(read(t).reviews.length,0)
    assert.equal(prepare(x,a).status,'pending')
    await deny(prepare(x,{...a,approval_ref:randomUUID()},'STATE_CONFLICT'),'STATE_CONFLICT')
    assert.equal(prepare(y,b).status,'pending')
    const queued=read(t).reviews
    assert.deepEqual(queued,[{market_id:1,status:'pending'},{market_id:2,status:'pending'}])
    log.queued=queued
    console.log('independent pending approvals')
    // 制单 CLI 会同步占用事件循环。此时不持有依赖 Playwright 路由的活跃工作台。
    await withOperators(t,base,old,async cached=>{
      await asOperator(t,base,cached,'localuser',async ({read,post})=>{
        assert.equal((await read('offers')).items[0].pending_price,null)
        await deny(post(pathFor(x.ref),a,403),'ACTION_DENIED')
      })
      await asOperator(t,base,cached,'approver',async ({page,h,post,read})=>{
        assert.equal((await read('offers')).items[0].price.kind,'inquiry')
        await deny(post(pathFor(y.ref),b,404),'NOT_FOUND')
        await deny(post(pathFor(x.ref),{...a,approval_ref:b.approval_ref},404),'NOT_FOUND')
        const changed=structuredClone(a)
        changed.price.money.amount_minor='1'
        await deny(post(pathFor(x.ref),changed,409),'VERSION_CONFLICT')
        const csrf=await page.context().request.post(base+'/regional/v1/'+pathFor(x.ref),{data:a,maxRedirects:0,
          headers:{...headers(h),Origin:new URL(base).origin,Accept:'application/json'}})
        log.csrf=csrf.status()
        assert.equal(log.csrf,419)
        assert.equal(readPrices().prices.length,0)
        await page.goto(base+'/dashboard?market=test-a&lang=en',{waitUntil:'networkidle'})
        const pane=await openDesk(page)
        const approve=pane.locator('[data-submit=price]')
        await approve.scrollIntoViewIfNeeded()
        assert.ok((await pane.innerText()).includes('USD 123.45'))
        await shot(page,'usd-review',1440)
        assert.equal((await clickWrite(page,approve,'POST',200)).version,1)
        assert.equal(await pane.locator('[data-submit=price]').count(),0)
        assert.equal((await read('offers')).items[0].price.money.amount_minor,'12345')
        await deny(post(pathFor(x.ref),a,409),'VERSION_CONFLICT')
        const key=randomUUID()
        const opts={'Idempotency-Key':key,'X-Admin-Market':y.market}
        const first=await post(pathFor(y.ref),b,200,opts)
        assert.deepEqual(await post(pathFor(y.ref),b,200,opts),{...first,replayed:true})
        await deny(post(pathFor(y.ref),a,409,opts),'IDEMPOTENCY_CONFLICT')
        await pane.locator('[data-listing-close]').click()
        await page.goto(base+'/dashboard?market=test-b&lang=ja',{waitUntil:'networkidle'})
        const jp=await openDesk(page)
        await jp.locator('[data-rate]').scrollIntoViewIfNeeded()
        assert.ok((await jp.innerText()).includes('JPY 18951'))
        await shot(page,'jpy-active',1024)
      })
      function readPrices(){return read(t)}
      const sampleA={market:x.market,ref:x.ref,days:3,units:2,total:true}
      const sampleB={...sampleA,market:y.market,ref:y.ref}
      log.priced=query(t,prices,{a:sampleA,b:sampleB,wrongA:{...sampleA,ref:y.ref},wrongB:{...sampleB,ref:x.ref},
        differentTier:{...sampleA,tier:'partner'},differentPlan:{...sampleA,plan:1}})
      assert.deepEqual(log.priced.a.totals,{currency:'USD',exponent:2,goods_minor:'74070',discount_minor:'0',tax_extra_minor:'5555',
        delivery_minor:'120',service_minor:'80',order_due_minor:'79825',deposit_separate_minor:'9000',funds_required_minor:'88825'})
      assert.equal(log.priced.b.totals.goods_minor,'113706')
      assert.equal(log.priced.b.totals.tax_extra_minor,'0')
      assert.equal(log.priced.b.totals.funds_required_minor,'122906')
      assert.equal(log.priced.b.totals.exponent,0)
      for(const key of ['wrongA','wrongB'])await deny(log.priced[key],'NOT_FOUND')
      for(const key of ['differentTier','differentPlan'])await deny(log.priced[key],'QUOTE_REQUIRED')
      const mismatch={...prices,[x.market]:{...prices[x.market],terms_ref:randomUUID()}}
      assert.equal(query(t,mismatch,{x:{...sampleA,total:false}}).x.price.kind,'inquiry')
      console.log('price precision and scope')
      const overlap=documentFor(prices[x.market],100,1)
      prepare(x,overlap)
      await asOperator(t,base,cached,'approver',async ({post})=>{
        await deny(post(pathFor(x.ref),overlap,409),'PRICE_OVERLAP')
      })
      assert.equal(read(t).prices.length,2)
      assert.equal(stop(x,overlap).status,'revoked')
      const next=documentFor(prices[x.market],9999,1,'transaction','excluded',a.valid_to,'2097-01-01T00:00:00Z')
      prepare(x,next)
      await run(t,old,async another=>{
          let release
          const gate=new Promise(resolve=>{release=resolve})
          let count=0
          const race=async url=>asOperator(t,url,old,'approver',async ({page,h})=>{
            if (++count===2) release()
            await Promise.race([gate,new Promise((_,reject)=>{setTimeout(()=>reject(new Error('second actor missing')),30000).unref()})])
            const result=await page.evaluate(async ({url,body,header})=>{
              const csrf=document.querySelector('input[name=_token]').value
              const response=await fetch(url,{method:'POST',headers:{...header,'Content-Type':'application/json',
                'X-CSRF-TOKEN':csrf,Accept:'application/json'},body:JSON.stringify(body)})
              const json=await response.json()
              return {status:response.status,result:json.data||json.error.code}
            },{url:url+'/regional/v1/'+pathFor(x.ref),body:next,header:headers(h)})
            log.race.push(result)
          })
          log.race=[]
          await Promise.all([race(base),race(another)])
          log.race.sort((a,b)=>a.status-b.status)
          assert.deepEqual(log.race.map(row=>row.status),[200,409])
          assert.equal(log.race[1].result,'VERSION_CONFLICT')
      })
      assert.equal(read(t).prices.length,3)
      assert.deepEqual(query(t,prices,{a:sampleA}).a,log.priced.a)
      assert.equal(stop(x,a).status,'revoked')
      const after=query(t,prices,{a:{...sampleA,total:false},b:sampleB})
      assert.equal(after.a.price.kind,'inquiry')
      assert.deepEqual(after.b,log.priced.b)
      const reference=documentFor(prices[x.market],22100,2,'reference','unknown')
      reference.price.scope.installation=null
      prepare(x,reference)
      await asOperator(t,base,cached,'approver',async ({post})=>{
        assert.equal((await post(pathFor(x.ref),reference,200)).version,3)
      })
      log.reference=query(t,prices,{show:{...sampleA,total:false},pay:sampleA})
      assert.equal(log.reference.show.price.kind,'reference')
      await deny(log.reference.pay,'QUOTE_REQUIRED')
      stop(x,reference)
      const manual=documentFor(prices[x.market],null,3,'inquiry','unknown')
      prepare(x,manual)
      await asOperator(t,base,cached,'approver',async ({post})=>{
        assert.equal((await post(pathFor(x.ref),manual,200)).version,4)
      })
      log.manual=query(t,prices,{show:{...sampleA,total:false}}).show.price
      assert.equal(log.manual.kind,'inquiry')
      assert.equal(log.manual.price_version,4)
      assert.equal(log.manual.money,null)
      await deny(prepare(x,manual,'VERSION_CONFLICT'),'VERSION_CONFLICT')
    })
  })
  await run(t,old,async base=>{
    await asOperator(t,base,old,'approver',async ({post,read})=>{
      await deny(post(pathFor(x.ref),a,503),503)
      assert.equal((await read('offers')).items[0].price,undefined)
    })
  },()=>({}))
  assert.equal(stop(y,b).status,'revoked')
  log.off=query(t,{}, {off:{market:y.market,ref:y.ref}}).off.price
  assert.equal(log.off.kind,'inquiry')
  log.after=read(t)
  assert.equal(log.after.prices.length,5)
  assert.equal(log.after.reviews.length,6)
  if(intlOnly)assert.equal(probe(cn).ok,true)
  else assert.deepEqual(read(cn),report.cn.before)
}

await withLab(async ([cn,intl])=>{
  try {
    let old
    if(intlOnly) {
      // 故障复验先只准备国际业务，成功后才加载旧国内基线并对照国际库停机前后。
      await preparePair([intl],source,manifest,['intl'])
      await international(intl,{password:'Qa9!'+randomBytes(12).toString('hex')},cn)
      console.log('international passed',report.intl.race.map(row=>row.status))
      fs.writeFileSync(path.join(dir,'intl.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
      await preparePair([cn],source,manifest)
      old=prepareLegacy(cn)
      report.legacy.before=await legacy(cn,old)
      report.cn.before=read(cn)
      assert.equal(report.cn.before.tables,0)
    } else {
      await preparePair([cn,intl],source,manifest,['intl'])
      old=prepareLegacy(cn)
      report.legacy.before=await legacy(cn,old)
      await domestic(cn,old)
      fs.writeFileSync(path.join(dir,'domestic.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
      await international(intl,old,cn)
    }
    report.cn.after=read(cn)
    assert.deepEqual(report.cn.after,report.cn.before)
    await takeOffline(intl)
    report.legacy.rollback=await legacy(cn,old)
    assert.deepEqual(report.legacy.rollback,report.legacy.before)
    fs.writeFileSync(path.join(dir,'pricing.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.denied.length,report.intl.race.map(x=>x.status))
  } catch(e) {
    console.log('stopped',e.name,e.message.slice(0,600).replace(/[a-f0-9]{40,}/g,'[digest]'),
      e.stack.split('\n').filter(x=>/\.mjs/.test(x)).map(x=>x.split('/').at(-1)).slice(0,9))
    throw new Error('PRICING_QA')
  }
})
