import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {randomUUID as uuid} from 'node:crypto'
import {siteTest,save,emit,safeError,qa,sha,out} from './run.mjs'

const {browserSession}=await qa('browser')
const markets=['test-cn','test-a','test-b']
const map=new Map(markets.map(code=>[code,{code,country:'ZZ',label:'QA '+code,location_required:true,features:{inquiries:true}}]))
const areas=Object.fromEntries(markets.map(code=>[code,{country:'ZZ',area_ref:uuid(),mode:'onsite',label:'Area '+code}]))
const subject=uuid()
const cases=[[401,'AUTH_REQUIRED','请先登录'],[403,'ACTION_DENIED','未能确认结果'],[409,'SUBMISSION_CONFLICT','该版本已有回执'],
  [422,'VALIDATION_FAILED','请核对填写内容'],[429,'RATE_LIMITED','操作频繁'],[503,'REGION_UNAVAILABLE','未能确认结果']]
const rows=[],requests=[],problems=[]
let next=0,slow=false,arrived,release,flushed,intercept=false
const first=new Promise(resolve=>arrived=resolve)
const hold=new Promise(resolve=>release=resolve)
const done=new Promise(resolve=>flushed=resolve)
const timeout=ms=>new Promise((_,reject)=>{const t=setTimeout(()=>reject(new Error('wait for late lookup')),ms);t.unref()})
const mock=async(req,res)=>{
  const url=new URL(req.url,'http://127.0.0.1')
  const [,pc,v,m,endpoint]=url.pathname.split('/')
  assert.equal(pc,'pc-api')
  assert.equal(v,'v1')
  const host=req.headers.host
  const zone=host==='pc-cn.example.invalid'?'CN':host==='pc-intl.example.invalid'?'INTL':null
  assert.ok(zone)
  const code=m==='markets'?null:m
  const meta={request_id:uuid(),market:code}
  const q=url.searchParams.get('q')
  const slowLookup=slow&&endpoint==='service-areas'&&code==='test-cn'
  const log={route:url.pathname,zone,status:null,locale:url.searchParams.get('locale'),method:req.method,delayed:slowLookup}
  requests.push(log)
  const send=(status,data,error)=>{
    log.status=status
    res.writeHead(status,{'content-type':'application/json','cache-control':'no-store'})
    res.end(JSON.stringify({data,error,meta}))
  }
  if(m==='markets')return send(200,{items:[...map.values()].filter(it=>(it.code==='test-cn')===(zone==='CN'))})
  assert.equal(code==='test-cn',zone==='CN')
  if(endpoint==='service-areas'){
    if(slowLookup){arrived();await Promise.race([hold,timeout(6500)])}
    send(200,{items:q||code==='test-b'?[]:[areas[code]],next_cursor:null})
    if(slowLookup)flushed()
    return
  }
  if(endpoint==='context'){
    assert.equal(url.searchParams.get('area_ref'),areas[code].area_ref)
    return send(200,{region:zone,market:code,area:areas[code],subject_ref:subject,csrf_token:uuid(),inquiries:{kinds:['client'],consent_rev:'QA-v1'}})
  }
  if(endpoint==='inquiries'&&req.method==='POST'&&intercept){
    const [status,reason]=cases[next++]
    const parts=[]
    for await(const piece of req)parts.push(piece)
    const data=JSON.parse(Buffer.concat(parts))
    assert.equal(data.area_ref,areas['test-a'].area_ref)
    assert.equal(data.message,'QA simulated failure; no external delivery')
    assert.equal(data.kind,'client')
    assert.equal(code,'test-a')
    assert.ok(req.headers['idempotency-key'])
    log.keyDigest=sha(req.headers['idempotency-key']).slice(0,12)
    return send(status,null,{code:reason})
  }
  return send(503,null,{code:'REGION_UNAVAILABLE'})
}

