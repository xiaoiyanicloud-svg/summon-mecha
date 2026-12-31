import assert from 'node:assert/strict'
import {execFileSync} from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import {pathToFileURL} from 'node:url'
import {out,source,website,sha,save,hashes,emit,safeError,q,qa,php,install} from './run.mjs'
const phpOld='f99644e29e330c30bb822801a86a20de80cac7bd'
const webOld='867bf4e74463488a676cfb75726a7984e290dbac'
const {readProfile,compareProfiles}=await qa('compare-load')
const {withLab,probe,phpEnv,cleanEnv}=await qa('lab')
const {copyBackend}=await qa('backend')
const {testLegacy}=await qa('profile')
const asURL=file=>pathToFileURL(file).href
const legacyTool=fs.readFileSync(path.join(q,'previous.mjs'),'utf8')
const meta={mode:process.argv[5],before:{php:phpOld,web:webOld},tools:{previous:sha(legacyTool)}}
const git=(cwd,...args)=>execFileSync('git',['--no-optional-locks',...args],{cwd,windowsHide:true,env:cleanEnv(),maxBuffer:32e6})

// 原库只读。原回退工具在本批副本核对基准版本每个文件，配置与依赖仍使用同一批隔离约束。
async function originalTool(){
  const prior='6cd1754724e56af448fe1ff84e3c387c2480d4c2'
  assert.equal(legacyTool.split(prior).length,2)
  const oldSource=legacyTool.replace(prior,phpOld).replace("'./lab.mjs'",JSON.stringify(asURL(path.join(q,'lab.mjs'))))
  const dest=path.join(out,'legacy-php.mjs')
  fs.writeFileSync(dest,oldSource,{flag:'wx'})
  return (await import(asURL(dest))).previous
}

async function serverPass(id,initial){
  const dir=path.join(out,id)
  fs.mkdirSync(dir)
  const persist=(k,v)=>{
    assert.match(k,/^[\w-]+$/)
    fs.writeFileSync(path.join(dir,k+'.json'),JSON.stringify(v),{flag:'wx'})
  }
  await withLab(async pair=>{
    const [cn]=pair
    const entries=pair.map(t=>['app','schema','region'].map(name=>{
      const result=probe(t,phpEnv(t,name))
      assert.ok(result.ok&&result.identity.region===t.region&&result.identity.database==='summon_mecha_step10_test')
      return result.identity.fingerprint
    }))
    assert.ok(entries.every(x=>new Set(x).size===1))
    assert.notEqual(entries[0][0],entries[1][0])
    emit(id+'-identity',entries.map(x=>x[0]))
    copyBackend(cn,source)
    emit(id+'-copy',hashes(source,cn.app))
    if(initial){
      const previous=await originalTool()
      const info=previous(cn,source)
      assert.equal(info.ref,phpOld)
      emit(id+'-pinned',{commit:info.ref,files:info.files,added:info.added.length,replaced:info.replaced.length})
      persist('build',info)
    }
    assert.ok(!fs.existsSync(path.join(cn.app,'.env'))&&!fs.existsSync(path.join(cn.app,'bootstrap/cache/config.php')))
    const migration=php(cn,'schema','migrate.php')
    assert.equal(migration.identity.region,'cn')
    assert.equal(migration.identity.fingerprint,entries[0][0])
    persist('schema',migration)
    if(!initial)install(cn)
    persist('inventory',php(cn,'app','profile.php',['inventory']).values)
    const result=await testLegacy(cn,persist)
    emit(id+'-profile',{summary:result.summary,resume:result.resumeMs,failures:result.failures})
    assert.deepEqual(result.failures,[])
  })
  return readProfile(dir)
}

