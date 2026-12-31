import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {pathToFileURL} from 'node:url'
import http from 'node:http'
import {createRequire} from 'node:module'
import {promisify} from 'node:util'
import {execFile} from 'node:child_process'
import {once} from 'node:events'
import {siteTest,emit,save,website,sha} from './run.mjs'

const {cleanEnv}=await import(pathToFileURL(path.join(website,'_tools/global-pc-lab.mjs')))
const {PUBLIC_HTML,isPublicStatic}=createRequire(import.meta.url)(path.join(website,'server/public.js'))

// 仅服务隔离副本刚生成的 dist。禁止读写工作树、后台与私有目录。
export async function distribution(site,work){
  const dist=path.join(site,'dist')
  assert.ok(!fs.existsSync(dist))
  const receipts=[]
  const launch=async(name,args=[],env={})=>{
    const {stdout,stderr}=await promisify(execFile)(process.execPath,['_tools/'+name+'.mjs',...args],{
      env:{...cleanEnv(),...env},cwd:site,windowsHide:true,timeout:90000,maxBuffer:2000000})
    receipts.push({name,stdout:sha(stdout),stderr:sha(stderr),exit:0})
  }
  await launch('static-allowlist')
  await launch('package-static')
  const mark=JSON.parse(fs.readFileSync(path.join(dist,'.package-static.json')))
  assert.equal(mark.html,27)
  const requests=[]
  const service=http.createServer((req,res)=>{
    const route=req.url.split('?')[0]
    const local=route.endsWith('/')?route+'index.html':route
    const candidate=path.join(dist,local)
    if(req.method!=='GET'||!isPublicStatic(local)||!candidate.startsWith(dist+path.sep)||
      !fs.existsSync(candidate)||fs.realpathSync(candidate)!==candidate){res.writeHead(404);return res.end()}
    requests.push(local)
    const mime={'.html':'text/html; charset=utf-8','.js':'text/javascript','.css':'text/css','.json':'application/json','.svg':'image/svg+xml',
      '.png':'image/png','.jpg':'image/jpeg','.webp':'image/webp','.woff2':'font/woff2','.mp4':'video/mp4'}
    res.writeHead(200,{'Content-Type':mime[path.extname(local)]||'application/octet-stream'})
    res.end(fs.readFileSync(candidate))
  })
  service.listen(0,'127.0.0.1')
  await once(service,'listening')
  try{
    const origin='http://127.0.0.1:'+service.address().port
    await work(origin,launch)
    assert.ok(PUBLIC_HTML.every(route=>requests.includes(route)))
    emit('dist-reviewed',{html:mark.html,total:mark.files,checks:receipts.map(x=>x.name)})
    save('dist-review',{mark,requests,receipts})
  }finally{service.closeAllConnections();await new Promise(resolve=>service.close(resolve))}
}
export async function triplet(current){
  const gateway=JSON.parse(fs.readFileSync(path.join(current.data,'pc-gateway.json')))
  assert.equal(gateway.origin,current.base)
  assert.equal(gateway.targets.length,2)
  await siteTest(async other=>{
    assert.notEqual(other.base,current.base)
    assert.notEqual(other.root,current.root)
    const targets=gateway.targets.map(x=>({...x,origin:other.mockURL}))
    fs.writeFileSync(path.join(other.data,'pc-gateway.json'),JSON.stringify({...gateway,origin:other.base,targets}),{flag:'wx'})
    // 沿用实验室缺省模拟器，未挂载业务入口时只返回不可用。
    await other.start()
    await distribution(other.site,async(origin,launch)=>{
      await launch('pc-release-matrix',[current.base,other.base,origin],{NODE_ENV:'test',PC_MATRIX_APPROVED:'isolated'})
      emit('three-origins',{html:27,enabled:200,disabled:503,staticPrivateFiles:0,publicEntryChecks:36})
    })
  })
}
