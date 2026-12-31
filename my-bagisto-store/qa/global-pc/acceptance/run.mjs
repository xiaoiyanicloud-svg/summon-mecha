import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {createHash} from 'node:crypto'
import {execFileSync} from 'node:child_process'
import {fileURLToPath,pathToFileURL} from 'node:url'
import {basic,extraRoles} from './test-roles.mjs'
import {pinM,pinW} from './pin.mjs'

export const [source,website,out] = process.argv.slice(2,5).map(p=>fs.realpathSync(p))
assert.equal(path.basename(source),'my-bagisto-store')
assert.equal(path.basename(website),'summon-mecha-website')
assert.match(path.basename(out),/^audit-[a-z0-9-]+$/)
assert.equal(fs.readdirSync(out).length,0)
const specialist=Object.hasOwn(extraRoles,process.argv[5])
const variant=specialist&&process.argv[5]!=='specialist'
export const q = specialist ? fileURLToPath(new URL(variant?'./qa-'+process.argv[5]+'/':'./qa/',import.meta.url)) : path.join(source,'qa/global-pc')
export const qa = name=>import(pathToFileURL(path.join(q,name+'.mjs')))
export const sha = input=>createHash('sha256').update(input).digest('hex')
export const save=(id,value)=>{
  assert.match(id,/^[a-z0-9_-]+$/)
  fs.writeFileSync(path.join(out,id+'.json'),JSON.stringify(value,null,2)+'\n',{flag:'wx'})
}
export const emit=(key,data)=>{
  const line={at:new Date().toISOString(),key,data}
  fs.appendFileSync(path.join(out,'observations.ndjson'),JSON.stringify(line)+'\n')
  console.log(key,JSON.stringify(data)?.slice(0,260))
}
export function safeError(e){
  return {name:e.name,code:e.code,summary:String(e.message).split('\n')[0].replace(/(?:[0-9a-f]{32,}|[A-Za-z0-9_+=/.~-]{50,})/gi,'[redacted]').slice(0,180),
    stack:e.stack?.split('\n').filter(x=>x.trim().startsWith('at ')&&x.includes('.mjs:')).slice(0,5).map(x=>x.replace(/.*[\\/]/,''))}
}
const {withLab,cleanEnv,probe,phpEnv,takeOffline}=await qa('lab')
const {preparePair}=await qa('pair')
const {registration,deploy,legacy,withRegion,local}=await qa('regional')
const {marketRegistration,host}=await qa('entry')
const {php,runtime}=await qa('backend')
const {withWebsite}=await import(pathToFileURL(path.join(website,'_tools/global-pc-lab.mjs')))
const git=(cwd,...args)=>execFileSync('git',['--no-optional-locks',...args],{cwd,windowsHide:true,env:cleanEnv(),encoding:'utf8',maxBuffer:32e6}).trimEnd()
function verifyHead(repo,head){
  assert.equal(git(repo,'branch','--show-current'),'feature/global-pc-dual-region')
  assert.equal(git(repo,'rev-parse','HEAD'),head)
  git(repo,'diff','--exit-code','--quiet',head,'--','.')
  return head
}
const version={core:verifyHead(source,pinM),site:verifyHead(website,pinW),node:process.version,
  php:execFileSync('php',['-r','echo PHP_VERSION;'],{windowsHide:true,env:cleanEnv(),encoding:'utf8'})}
save('version',version)
emit('start',version)
const codeRoot=path.dirname(fileURLToPath(import.meta.url))
const artifactIndex=dir=>Object.fromEntries(fs.readdirSync(dir,{withFileTypes:true}).filter(file=>
  file.isFile()&&/^[-a-z0-9_]+\.(mjs|php)$/.test(file.name)).map(file=>file.name).sort()
  .map(name=>[name,sha(fs.readFileSync(path.join(dir,name)))]))