// 临时站点的工具与原来一致，仅在本批目录中选择指定版本的应用文件。
export function rebuild(ws,initial){
  ws.verify()
  const {site,root}=ws
  assert.equal(fs.realpathSync(site),path.join(fs.realpathSync(root),'site'))
  emit('web-copy',hashes(website,site))
  if(!initial)return
  const omit=p=>/^(?:docs|_tools)\//.test(p)
  const list=git(website,'ls-tree','-rz',webOld).toString().split('\0').filter(Boolean)
  const old=new Map()
  for(const line of list){
    const [,blob,p]=line.match(/^100(?:644|755) blob ([0-9a-f]{40})\t(.+)$/)||[]
    assert.ok(p&&!path.isAbsolute(p))
    if(omit(p))continue
    assert.doesNotMatch(p,/(^|\/)(?:\.{1,2}(?:\/|$)|\.env(?!\.example$))|[\\:]|\.(?:key|pem|sqlite|sql|pfx|p12|jsonl)$/i)
    old.set(p,blob)
  }
  assert.ok(old.has('index.html')&&old.has('server/index.js'))
  const held=path.join(root,'holding-web')
  fs.mkdirSync(held)
  let replaced=0,added=0,retained=0
  const current=git(website,'ls-files','-z').toString().split('\0').filter(p=>p&&!omit(p))
  assert.ok([...old.keys()].every(k=>current.includes(k)))
  const matches=(v,id)=>git(website,'hash-object','--no-filters','--',v).toString().trim()===id
  for(const p of current){
    const sourceFile=path.join(site,p),dest=path.join(held,p)
    assert.ok(fs.realpathSync(sourceFile)===sourceFile&&sourceFile.startsWith(site+path.sep))
    assert.ok(fs.lstatSync(sourceFile).isFile()&&fs.lstatSync(sourceFile).nlink===1)
    const blob=old.get(p)
    if(blob&&matches(sourceFile,blob)){retained++;continue}
    fs.mkdirSync(path.dirname(dest),{recursive:true})
    assert.ok(fs.realpathSync(path.dirname(dest)).startsWith(held)&&dest.startsWith(held+path.sep)&&!fs.existsSync(dest))
    fs.renameSync(sourceFile,dest)
    if(!blob){added++;continue}
    fs.writeFileSync(sourceFile,git(website,'cat-file','blob',blob),{flag:'wx'})
    assert.ok(matches(sourceFile,blob))
    replaced++
  }
  assert.equal(retained+replaced,old.size)
  emit('web-pinned',{commit:webOld,retained,replaced,added})
  ws.verify()
}
async function webPass(id,initial){
  const driver=fs.readFileSync(path.join(website,'_tools/global-pc-load.mjs'),'utf8')
  meta.tools.website=sha(driver)
  const target=path.join(out,id)
  fs.mkdirSync(target)
  const entry=path.join(out,id+'.mjs')
  const bridge=asURL(path.join(website,'_tools/global-pc-lab.mjs'))
  const args=[website,q,target]
  const mod=driver.replace("'./global-pc-lab.mjs'",JSON.stringify(bridge))
    .replace('process.argv.slice(2)',JSON.stringify(args))
    .replace('await withWebsite(async ({ base, start, restart, admin, hits }) => {',
      'await withWebsite(async ws => {\n  globalThis.__auditChooseBuild(ws,'+initial+');\n  const { base, start, restart, admin, hits }=ws')
  assert.ok(mod.includes('__auditChooseBuild')&&!mod.includes('process.argv.slice(2)'))
  fs.writeFileSync(entry,mod,{flag:'wx'})
  globalThis.__auditChooseBuild=rebuild
  try{await import(asURL(entry))}finally{delete globalThis.__auditChooseBuild}
  const dirs=fs.readdirSync(target)
  assert.equal(dirs.length,1)
  const result=readProfile(path.join(target,dirs[0]))
  emit(id+'-profile',{summary:result.summary,resume:result.resumeMs,failures:result.failures})
  assert.deepEqual(result.failures,[])
  return result
}
try{
  const mode=process.argv[5]
  assert.ok(['web','php'].includes(mode))
  const pass=mode==='web'?webPass:serverPass
  const before=await pass('old',true)
  const after=await pass('off',false)
  const result=compareProfiles(before,after)
  const alerts=Object.keys(result).filter(k=>result[k].provisionalAlert)
  save('comparison',{meta,before,after,result,alerts})
  emit('comparison',{result,alerts})
  if(alerts.length)process.exitCode=1
  emit('closed',{stopped:true,clean:true})
}catch(e){emit('failure',safeError(e));process.exitCode=1}