await siteTest(async ws=>{
  const targets=['cn','intl'].map(zone=>({origin:ws.mockURL,host:'pc-'+zone+'.example.invalid',markets:zone==='cn'?['test-cn']:['test-a','test-b']}))
  const pages={account:true,catalog:true,inquiries:true,services:{rent:true}}
  fs.writeFileSync(path.join(ws.data,'pc-gateway.json'),JSON.stringify({enabled:true,origin:ws.base,targets,pages}),{flag:'wx'})
  ws.mountPC(async(req,res)=>{
    try{await mock(req,res)}catch(e){problems.push(safeError(e));if(!res.headersSent)res.writeHead(503);res.end()}
  })
  await ws.start()
  const metrics=await browserSession({allowed:[ws.base],width:1440,height:960},async page=>{
    page.setDefaultTimeout(8500)
    const pageErrors=[]
    page.on('pageerror',e=>pageErrors.push(e.name))
    const go=async p=>{
      const r=await page.goto(ws.base+p,{waitUntil:'domcontentloaded'})
      assert.equal(r.status(),200)
    }
    const button=page.locator('[data-pc-location]:visible').first()
    const dialog=page.locator('dialog.pc-area')
    const market=dialog.locator('select').first()
    const choices=dialog.locator('.pc-area-list button')
    const open=async()=>{await button.click();await dialog.waitFor();await dialog.locator('option[value="test-cn"]').waitFor({state:'attached'})}
    const select=async code=>{
      await market.selectOption(code)
      await choices.filter({hasText:areas[code].label}).first().waitFor()
      page.once('dialog',d=>d.accept())
      await choices.first().click()
      await dialog.waitFor({state:'detached'})
      await page.waitForFunction(x=>window.Pc?.context?.market===x,code)
    }
    const form=page.locator('#pc-content form.pc-form')
    const msg=form.locator('textarea[name=message]')
    try{
      await go('/inquiries/new/')
      await open()
      slow=true
      await market.selectOption('test-cn')
      await Promise.race([first,timeout(5500)])
      await market.selectOption('test-a')
      await choices.filter({hasText:areas['test-a'].label}).first().waitFor()
      const flushedHttp=page.waitForResponse(r=>r.url().includes('/test-cn/service-areas'))
      release()
      await Promise.race([done,timeout(3900)])
      await (await flushedHttp).finished()
      slow=false
      await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))))
      assert.equal(await choices.count(),1)
      assert.match(await choices.first().innerText(),/test-a/)
      assert.equal(await page.evaluate(()=>window.Pc.context?.market??null),null)
      await market.selectOption('test-b')
      await page.waitForFunction(()=>{const n=document.querySelector('dialog.pc-area p');return n&&n.textContent&&!n.textContent.includes('查找')})
      assert.equal(await choices.count(),0)
      await select('test-a')
      await form.waitFor()
      const visible=[]
      for(const p of ['/en/','/ja/','/']){
        await go(p+'inquiries/new/')
        await form.waitFor()
        const state=await page.evaluate(()=>[document.documentElement.lang,Pc.context.market,Pc.context.region,Pc.context.area.label])
        assert.deepEqual(state.slice(1),['test-a','INTL','Area test-a'])
        visible.push(state)
      }
      emit('area-order',{first:'test-cn',second:'test-a',late:'test-cn',noCoverage:'test-b',visible})
      await form.locator('[name=name]').fill('QA synthetic')
      await form.locator('[name=email]').fill('check@example.invalid')
      await msg.fill('QA simulated failure; no external delivery')
      await form.locator('[name=consent]').check()
      intercept=true
      for(const [status,code,prompt] of cases){
        const response=page.waitForResponse(r=>r.url().includes('/test-a/inquiries?')&&r.request().method()==='POST')
        await form.locator('button[type=submit]').click()
        const actual=(await response).status()
        const notice=page.locator('#pc-content .pc-notice').filter({hasText:prompt}).first()
        await notice.waitFor()
        const row={status,actual,code,preserved:(await msg.inputValue())==='QA simulated failure; no external delivery',
          unlocked:await form.locator('button[type=submit]').isEnabled(),feedback:(await notice.innerText()).slice(0,72),
          falseSuccess:await page.getByText('已收到咨询').count(),login:await notice.locator('a[href*="/account/login/"]').count()}
        rows.push(row)
        emit('simulated-'+status,row)
        assert.equal(actual,status)
        assert.equal(row.preserved,true)
        assert.equal(row.unlocked,true)
        assert.equal(row.falseSuccess,0)
        assert.equal(row.login,status===401?1:0)
        await page.screenshot({path:path.join(out,'status-'+status+'.jpg'),type:'jpeg',quality:82})
      }
      intercept=false
      assert.equal(next,6)
      const posts=requests.filter(x=>x.method==='POST')
      assert.equal(posts.length,6)
      for(const [x,y] of [[0,1],[2,3],[4,5]])assert.equal(posts[x].keyDigest,posts[y].keyDigest)
      await open()
      await select('test-cn')
      await form.waitFor()
      assert.equal(await msg.inputValue(),'')
      assert.equal(await form.locator('[name=email]').inputValue(),'')
      assert.ok(!await form.locator('[name=consent]').isChecked())
      assert.equal(await page.locator('#pc-content .pc-notice').count(),0)
      assert.deepEqual(pageErrors,[])
      emit('reset',{final:'test-cn',newPosts:requests.filter(x=>x.method==='POST').length-6,empty:true})
    }catch(e){
      const active=await page.evaluate(()=>({path:location.pathname,caption:document.querySelector('dialog p')?.innerText,buttons:document.querySelectorAll('.pc-area-list button').length,forms:document.forms.length,summary:document.querySelector('#pc-content')?.innerText?.slice(0,94)}))
      emit('failed-browser',{active,errors:pageErrors,problem:safeError(e),last:requests.slice(-3)})
      throw e
    }finally{
      release()
      save('simulated-errors',{rows,requests,problems,pageErrors})
    }
  })
  assert.deepEqual(problems,[])
  assert.deepEqual(metrics.errors,[])
})
emit('closed',{stopped:true,clean:true})
