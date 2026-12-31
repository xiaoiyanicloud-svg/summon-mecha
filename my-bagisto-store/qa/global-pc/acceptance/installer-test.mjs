import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {execFileSync} from 'node:child_process'
import {fixture} from './http.mjs'
import {emit,save,source,sha,out} from './run.mjs'

export function installation(t){
  const blob='169e7acede9f067fef767956896d37e7f7f9656b'
  const prior=execFileSync('git',['--no-optional-locks','cat-file','blob',blob],{cwd:source,windowsHide:true,maxBuffer:8192})
  const name=path.join(out,'installer-prior.txt')
  fs.writeFileSync(name,prior,{flag:'wx'})
  const old=fixture(t,'installer','prior',{dir:path.basename(out)})
  const current=fixture(t,'installer','matrix')
  const changed=[]
  for(const group of ['ready','missing'])for(const key of Object.keys(old[group])){
    if(old[group][key]!==current[group][key])changed.push(group+'/'+key)
  }
  save('installation-routing',{blob,source:sha(prior),old,current,changed})
  emit('installer-comparison',{checks:22,changed,ready:current.ready.receipt,missing:current.missing.receipt})
  assert.deepEqual(changed,['ready/receipt','missing/receipt','missing/receiptAjax'])
  assert.equal(old.ready.receipt,'/admin')
  assert.equal(current.ready.receipt,'business')
  assert.equal(current.ready.installer,'/admin')
  assert.equal(current.missing.installer,'business')
  assert.equal(current.missing.receipt,'/install')
  assert.equal(current.missing.receiptAjax,'/install')
}
