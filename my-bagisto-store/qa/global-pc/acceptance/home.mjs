import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {siteTest,save,emit,safeError,qa,sha} from './run.mjs'
const {browserSession}=await qa('browser')
const languages=['zh','en','ja']
const services=['rent','buy','skills','develop','parts','support']
const pages={catalog:true,services:Object.fromEntries(services.map(f=>[f,true]))}
const prefix=lang=>lang==='zh'?'':'/'+lang
const pathFor=(lang,p='')=>prefix(lang)+'/'+p
const missing=JSON.stringify({error:{code:'SERVICE_UNAVAILABLE'}})
const issues=[]
await siteTest(async ws=>{
  const file=path.join(ws.data,'pc-gateway.json')
  const cfg={enabled:true,origin:ws.base,targets:[{origin:ws.mockURL,host:'pc-intl.example.invalid',markets:['test-a']}],pages}
  fs.writeFileSync(file,JSON.stringify(cfg),{flag:'wx'})
  const endpoints=[]
  ws.mountPC(async(req,res)=>{
    endpoints.push([req.method,req.url.split('?')[0]])
    res.writeHead(503,{'content-type':'application/json','cache-control':'no-store'})
    res.end(missing)
  })
  await ws.start()
  const results=[]
  const metrics=await browserSession({allowed:[ws.base],width:1440,height:960},async(page,_,context)=>{
    page.setDefaultTimeout(7500)
    page.setDefaultNavigationTimeout(18000)
    const track=[]
    const turns=[]
    const writes=[]
    page.on('request',req=>{
      if(req.method()!=='POST')return
      const url=new URL(req.url())
      if(url.pathname==='/api/advisor/events'){
        const {session,event,card,flow,entry,market}=req.postDataJSON()
        track.push([sha(String(session)).slice(0,16),event,card||'',flow,entry,market])
      }else if(url.pathname==='/api/advisor/turn')turns.push(url.pathname)
      else writes.push(url.pathname)
    })
    const front=async lang=>{
      const r=await page.goto(ws.base+pathFor(lang),{waitUntil:'load'})
      assert.equal(r.status(),200)
      await page.locator('a[data-pc-flow]').first().waitFor()
      assert.equal(await page.locator('a[data-pc-flow]').count(),6)
      assert.equal(await page.locator('#serviceContext').isHidden(),true)
    }
    const focused=async selector=>await page.waitForFunction(selector=>document.activeElement.matches(selector),selector,{timeout:4500})
    const active=()=>page.evaluate(()=>[document.activeElement.tagName,document.activeElement.id,document.activeElement.getAttribute('name'),document.activeElement.getAttribute('data-pc-flow')])
    const step=async(lang,key,work)=>{
      const row={lang,key}
      try{await front(lang);await work(row);row.ok=true}
      catch(e){
        row.ok=false
        row.error=safeError(e)
        row.location=new URL(page.url()).pathname
        row.at=await active().catch(()=>null)
        issues.push(lang+'-'+key)
        emit('failed-'+lang+'-'+key,row)
        await page.screenshot({path:path.join(process.argv[4],'home-'+lang+'-'+key+'.jpg'),type:'jpeg',quality:79,timeout:4000}).catch(()=>{})
      }
      results.push(row)
      save('home-'+lang+'-'+key,row)
    }
    for(const lang of languages){
      await step(lang,'header',async row=>{
        const link=page.locator('a[data-pc-nav="products"]')
        row.route=await link.getAttribute('href')
        assert.equal(row.route,pathFor(lang,'products/'))
        await link.focus()
        await page.keyboard.press('Enter')
        await page.waitForURL(ws.base+row.route)
        await page.goBack({waitUntil:'domcontentloaded'})
        assert.equal(page.url(),ws.base+pathFor(lang))
        const anchor=page.locator('a[data-i18n="nav.robots"][href="#robots"]').last()
        await anchor.click()
        await page.waitForURL(ws.base+pathFor(lang)+'#robots')
        await page.locator('#robots').waitFor()
        row.anchor=new URL(page.url()).hash
        await page.goBack()
        assert.equal(new URL(page.url()).hash,'')
      })
      await step(lang,'contact',async row=>{
        const button='.nav__cta[data-open-contact]'
        await page.locator(button).focus()
        await page.keyboard.press('Enter')
        const form=page.locator('#contactForm')
        await form.waitFor()
        await focused('#contactForm [name="name"]')
        const trail=[await active()]
        for(let n=0;n<5;n++){
          await page.keyboard.press('Tab')
          trail.push(await active())
          assert.equal(await page.evaluate(()=>Boolean(document.activeElement.closest('[role="dialog"],dialog,.modal'))),true)
        }
        row.trail=trail
        await page.keyboard.press('Escape')
        await form.waitFor({state:'hidden'})
        await focused(button)
        row.restored=true
      })
      await step(lang,'selection',async row=>{
        const input=page.locator('#summonInput')
        const free='isolated inquiry '+lang
        const selected='isolated selection '+lang
        await input.fill(free)
        const btn=page.locator('#solutions article[data-card] button[data-flow]:visible').first()
        await btn.focus()
        row.flow=await btn.getAttribute('data-flow')
        await page.keyboard.press('Enter')
        await focused('#summonInput')
        const prompt=page.locator('#serviceContext strong')
        await prompt.waitFor()
        const expected=await prompt.innerText()
        assert.ok(expected)
        await input.fill(selected)
        const buy=page.locator('a[data-pc-flow="buy"]')
        const before=turns.length
        const [tab]=await Promise.all([context.waitForEvent('page',{timeout:9000}),buy.click({modifiers:['Control']})])
        try{
          await tab.waitForURL(ws.base+pathFor(lang,'services/buy/'),{timeout:12000})
          row.tab=new URL(tab.url()).pathname
        }finally{await tab.close()}
        await page.bringToFront()
        assert.equal(page.url(),ws.base+pathFor(lang))
        assert.equal(await prompt.innerText(),expected)
        assert.equal(await input.inputValue(),selected)
        assert.equal(await input.evaluate(el=>el===document.activeElement),false)
        assert.equal(turns.length,before)
        await page.locator('#serviceContext button').click()
        await focused('#summonInput')
        assert.equal(await input.inputValue(),free)
        await btn.click()
        await focused('#summonInput')
        assert.equal(await input.inputValue(),selected)
        row.preserved=true
      })
      await step(lang,'consult',async row=>{
        const btn=page.locator('#solutions article[data-card] button[data-flow]:visible').first()
        const flow=await btn.getAttribute('data-flow')
        await btn.click()
        await focused('#summonInput')
        const old=turns.length
        await page.locator('#summonInput').fill('Synthetic service enquiry for an indoor exhibition. No delivery requested.')
        const [r]=await Promise.all([page.waitForResponse(r=>r.url()===ws.base+'/api/advisor/turn'&&r.request().method()==='POST'),page.locator('#summonBtn').click()])
        const data=await r.json(),req=r.request().postDataJSON()
        row.response=[r.status(),data.flow,data.lang,data.mode,Boolean(req.remoteAllowed)]
        assert.deepEqual(row.response,[200,flow,lang,'local',false])
        assert.ok(!data.verification?.scheduleVerified)
        await page.waitForFunction(()=>document.querySelector('#advisorReviewConfirm')&&!document.querySelector('#summonBtn').disabled)
        assert.equal(turns.length,old+1)
      })
      emit('home-'+lang,{checked:results.slice(-4).filter(x=>x.ok).length,turns:turns.length,issues:issues.length})
    }
    assert.deepEqual(writes,[])
    const keys=track.map(([s,e,c,,,m])=>[s,e,c?m:'',c].join('|'))
    save('home-results',results)
    save('home-metrics',{track,turns:turns.length,writes,endpoints})
    emit('home-requests',{turns:turns.length,metrics:keys.length,unique:new Set(keys).size,writes:endpoints.filter(x=>x[0]!=='GET').length})
    assert.equal(new Set(keys).size,keys.length)
    assert.ok(endpoints.every(x=>x[0]==='GET'))
  })
  emit('home-browser',{browser:metrics.browser,blocked:metrics.blocked,errors:metrics.errors})
  assert.deepEqual(metrics.errors,[])
  assert.deepEqual(issues,[])
})
emit('closed',{stopped:true,clean:true})
