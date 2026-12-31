import assert from 'node:assert/strict'
import path from 'node:path'
import fs from 'node:fs'
import {pathToFileURL} from 'node:url'
import {source,q,out,emit,save,safeError,sha} from './run.mjs'

// 沿用原专项数据、浏览器、权限、断言和清理。追加双库指纹，管理后台补测三个宽度。
const name=process.argv[5]
assert.ok(['admin-shell','admin-tabs','admin-exchange','admin-matrix','admin-exports','events','catalog-recovery','catalog-assets',
  'catalog-publication','catalog-stream','catalog-links','pricing','partners','listings','calendar','recovery','resources','entry'].includes(name))
assert.equal(q,path.join(source,'qa/global-pc'))
const dir=path.join(out,'upstream')
fs.mkdirSync(dir)
const entry=path.join(dir,name+'.mjs')
const snapshot={}
for(const f of fs.readdirSync(q,{withFileTypes:true})){
  if(!f.isFile()||!/^[-a-z0-9_.]+\.(php|mjs)$/.test(f.name))continue
  const p=path.join(q,f.name)
  assert.equal(fs.realpathSync(p),p)
  const bytes=fs.readFileSync(p)
  snapshot[f.name]=sha(bytes)
  const dest=path.join(dir,f.name)
  if(dest===entry){
    const original=bytes.toString('utf8')
    let mod=original.replace("from './pair.mjs'","from './verify-pair.mjs'")
    assert.notEqual(original,mod)
    if(name==='admin-shell'){
      const sequence="[['zh_CN', 1440], ['en', 1024], ['ja', 720], ['zh_CN', 375]]"
      assert.equal(mod.split(sequence).length,2)
      mod=mod.replace(sequence,"[['en', 1920], ['ja', 1280], ['zh_CN', 360], ..."+sequence+"]")
    }
    fs.writeFileSync(dest,mod,{flag:'wx'})
  }else fs.writeFileSync(dest,bytes,{flag:'wx'})
}
save('suite-files',{name,snapshot})
const root=new URL('./run.mjs',import.meta.url).href
const inspected=[
  'import assert from "node:assert/strict"',
  'import { preparePair as original } from "./pair.mjs"',
  'import { probe, phpEnv } from "./lab.mjs"',
  'import { source, hashes, emit } from '+JSON.stringify(root),
  'export async function preparePair(targets,real,files,blank=[]) {',
  '  assert.equal(real,source)',
  '  assert.deepEqual(files,[])',
  '  const result=await original(targets,real,files,blank)',
  '  for(const t of targets){',
  '    const online=probe(t,phpEnv(t,"app"))',
  '    assert.ok(online.ok&&online.identity.database==="summon_mecha_step10_test"&&online.identity.region===t.region)',
  '    emit("core-copy-"+t.region,{...hashes(real,t.app),fingerprint:online.identity.fingerprint})',
  '  }',
  '  return result',
  '}'
].join('\n')
fs.writeFileSync(path.join(dir,'verify-pair.mjs'),inspected,{flag:'wx'})
// 恢复演练含另一个独立的临时实例对，禁止借用同一份依赖槽。
if(name==='recovery')delete process.env.PC_QA_VENDOR_SLOT
process.argv=[process.argv[0],entry,source,out]
try{
  emit('native',{name,entry:sha(fs.readFileSync(entry)),source:snapshot[name+'.mjs']})
  await import(pathToFileURL(entry))
  assert.ok(!process.exitCode)
  const proof=[]
  for(const folder of fs.readdirSync(out,{withFileTypes:true})){
    if(!folder.isDirectory()||folder.name==='upstream')continue
    const base=path.join(out,folder.name)
    assert.equal(fs.realpathSync(base),base)
    for(const file of fs.readdirSync(base,{withFileTypes:true})){
      if(!file.isFile()||!/^[-a-zA-Z0-9_.]+\.(json|jpg|png)$/.test(file.name))continue
      const bytes=fs.readFileSync(path.join(base,file.name))
      const summary={}
      if(file.name.endsWith('.json')){
        const data=JSON.parse(bytes.toString('utf8'))
        for(const [k,v] of Object.entries(data)){
          if(!/^[a-z][a-zA-Z0-9_-]{0,27}$/.test(k))continue
          if(Array.isArray(v))summary[k]={count:v.length}
          else if(['boolean','number'].includes(typeof v))summary[k]=v
          else if(v&&typeof v==='object')summary[k]={keys:Object.keys(v).length}
        }
      }
      proof.push({file:file.name,bytes:bytes.length,sha256:sha(bytes),summary})
      if(file.name.endsWith('.json'))emit('native-'+file.name,summary)
    }
  }
  assert.ok(proof.some(x=>x.file.endsWith('.json')))
  save('native-proof',proof)
  emit('closed',{suite:name,stopped:true,clean:true})
}catch(e){
  emit('failure',safeError(e))
  process.exitCode=1
}
