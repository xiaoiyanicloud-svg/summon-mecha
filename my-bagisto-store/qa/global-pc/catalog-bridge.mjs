import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import path from 'node:path'
import http from 'node:http'
import { spawn } from 'node:child_process'
import { createInterface } from 'node:readline'
import { once } from 'node:events'
import { setTimeout as delay } from 'node:timers/promises'
import { here, reservePort } from './lab.mjs'
import { php } from './backend.mjs'
import { registration, regionalRuntime } from './regional.mjs'
import { region } from './staff.mjs'

const router=path.join(here,'catalog-stream.php')
const check=(t,data={})=>php(t,'schema','catalog-proof.php',[],data).result
const cursor=(data,consumer='receiver')=>data.cursors.find(row=>row.consumer===consumer)
const key=()=>randomBytes(32).toString('hex')
const channels={CN:{request:key(),reply:key()},INTL:{request:key(),reply:key()}}
const host='ops-cn.example.invalid'
function runtime(t,serve=false,consume=true) {
  const {pin}=registration(t)
  const account=serve?'feed':'catalog'
  const role=serve?'http':'worker'
  const run=regionalRuntime(t,{...pin,role,user:t.accounts[account].name},role,account)
  Object.assign(run.options.env,{
    PC_CATALOG_INTERNAL:String(serve),PC_CATALOG_WORKER:String(!serve),
    PC_CATALOG_FEED:String(consume),PC_CATALOG_CONSUME:String(consume),
    PC_CATALOG_SERVICE:JSON.stringify({environment:'testing',host,publisher:'CN',
      channels:serve?channels:{[region(t)]:channels[region(t)]}})
  })
  return run
}

async function service(cn,work,open=true) {
  const {args,options}=runtime(cn,true,open)
  const port=await reservePort()
  const child=spawn('php',[...args,'-S','127.0.0.1:'+port,'-t','public',router],
    {...options,stdio:['ignore','ignore','pipe']})
  child.stderr.resume()
  const send=([dest,uri,data,headers],extra={})=>new Promise((resolve,reject)=>{
    assert.equal(dest,host)
    assert.ok(['/internal/region/v1/catalog/releases','/internal/region/v1/catalog/receipts'].includes(uri))
    const get=uri.endsWith('releases')
    const req=http.request({hostname:'127.0.0.1',port,method:get?'GET':'POST',
      path:get?uri+'?'+new URLSearchParams(data):uri,timeout:12000,agent:false,
      headers:{Host:host,Accept:'application/json',...headers,...(get?{}:{'Content-Type':'application/json'}),...extra}},res=>{
      let text=''
      res.setEncoding('utf8')
      res.on('data',x=>{text+=x})
      res.on('end',()=>{
        try { resolve({status:res.statusCode,cache:res.headers['cache-control'],packet:text?JSON.parse(text):{}}) }
        catch { reject(new Error('WIRE_FORMAT '+res.statusCode)) }
      })
    })
    req.on('error',reject)
    req.on('timeout',()=>req.destroy(new Error('TIMEOUT')))
    req.end(get?undefined:JSON.stringify(data))
  })
  try {
    let ready=false
    for(let i=0;i<60;i++) {
      const ping=await send([host,'/internal/region/v1/catalog/releases',{consumer:'INTL'},{}])
        .catch(e=>{if(e.code!=='ECONNREFUSED')throw e})
      if(ping) { assert.equal(ping.status,404,'no unsigned access');ready=true;break }
      await delay(100)
    }
    assert.ok(ready)
    await work(send)
  } finally {
    if(child.exitCode===null && !child.signalCode) {
      const ended=once(child,'exit')
      child.kill()
      await ended
    }
  }
}
async function worker(t,bridge,consume=true,error=null,config={}) {
  const {args,options}=runtime(t,false,consume)
  if(config.scan)options.env.PC_CATALOG_RESCAN=config.scan
  if(config.empty)options.env.PC_CATALOG_EMPTY_APPROVAL=config.empty
  const proc=spawn('php',[...args,router],{...options,stdio:'pipe',timeout:85000})
  proc.stderr.resume()
  proc.stdin.on('error',()=>{})
  const ended=once(proc,'exit')
  const lines=createInterface({input:proc.stdout})
  let last
  try {
    for await (const line of lines) {
      let msg
      try { msg=JSON.parse(line) } catch { throw new Error('WORKER_FORMAT') }
      if(!msg.call) {last=msg;continue}
      const result=await bridge(msg.call)
      if(result===null) {proc.kill();await ended;return 'crashed'}
      proc.stdin.write(JSON.stringify(result)+'\n')
    }
    const [status]=await ended
    assert.equal(status,error?1:0,JSON.stringify(last))
    if(error) { assert.equal(last.error,error,JSON.stringify(last));return error }
    assert.ok(last.ok)
    return last.result
  } finally {
    if(proc.exitCode===null&&!proc.signalCode) {proc.kill();await ended}
  }
}
const normal=send=>async call=>{
  const {status,cache,packet}=await send(call)
  assert.equal(status,200,call[1]+' '+status+' '+(packet.error??''))
  assert.match(cache,/no-store/)
  assert.doesNotMatch(JSON.stringify(packet),/customer|release_note|aggregate_id|seller_id|price|source_key|stock|admin_id/i)
  return packet
}

export { check, cursor, service, worker, normal }
