import assert from 'node:assert/strict'
import {spawn,spawnSync} from 'node:child_process'
import {once} from 'node:events'
import {fileURLToPath} from 'node:url'
import fs from 'node:fs'
import path from 'node:path'
import {setTimeout as delay} from 'node:timers/promises'
import {randomUUID} from 'node:crypto'
import {qa,emit,host,local,runtime,marketRegistration,siteTest} from './run.mjs'

const {reservePort}=await qa('lab')
const {regionalRuntime}=await qa('regional')
const {map}=await qa('entry')
const {browserSession}=await qa('browser')
const loopback='127.0.0.1'
export const here=path.dirname(fileURLToPath(import.meta.url))
export const primary=t=>map[t.region][0]

export function fixture(t,script,action,data={},account='schema'){
  assert.match(script,/^[a-z0-9-]+$/)
  const {args,options}=runtime(t,account)
  const p=spawnSync('php',[...args,path.join(here,script+'-fixture.php'),action],{
    ...options,input:JSON.stringify(data),timeout:script==='volume'?135000:45000,maxBuffer:4096000})
  let r
  try{r=JSON.parse(p.stdout)}catch{throw new Error(script+'/'+action+' receipt '+p.status+' '+(p.error?.code??''))}
  if(!r.ok||p.status!==0)throw new Error(script+'/'+action+' '+(r.at??'')+' '+r.code)
  return r.data
}

