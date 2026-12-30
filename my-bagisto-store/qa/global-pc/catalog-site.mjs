import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { spawnSync } from 'node:child_process'
import { pathToFileURL, fileURLToPath } from 'node:url'
import { createHash } from 'node:crypto'
import { closedSite } from './portals.mjs'

const [site,mode]=process.argv.slice(2)
const {withWebsite,cleanEnv}=await import(pathToFileURL(path.resolve(site,'_tools/global-pc-lab.mjs')))
if (mode==='fixtures') {
  // 子进程只处理预检过的副本。禁止通过旧同步引擎发起真实拉取。
  const root=fs.realpathSync(process.env.PC_QA_ROOT)
  const dataDir=path.join(root,'data')
  const require=createRequire(import.meta.url)
  const guard=require(path.resolve(site,'_tools/global-pc-guard.cjs'))
  if(process.platform==='win32') for(const key of ['HOMEDRIVE','HOMEPATH','LOGONSERVER','USERDOMAIN','USERNAME','USERPROFILE']) delete process.env[key]
  guard.validate(process.env,process.cwd())
  assert.equal(process.cwd(),site)
  assert.equal(dataDir,process.env.DATA_DIR)
  globalThis.fetch=async()=>{throw new Error('SYNTHETIC_OFFLINE')}
  const {runSync,listHistory,rollback}=require(path.join(site,'server/catalog-sync.js'))
  const {validateProducts}=require(path.join(site,'server/product-schema.js'))
  const fixture=name=>path.join(site,'_tools','fixtures','main-catalog.'+name+'.json')
  const base=path.join(dataDir,'products.base.json')
  const sig=()=>createHash('sha256').update(fs.readFileSync(base)).digest('hex')
  const apply=(fixtureFile,dryRun=false)=>runSync({dataDir,source:'fixture',fixtureFile,dryRun})
  const dry=await apply(fixture('valid'),true)
  assert.ok(dry.ok && !dry.written && !fs.existsSync(base))
  const first=await apply(fixture('valid'))
  assert.ok(first.ok&&first.written&&first.count>0)
  const original=sig()
  const wrong=path.join(root,'output','events.json')
  fs.writeFileSync(wrong,JSON.stringify({data:{stream:'catalog.v1',items:[],complete:true},signature:'synthetic'}),{flag:'wx'})
  assert.equal(validateProducts({products:[]}),null)
  const empty=await apply(fixture('empty'))
  assert.equal(empty.code,'EMPTY_SOURCE')
  assert.equal(sig(),original)
  const protocol=await apply(wrong)
  assert.equal(protocol.code,'BAD_PAYLOAD')
  assert.equal(sig(),original)
  const offline=await runSync({source:'http',dataDir,url:'http://127.0.0.1:1/catalog'})
  assert.equal(offline.code,'FETCH_FAILED')
  assert.equal(sig(),original)
  const partial=await apply(fixture('partial'))
  assert.ok(partial.ok && partial.quarantined>0 && partial.history)
  assert.notEqual(sig(),original)
  assert.throws(()=>rollback(dataDir,partial.history),{code:'SYNC_BAD_NAME'})
  const snapshot=listHistory(dataDir).find(item=>item.name===path.basename(partial.history))
  assert.equal(snapshot.count,first.count)
  const back=rollback(dataDir,snapshot.name)
  assert.equal(first.count,back.count)
  assert.equal(sig(),original)
  console.log(JSON.stringify({dry:dry.written,valid:first.count,quarantined:partial.quarantined,
    empty:empty.code,wrong:protocol.code,offline:offline.code,original,restored:sig()}))
} else {
  await withWebsite(async lab=>{
    const {port}=lab.verify()
    const batch=JSON.parse(fs.readFileSync(path.join(lab.root,'.batch'),'utf8')).batch
    const guard=createRequire(import.meta.url)(path.join(lab.site,'_tools/global-pc-guard.cjs'))
    const env={...cleanEnv(),PC_QA_ROOT:lab.root,PC_QA_BATCH:batch,NODE_ENV:'test',DATA_DIR:lab.data,PORT:String(port),
      ADMIN_PASSWORD:lab.admin,IP_SALT:guard.synthetic(batch,'salt'),
      MAIN_AI_URL:lab.mockURL+'/ai',MAIN_CATALOG_URL:lab.mockURL+'/catalog',MAIN_MEDIA_BASE:lab.mockURL+'/media/',
      NOTIFY_WEBHOOK_URL:lab.mockURL+'/notify',LLM_BASE_URL:lab.mockURL+'/model',
      RECOMMEND_PROVIDER:'local',PRODUCTS_SYNC_ALLOW_APPLY:'0',PRODUCTS_OVERLAY:'0'}
    const proc=spawnSync(process.execPath,[fileURLToPath(import.meta.url),lab.site,'fixtures'],{
      env,cwd:lab.site,windowsHide:true,encoding:'utf8',timeout:30000})
    assert.equal(proc.status,0,proc.stderr.split('\n').slice(0,12).join('\n'))
    const report={legacy:JSON.parse(proc.stdout)}
    await lab.start()
    report.home=await closedSite(lab.base)
    assert.equal(lab.hits.filter(x=>x==='/catalog'||x.startsWith('/internal/')).length,0)
    report.hits=lab.hits
    console.log(JSON.stringify(report))
  },site)
}
