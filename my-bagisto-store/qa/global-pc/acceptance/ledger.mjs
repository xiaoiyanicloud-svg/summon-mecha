import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {createHash} from 'node:crypto'
import {fileURLToPath} from 'node:url'

// 只汇编已结束的轮次。每个临时目录的原始输出和哈希保留在本机，仓库使用经过筛选的资料。
const root=path.dirname(fileURLToPath(import.meta.url))
const label=process.argv[2]
assert.match(label,/^[a-z0-9_-]+$/)
const results=path.join(root,'review-'+label)
assert.ok(!fs.existsSync(results))
const hash=b=>createHash('sha256').update(b).digest('hex')
const read=f=>fs.readFileSync(path.join(root,f))
const json=f=>JSON.parse(read(f).toString().trim().replace(/^\ufeff/,''))
const inputs=json('receipts-'+label+'.json')
const output=(n,v)=>fs.writeFileSync(path.join(results,n+'.json'),JSON.stringify(v,null,2)+'\n',{flag:'wx'})
const redact=(k,v)=>{
  if(/^(?:email|phone|contact|password|identifier|cookie|csr[f_].*|secret|credentials?|session_id|authorization|owner_proof|ownership_proof|signed_url|token|ticket|binding_id|serial|device_did|raw|location_header|bank_account|recipient|guest_key)$/i.test(k)&&v!=null)return '[omitted]'
  if(typeof v==='string')return v.replace(/[\w+.-]+@[\w.-]+\.\w+/g,'[synthetic email]')
    .replace(/(?:[a-z]:[\\/]|\/(?:users|tmp)\/)[^\s"]+/gi,'[local path]')
    .replace(/(?:[?&](?:code|ticket|token|signature|state|key)=)[^&\s]*/gi,'[omitted]')
    .replace(/[A-Za-z0-9+/_]{80,}={0,2}/g,'[omitted]')
  return v
}
const sanitize=o=>JSON.parse(JSON.stringify(o,redact))
const list=[]
fs.mkdirSync(results)
for(const [id,exit,command] of inputs){
  assert.match(id,/^[-0-9a-z]+$/)
  const dir='audit-'+id,logs=dir+'/observations.ndjson'
  const log=read(id==='base1'?'base1.stderr-sample.txt':id+'.out')
  if(id!=='p00-site')assert.equal(read(id+'.out.exit').toString().trim(),String(exit))
  const entry={id,command,exit,logSha256:hash(log)}
  if(fs.existsSync(path.join(root,logs))){
    const rows=read(logs).toString('utf8').trim().split('\n').map(s=>JSON.parse(s))
    const start=rows.find(r=>r.key==='start')?.data??json(dir+'/version.json')
    const copies=rows.filter(r=>/^core-copy|^website-copy/.test(r.key))
    const art=fs.readdirSync(path.join(root,dir),{withFileTypes:true})
      .filter(f=>f.isFile()&&/^[a-zA-Z0-9_.-]+\.(?:json|jpg|png|ndjson)$/.test(f.name))
      .map(f=>({file:f.name,sha256:hash(read(dir+'/'+f.name))}))
    Object.assign(entry,{began:rows[0].at,ended:rows.at(-1).at,version:start,copies:copies.map(({key,data})=>[key,data.sha256]),
      stopped:rows.find(r=>r.key==='closed')?.data?.stopped,artifacts:art.length})
    output(id,sanitize({id,version:start,observations:rows,manifest:art}))
  }else if(id==='base1'){
    entry.version=json(dir+'/version.json')
    entry.logSource='stderr excerpt'
    output(id,{version:entry.version,error:log.toString('utf8')})
  }else if(/^p00-|guard|special/.test(id)){
    const original=json(id+'.out')
    output(id,sanitize(original))
  }
  list.push(entry)
}
output('runs',sanitize(list))
console.log({total:list.length,nonzero:list.filter(x=>x.exit!==0).map(x=>x.id),withoutStart:list.filter(x=>!x.version).map(x=>x.id)})