// 只接受显式指定的测试角色和市场开关。旧端不经过此代理。
export function diagnosis(t){
  const reports={}
  for(const name of ['staff','http']){
    const file=path.join(t.app,'storage/framework/qa-'+name+'-errors')
    if(fs.existsSync(file)&&fs.lstatSync(file).isFile()){
      reports[name]=fs.readFileSync(file,'utf8').trim().split(/\r?\n/).slice(-3)
        .filter(s=>/^[0-9a-zA-Z\\_.:,\[\]" -]+$/.test(s)).map(s=>JSON.parse(s))
    }
  }
  const roots=[path.join(t.app,'storage/logs'),...(t.resources?[path.join(t.resources.root,'logs')]:[])]
  const logsIn=roots.filter(d=>fs.existsSync(d)&&!fs.lstatSync(d).isSymbolicLink()).flatMap(d=>
    fs.readdirSync(d,{withFileTypes:true}).filter(f=>f.isFile()&&/^[a-z0-9_.-]+\.log$/i.test(f.name))
      .map(f=>path.join(d,f.name)))
  const p=logsIn.sort((a,b)=>fs.statSync(b).mtimeMs-fs.statSync(a).mtimeMs)[0]
  if(!p)return {region:t.region,reports,logged:false}
  const logs=fs.readFileSync(p,'utf8').slice(-110000)
  const last=logs.split(/\[\d{4}-\d{2}-\d{2} [\d:]+\] \w+\.ERROR:/).at(-1)
  return {region:t.region,reports,logged:true,sql:[...new Set([...last.matchAll(/SQLSTATE\[[0-9A-Z]{5}\]|(?:INSERT|UPDATE|DELETE) command denied|(?:table |into |update )\x60?([a-z_]{2,38})\x60/ig)].map(m=>m[1]??m[0]))].slice(0,6),
    type:last.match(/\b[A-Za-z]+(?:Exception|Error)\b/)?.[0],trace:[...new Set([...last.matchAll(/[\\/]([a-zA-Z]+\.php)\((\d+)\)/g)].map(m=>m[1]+':'+m[2]))].slice(0,14)}
}
export async function server(t,work,{origin='https://store.example.invalid',account='region',flags={},caps,events=[],enabled=true,budget,inspect=false}={}){
  const {pin,token}=marketRegistration(t,origin)
  if(caps)pin.feature_caps=caps
  if(events.length){
    assert.ok(events.every(e=>['inquiry.received','order.created'].includes(e)))
    pin.qa_events_enabled=pin.qa_events_accept=true
    pin.event_scopes={publish:{[primary(t)]:events}}
  }
  if(budget)pin.http_budget=budget
  pin.user=t.accounts[account].name
  const {args,options}=regionalRuntime(t,pin,'http',account,enabled)
  for(const [key,value] of Object.entries(flags)){
    assert.match(key,/^PC_[A-Z0-9_]+$/)
    assert.doesNotMatch(key,/^PC_(?:QA|REGION|DEPLOYMENT|PROCESS|RESOURCE|RELEASE|DOWNLOAD_HOST)/)
    assert.equal(typeof value,'string')
    options.env[key]=value
  }
  if(flags.PC_REQUEST_POLICY){
    assert.equal(account,'pc_claim')
    assert.equal(t.region,'intl')
    assert.equal(pin.database,'summon_mecha_step10_test')
    assert.equal(pin.environment,'testing')
    assert.deepEqual(Object.keys(JSON.parse(flags.PC_REQUEST_POLICY)),['test-a'])
    options.env.SCENE_REQUESTS_ENABLED='true'
    options.env.SCENE_PUBLICATION_V2='true'
    options.env.SCENE_WORKFLOW_ENABLED='true'
  }
  if(flags.PC_CALENDAR_MARKETS){
    assert.equal(t.region,'intl')
    assert.equal(flags.PC_CALENDAR_MARKETS,'test-a')
    assert.equal(account,'pc_trade')
    assert.equal(pin.database,'summon_mecha_step10_test')
    assert.equal(pin.environment,'testing')
    // 与项目 calendar.mjs 相同，只开放当前合成租赁档期。
    options.env.SCENE_RESERVATIONS_ENABLED='true'
  }
  const port=await reservePort()
  const child=spawn('php',[...args,'-S',loopback+':'+port,'-t','public',path.join(here,inspect?'inspect-router.php':'qa-router.php')],{...options,stdio:['ignore','ignore','pipe']})
  child.stderr.resume()
  const send=(path,method='GET',body='',headers={})=>local(port,path,{Host:host(t),Accept:'application/json',...headers},method,body)
  try{
    const probe='/internal/region/v1/readiness'
    let ready
    for(let i=0;i<60;i++){
      assert.equal(child.exitCode,null,'QA_HTTP')
      try{ready=await send(probe,'GET','',{Host:pin.ops_host,Authorization:'RegionProbe '+token});break}
      catch(e){if(e.code!=='ECONNREFUSED')throw e;await delay(100)}
    }
    const test=['py01_hook','pc_hookfail','pc_return'].includes(account)?undefined:(enabled?200:404)
    emit('http-'+t.region,{account,inspect,entry:['py01_hook','pc_hookfail','pc_return'].includes(account)?'region-payment-hook':'region-http',ready:ready?.status,flags:Object.keys(flags),markets:map[t.region]})
    if(test)assert.equal(ready?.status,test,'HTTP boot '+ready?.status+' '+ready?.text.slice(0,60))
    return await work({port,send,t,origin})
  }catch(error){
    emit("diagnostic",diagnosis(t))
    throw error
  }finally{
    if(child.exitCode===null&&!child.signalCode){const ended=once(child,'exit');child.kill();await ended}
  }
}
export function client(api,market=primary(api.t),lang='zh'){
  const jar=new Map()
  let csrf
  async function request(suffix,status=200,body,opts={}){
    const prefix='/pc-api/v1/'+market+'/'
    const url=prefix+suffix+(suffix.includes('?')?'&':'?')+'locale='+lang
    const method=opts.method??(body===undefined?'GET':'POST')
    const headers={...Object.fromEntries(jar.size?[['Cookie',[...jar.values()].join('; ')]]:[]),
      ...(method==='GET'?{}:{Origin:api.origin,'Content-Type':'application/json','X-CSRF-TOKEN':csrf||'',
      'Idempotency-Key':opts.key??randomUUID()}),...opts.headers}
    const via=opts.via??api
    assert.ok(via.t===api.t&&via.origin===api.origin,'same pinned instance')
    const form=Buffer.isBuffer(body)
    if(form){
      assert.equal(suffix,'attachments')
      assert.match(headers['Content-Type'],/^multipart\/form-data; boundary=qa-[0-9a-f-]+$/)
      headers['Content-Length']=body.length
    }
    const res=await via.send(url,method,body===undefined?'':form?body:JSON.stringify(body),headers)
    for(const item of res.headers['set-cookie']||[]){const pair=item.split(';')[0];jar.set(pair.split('=')[0],pair)}
    const json=res.text.startsWith('{')?JSON.parse(res.text):{}
    const key=suffix.split('?')[0].replace(/[a-f0-9-]{32,}/ig,'[ref]')
    if(status!==null)assert.equal(res.status,status,method+' '+market+'/'+key+' '+res.status+' '+(json.error?.code??'invalid'))
    if(json.data?.csrf_token)csrf=json.data.csrf_token
    if(json.meta){
      if(json.meta.market!==null||res.status<400)assert.equal(json.meta.market,market)
      assert.match(res.headers['cache-control'],/no-store/)
    }
    if(opts.raw)return {...res,json}
    if(res.status>=400)return json.error?.code??res.status
    return json.data
  }
  return request
}

export async function webBridge(zones,pages,work,site=siteTest){
  return site(async ws=>{
    const targets=Object.keys(zones).map(region=>({host:'pc-'+region+'.example.invalid',origin:ws.mockURL,markets:map[region]}))
    const file=path.join(ws.data,'pc-gateway.json')
    fs.writeFileSync(file,JSON.stringify({enabled:true,origin:ws.base,targets,pages}),{flag:'wx'})
    const log=[]
    const route=async(req,res)=>{
      const name=Object.keys(zones).find(r=>req.headers.host===host(zones[r].t))
      assert.ok(name,'unexpected region')
      const port=zones[name].port
      assert.ok(req.url.startsWith('/pc-api/v1/'))
      const parts=[]
      for await(const b of req)parts.push(b)
      const r=await local(port,req.url,req.headers,req.method,Buffer.concat(parts))
      log.push([name,req.method,req.url.split('?')[0],r.status])
      res.writeHead(r.status,r.headers)
      res.end(r.text)
    }
    ws.mountPC(async(req,res)=>{
      try{await route(req,res)}catch(e){log.push(['failed',e.name]);res.writeHead(503);res.end()}
    })
    await ws.start()
    const result=await browserSession({allowed:[ws.base],width:1440,height:960},async(page,_,context)=>{
      page.setDefaultTimeout(19000)
      const errors=[]
      page.on('pageerror',error=>errors.push(error.name))
      try{await work(page,ws.base,log,context)}finally{
        emit('browser-requests',{count:log.length,tail:log.slice(-9),errors})
      }
      assert.deepEqual(errors,[])
    })
    assert.deepEqual(result.errors,[])
    assert.ok(log.every(e=>e[0]!=='failed'))
    return {log,browser:result.browser,blocked:result.blocked}
  })
}
export async function choose(page,base,code,path='/services/rent/',mode='onsite'){
  const top=await page.goto(base+path,{waitUntil:'domcontentloaded'})
  assert.equal(top.status(),200)
  await page.locator('[data-pc-location]:visible').first().click()
  const dialog=page.locator('dialog.pc-area')
  const pick=dialog.locator('select')
  await pick.first().selectOption(code)
  await pick.last().selectOption(mode)
  page.once('dialog',d=>d.accept())
  await dialog.locator('.pc-area-list button').first().click()
  await dialog.waitFor({state:'detached'})
}
