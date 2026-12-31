import assert from 'node:assert/strict'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import {execFileSync} from 'node:child_process'
import {fileURLToPath} from 'node:url'
import {pinM,pinW} from './pin.mjs'

// 只读核对两个受检代码树，然后把跟踪的脚本放入工作区之外的新临时目录。这里不启动服务。
const folder=fs.realpathSync(path.dirname(fileURLToPath(import.meta.url)))
const base=fs.realpathSync(path.resolve(folder,'../../../../'))
const site=fs.realpathSync(process.argv[2])
assert.equal(path.relative(base,folder).replaceAll('\\','/'),'my-bagisto-store/qa/global-pc/acceptance')
assert.ok(!process.env.NODE_OPTIONS&&!process.env.NODE_PATH&&!process.env.PC_QA_VENDOR_SLOT)
const git=(cwd,...args)=>execFileSync('git',['--no-optional-locks',...args],{cwd,windowsHide:true,encoding:'utf8',maxBuffer:10e6}).trimEnd()
function verify(repo,target){
  assert.match(target,/^[a-f0-9]{40}$/)
  assert.equal(git(repo,'branch','--show-current'),'feature/global-pc-dual-region')
  assert.equal(git(repo,'status','--porcelain=v1','--untracked-files=normal'),'')
  const real=git(repo,'rev-parse','HEAD')
  assert.match(real,/^[a-f0-9]{40}$/)
  git(repo,'merge-base','--is-ancestor',target,real)
  const paths=git(repo,'diff','--name-only','--no-renames','-z',target,real,'--').split('\0').filter(Boolean)
  if(repo===site)assert.deepEqual(paths,[])
  for(const name of paths)assert.match(name,/^(?:docs\/global-pc\/|my-bagisto-store\/qa\/global-pc\/acceptance\/)/)
  return real
}
const headM=verify(base,pinM),headW=verify(site,pinW)
// Windows 的 8.3 临时路径可能含 ~，PHP -d 会把 auto_prepend_file 截断。传完整物理路径。
const temp=fs.realpathSync.native(os.tmpdir())
for(const repo of [base,site])assert.ok(!temp.startsWith(repo))
const names=git(folder,'ls-files','-z','--','.').split('\0').filter(n=>/^[a-z0-9_-]+\.(?:mjs|php)$/.test(n))
assert.ok(names.includes('stage.mjs')&&names.includes('run.mjs')&&names.includes('pin.mjs'))
const work=fs.realpathSync(fs.mkdtempSync(path.join(temp,'regional-acceptance-')))
for(const name of names){
  const src=path.join(folder,name)
  assert.ok(fs.lstatSync(src).isFile())
  assert.equal(fs.realpathSync(src),src)
  if(!['prepare-local.mjs','pin.mjs'].includes(name)){
    const code=fs.readFileSync(src,'utf8').replaceAll('\r\n','\n')
    fs.writeFileSync(path.join(work,name),code,{flag:'wx'})
  }
}
fs.writeFileSync(path.join(work,'pin.mjs'),"export const pinM = '"+headM+"'\nexport const pinW = '"+headW+"'\n",{flag:'wx'})
console.log(JSON.stringify({work,headM,headW,baseline:{pinM,pinW},started:false}))
