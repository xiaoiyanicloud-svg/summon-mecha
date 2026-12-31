import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {fileURLToPath} from 'node:url'
import {createHash} from 'node:crypto'
import {basic,extraRoles} from './test-roles.mjs'

// 只向专用脚本旁的新目录复制已核对的 QA 文件，在副本内加入精确的测试库权限清单。
const expected={
  "lab.mjs": "7af29d3fdf7da3d15c4370366674d08819bb8c007ba2643831781c4c33d47b4d",
  "preflight.php": "9a421812859f3155e2e5867702af294cbbf4817a6025e95050a773723c0419dd",
  "workspace.mjs": "f6eb905c9136c312394afeb7df77153fa5d9fd58922b64e85899760c8e375117",
  "workspace-router.php": "7275685abaa8340c234223d2d5c5e5ae4c7b6f91165b9c61cb677cba3e1fec57",
  "guard.php": "517f0aff95eff90df594d62950581e5d4a335e4a83f6d43d93cfe8e99582a288",
  "child.mjs": "b53b29fd25ae0c7e0cb2ecc251aeba64d7bff3eb67f5fb56dc773ab362749e12"
}
const [, ,root,mode]=process.argv
const src=fs.realpathSync(root)
assert.equal(path.basename(src),'global-pc')
assert.equal(path.basename(path.dirname(src)),'qa')
assert.equal(path.basename(path.dirname(path.dirname(src))),'my-bagisto-store')
assert.ok(Object.hasOwn(extraRoles,mode))
const here=path.dirname(fileURLToPath(import.meta.url))
assert.ok(!here.startsWith(path.dirname(path.dirname(src))))
const dest=path.join(here,mode==='specialist'?'qa':'qa-'+mode)
assert.ok(!fs.existsSync(dest))
const sha=value=>createHash('sha256').update(value).digest('hex')
const guard=['guard.php','child.mjs']
const input={}
for(const [name,hash] of Object.entries(expected)){
  input[name]=fs.readFileSync(path.join(src,name),'utf8').replaceAll('\r','')
  assert.equal(sha(input[name]),hash,name)
}
const roles={...basic,...extraRoles[mode]}
const names=Object.keys(roles)
const quote=x=>"'"+x+"'"
for(const [name,tables] of Object.entries(roles)){
  assert.match(name,/^pc_[a-z_]+$/)
  for(const [table,grants] of Object.entries(tables)){
    assert.match(table,/^[a-z_]+$/)
    assert.ok(['INSERT','UPDATE','INSERT, UPDATE'].includes(grants)||table==='jobs'&&name==='pc_notice'&&grants==='DELETE, INSERT, UPDATE')
  }
}
const joined=names.map(quote).join(', ')
const ui=names.filter(x=>['pc_finance','pc_dispatch','pc_bill','pc_cert','pc_cases','pc_bank','pc_enroll','pc_follow','pc_knowledge'].includes(x))
function modify(name,find,insert,count=1){
  const s=input[name]
  assert.equal(s.split(find).length-1,count,name+' anchor '+find)
  input[name]=s.replaceAll(find,insert)
}
const init=names.map(n=>"    ["+quote(n)+", 'SELECT'],\n").join('')
const sql=names.map(n=>"    } : role === "+quote(n)+" ? {\n"+
  Object.entries(roles[n]).map(([t,v])=>"      "+t+": "+quote(v)+",\n").join('')).join('')
const php=names.map(n=>"        "+quote(n)+" => [\n"+
  Object.entries(roles[n]).map(([t,v])=>"            "+quote(t)+" => ["+v.split(', ').map(quote).join(', ')+"],\n").join('')+
  "        ],\n").join('')
modify('lab.mjs',"    ['py01_hook', 'SELECT'],\n","    ['py01_hook', 'SELECT'],\n"+init)
modify('lab.mjs','    } : {}\n',sql+'    } : {}\n')
modify('lab.mjs',"'py01_hook']","'py01_hook', "+joined+"]")
modify('lab.mjs','    reserveDependencies(pair)',[
  '    for (const t of pair) {',
  "      for (const role of ['pc_http', 'py01_hook', "+joined+"]) {",
  '        const verified = probe(t, phpEnv(t, role))',
  "        requireFact(verified.ok, 'SPECIALIST_ID_' + role + '_' + verified.code)",
  '      }','    }','    reserveDependencies(pair)'
].join('\n'))
modify('preflight.php',"'py01_hook']","'py01_hook', "+joined+"]",2)
modify('preflight.php','        default => [],',php+'        default => [],')
modify('workspace.mjs',"assert.ok(['region', 'staff'].includes(account))",
  "assert.ok(['region', 'staff'].includes(account) || (t.region === 'intl' && !bridge && ["+ui.map(quote).join(',')+"].includes(account)))")
modify('workspace-router.php',"['region', 'staff']","['region', 'staff', "+ui.map(quote).join(', ')+"]")
fs.mkdirSync(dest)
for(const f of fs.readdirSync(src,{withFileTypes:true})){
  if(!f.isFile()||!/^[-a-z0-9_.]+\.(php|mjs)$/.test(f.name))continue
  const to=path.join(dest,f.name),from=path.join(src,f.name)
  assert.equal(fs.realpathSync(from),from)
  if(input[f.name]&&!guard.includes(f.name))fs.writeFileSync(to,input[f.name],{flag:'wx'})
  else fs.copyFileSync(from,to,fs.constants.COPYFILE_EXCL)
}
for(const p of guard)assert.equal(sha(fs.readFileSync(path.join(src,p))),sha(fs.readFileSync(path.join(dest,p))))
console.log(JSON.stringify({mode,roles:names,unchanged:guard}))
