import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {randomUUID as uuid} from 'node:crypto'
import {siteTest,qa,save,emit,out,safeError} from './run.mjs'
import {distribution} from './triplet.mjs'
const {browserSession}=await qa('browser')
const urls=['','/en','/ja']
const issues=[]
await siteTest(async ws=>{
  const cfg={enabled:true,origin:ws.base,
    targets:[{origin:ws.mockURL,host:'pc-intl.example.invalid',markets:['test-a']}],pages:{catalog:true,inquiries:true,services:{rent:true}}}
  fs.writeFileSync(path.join(ws.data,'pc-gateway.json'),JSON.stringify(cfg),{flag:'wx'})
  await ws.start()
  const api=[]
  async function send(route,payload,status,headers={}){
    const r=await fetch(ws.base+route,{method:payload?'POST':'GET',redirect:'manual',signal:AbortSignal.timeout(12000),
      headers:{Origin:ws.base,Accept:'application/json','Content-Type':'application/json',...headers},body:payload?JSON.stringify(payload):undefined})
    const d=r.status===204?{}:await r.json()
    api.push({route,status:r.status,fields:Object.keys(d).sort()})
    assert.equal(r.status,status)
    return d
  }
  const check=async(name,fn)=>{
    try{await fn();emit('checked',name)}catch(e){emit('failure-'+name,safeError(e));issues.push(name)}
  }
  await check('compatibility',async()=>{
    const settings=await send('/api/settings',null,200)
    assert.equal(settings.capabilities.consultationMetrics,false)
    await send('/api/advisor/turn',{v:2},400)
    await send('/api/advisor/turn',{v:1},403,{Origin:'http://declined.invalid'})
    const event={v:1,session:uuid(),event:'start',entry:'free',flow:'rent',market:'global'}
    const before=fs.readdirSync(ws.data).filter(f=>/lead|contact|metric/i.test(f))
    for(let i=0;i<2;i++)await send('/api/advisor/events',event,204)
    await send('/api/advisor/events',event,204,{dnt:'1'})
    for(const lang of ['zh','en','ja']){
      const recommendation=await send('/api/recommend',{need:'QA synthetic retail consultation',lang},200)
      assert.ok(recommendation.ref&&recommendation.robot)
    }
    const after=fs.readdirSync(ws.data).filter(f=>/lead|contact|metric/i.test(f))
    assert.deepEqual(after,before)
    await send('/pc-api/v1/markets',null,503)
    await send('/pc-api/v1/test-a/inquiries',{kind:'client'},403,{Origin:'http://cross.example.invalid'})
    await send('/pc-api/v1/test-a/inquiries',{kind:'client'},403)
    emit('old-protocol',{consent:false,events:3,contactFileDelta:after.length-before.length,lang:3,wrongOrigin:403,unavailable:503})
  })
  save('protocol-results',api)
  await distribution(ws.site,async origin=>{
    const http=async(route,status)=>{
      const r=await fetch(origin+route,{signal:AbortSignal.timeout(10000),redirect:'manual'})
      assert.equal(r.status,status)
      await r.arrayBuffer()
    }
    for(const lang of urls)for(const page of ['index','trust','privacy','terms','sla'])await http(lang+'/'+page+'.html',200)
    const {PUBLIC_HTML}=(await import('node:module')).createRequire(import.meta.url)(path.join(ws.site,'server/public.js'))
    for(const page of PUBLIC_HTML)await http(page,200)
    for(const page of ['/pc-gateway.json','/server/index.js','/data/leads.json','/admin','/products/','/inquiries/new/','/pc-api/v1/markets'])await http(page,404)
    async function sample(name,base,work){
      const metrics=await browserSession({allowed:[base],width:1440,height:960},async(page)=>{
        const posts=[],observed=[]
        page.setDefaultTimeout(7800)
        page.on('request',r=>{if(r.method()==='POST')posts.push(new URL(r.url()).pathname)})
        page.on('response',r=>{
          const p=new URL(r.url()).pathname
          if(p.startsWith('/api/')||p.startsWith('/pc-api/'))observed.push([p,r.status()])
        })
        try{
          await work(page,posts)
        }catch(e){
          await page.screenshot({path:path.join(out,name+'-failure.jpg'),quality:78,type:'jpeg'})
          emit('feedback-'+name,{path:new URL(page.url()).pathname,posts,observed:observed.slice(-6)})
          throw e
        }finally{save('traffic-'+name,{posts,observed})}
      })
      assert.deepEqual(metrics.errors,[])
    }
    await check('static-navigation',()=>sample('static',origin,async(page,posts)=>{
      for(const lang of urls){
        await page.goto(origin+lang+'/',{waitUntil:'load'})
        assert.equal(await page.locator('a[data-pc-flow]').count(),0)
        const header=page.locator('a[data-pc-nav="products"]')
        assert.equal(await header.getAttribute('href'),'#robots')
        await header.click()
        await page.waitForURL(origin+lang+'/#robots')
        await page.locator('#robots').waitFor()
        await page.locator('.dir-btn--service[data-flow=rent]').click()
        await page.locator('#serviceContext strong').waitFor()
        assert.equal(await page.locator('.dir-btn--service[data-flow=rent]').getAttribute('aria-pressed'),'true')
      }
      await page.goto(origin+'/',{waitUntil:'load'})
      await page.locator('.nav__cta[data-open-contact]').click()
      const form=page.locator('#contactForm')
      await form.locator('[name=name]').fill('合成咨询')
      await form.locator('[name=email]').fill('qa-only@example.invalid')
      await form.locator('[name=message]').fill('QA no backend')
      const [r]=await Promise.all([page.waitForResponse(r=>r.url()===origin+'/api/contact'),form.locator('button[type=submit]').click()])
      assert.equal(r.status(),404)
      await page.locator('#formErr:visible').waitFor()
      assert.equal(await form.locator('[name=message]').inputValue(),'QA no backend')
      assert.equal(await form.locator('button[type=submit]').isEnabled(),true)
      assert.equal(await form.isVisible(),true)
      assert.deepEqual(posts,['/api/contact'])
      emit('static-refusal',{links:3,inquiries:404,retained:true,saved:0,actualPcAttempts:0})
    }))
    await check('unreachable',()=>sample('disconnected',ws.base,async(page,posts)=>{
      const rows=[]
      for(const lang of urls)for(const p of ['/products/','/inquiries/new/']){
        const route=lang+p
        const [r]=await Promise.all([page.waitForResponse(r=>r.url().includes('/pc-api/v1/markets')),page.goto(ws.base+route,{waitUntil:'domcontentloaded'})])
        assert.equal(r.status(),503)
        const panel=page.locator('#pc-content .pc-notice')
        await panel.locator('button.pc-primary').waitFor()
        const read=await panel.locator('p').first().innerText()
        assert.ok(read.length>3)
        assert.equal(await page.locator('#pc-content form, #pc-content a.pc-title').count(),0)
        assert.ok(await panel.locator('a[href*="#pc-contact"]').count())
        rows.push({route,response:r.status(),read})
      }
      assert.deepEqual(posts,[])
      save('offline-pages',rows)
      emit('offline-refusal',{routes:rows.length,inquiries:0,saleActions:0})
    }))
  })
  assert.deepEqual(issues,[])
})
emit('closed',{stopped:true,clean:true})