const inputs={entry:path.basename(process.argv[1]),profile:specialist?process.argv[5]:'base',runner:artifactIndex(codeRoot),qa:artifactIndex(q)}
save('qa-sources',inputs)
emit('runner',{entry:inputs.entry,profile:inputs.profile,digest:sha(JSON.stringify(inputs))})
export function hashes(repo,copy){
  const selected=repo===source ? ['app','bootstrap','config','database','lang','packages','public','resources','routes','tests','composer.json','composer.lock','artisan','phpunit.xml']:[]
  const files=git(repo,'ls-files','-z','--',...selected).split('\0').filter(name=>name&&!/^(?:public\/storage|bootstrap\/cache)(?:\/|$)/.test(name))
  assert.ok(files.length>300)
  const hash=createHash('sha256')
  for(const name of files.sort()){
    assert.doesNotMatch(name,/(^|\/)(?:\.{1,2}(?:\/|$)|\.env(?!\.example$))|\.(?:key|pem|sqlite|sql|pfx|p12)$/i)
    const content=fs.readFileSync(path.join(copy,name))
    const original=fs.readFileSync(path.join(repo,name))
    assert.ok(content.equals(original),'candidate differs: '+name)
    hash.update(name+'\0'+sha(content)+'\n')
  }
  return {files:files.length,sha256:hash.digest('hex')}
}
export async function siteTest(work){
  return withWebsite(async ws=>{
    const files=hashes(website,ws.site)
    assert.equal(files.files,ws.files)
    assert.equal(fs.existsSync(path.join(ws.site,'.env')),false)
    emit('website-copy',files)
    return work(ws)
  },website)
}
export function modules(t){
  const plan=fs.readFileSync(path.join(t.app,'packages/Webkul/Shop/src/Services/Region/RegionalModules.php'),'utf8')
  const all=[...plan.matchAll(/^        '([\w.]+)' => \[\s+'2026_12_30_\d+_/gm)].map(m=>m[1])
  const use=all.filter(n=>!n.startsWith('market.partners.')? (t.region==='intl'||(!n.startsWith('intl.')&&n!=='market.prices')):n==='market.partners.'+t.region)
  assert.equal(use.length,t.region==='cn'?46:53)
  return use
}
export function install(t,recheck=false){
  const pin=registration(t).pin
  const names=modules(t)
  const first=deploy(t,{...pin,modules:names})
  const audit={modules:first.modules}
  assert.deepEqual(Object.keys(first.modules),names)
  if(recheck){
    const again=deploy(t,{...pin,modules:names})
    assert.ok(names.every(n=>again.modules[n]==='verified'))
    audit.verified=names.length
    const forbidden='market.partners.'+(t.region==='cn'?'intl':'cn')
    audit[forbidden]=deploy(t,{...pin,modules:[forbidden]},null,true)
  }
  save('modules-'+t.region,audit)
  emit('installed-'+t.region,{count:names.length,verified:audit.verified})
}
export async function run(work){
  try{
    await withLab(async pair=>{
      for(const t of pair){
        const roles=['app','schema','region','pc_http','py01_hook','deploy','stock','events','staff','feed','catalog',...specialist?Object.keys({...basic,...extraRoles[process.argv[5]]}):[]]
        const checks=roles.map(role=>{
          const r=probe(t,phpEnv(t,role))
          assert.ok(r.ok,'identity '+t.region+' '+role+' '+r.code)
          assert.equal(r.identity.role,role)
          assert.equal(r.identity.region,t.region)
          assert.equal(r.identity.database,'summon_mecha_step10_test')
          return r.identity.fingerprint
        })
        assert.equal(new Set(checks).size,1)
        const {options:{env}}=runtime(t,'app')
        const guard=Object.fromEntries(['PAYMENT_GATEWAY','WECHAT_PAY_ENABLED','CORPORATE_PAY_ENABLED','QUEUE_CONNECTION','MAIL_MAILER','SKILL_DELIVERY_RETRY_EXECUTE','SKILL_DELIVERY_RETRY_SCAN'].map(k=>[k,env[k]]))
        emit('isolation-'+t.region,{fingerprint:checks[0],roles,guard})
      }
      const prepared=await preparePair(pair,source,[],['intl'])
      save('migration',prepared)
      assert.notEqual(prepared[0].identity.fingerprint,prepared[1].identity.fingerprint)
      for(const t of pair){
        const digest=hashes(source,t.app)
        assert.equal(fs.existsSync(path.join(t.app,'.env')),false)
        assert.equal(fs.existsSync(path.join(t.app,'bootstrap/cache/config.php')),false)
        emit('core-copy-'+t.region,digest)
      }
      try{
        await work(...pair)
      }catch(error){
        emit('before-teardown',safeError(error))
        const {diagnosis}=await import('./http.mjs')
        for(const t of pair)emit('last-'+t.region,diagnosis(t))
        throw error
      }
    })
    emit('closed',{stopped:true,clean:true})
  }catch(error){
    emit('failure',safeError(error))
    if(error.errors) for(const e of error.errors)emit('cause',safeError(e))
    process.exitCode=1
  }
}
export {php,runtime,registration,deploy,legacy,withRegion,local,marketRegistration,host,takeOffline}
