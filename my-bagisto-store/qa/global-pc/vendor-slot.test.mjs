import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { tmpdir } from 'node:os'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { checkDependencies, reserveDependencies, returnDependencies, useDependencies } from './vendor-slot.mjs'

test('two exclusive physical copies, tampering and stale source rejected before use', () => {
  const temp = fs.realpathSync(tmpdir())
  const root = fs.mkdtempSync(path.join(temp,'summon-pc-'))
  const batch = randomBytes(16).toString('hex')
  const run = (...args) => execFileSync(process.execPath, [fileURLToPath(new URL('./vendor-slot.mjs',import.meta.url)),...args],
    { encoding:'utf8',windowsHide:true,stdio:['ignore','pipe','pipe'] }).trim()
  const vendor = path.join(root,'vendor')
  const make = (x, data) => fs.writeFileSync(x,data,{flag:'wx'})
  let key
  try {
    fs.mkdirSync(vendor)
    make(path.join(root,'.batch'),batch)
    make(path.join(vendor,'sample.txt'),'sample')
    const pair = ['cn','intl'].map(region => {
      const app = path.join(root,region,'app')
      fs.mkdirSync(app,{recursive:true})
      return { root, batch, region, app }
    })
    key = run('create',root)
    process.env.PC_QA_VENDOR_SLOT = key
    reserveDependencies(pair)
    assert.throws(() => reserveDependencies(pair))
    assert.throws(() => run('dispose',key))
    for (const t of pair) {
      assert.equal(useDependencies(t,vendor),false)
      fs.cpSync(vendor,path.join(t.app,'vendor'),{recursive:true})
      checkDependencies(t)
    }
    make(path.join(pair[0].app,'vendor','.env'),'synthetic')
    assert.throws(() => checkDependencies(pair[0]))
    checkDependencies(pair[1])
    fs.unlinkSync(path.join(pair[0].app,'vendor','.env'))
    returnDependencies(pair)
    reserveDependencies(pair)
    fs.writeFileSync(path.join(vendor,'sample.txt'),'edited')
    assert.throws(() => useDependencies(pair[0],vendor),/VENDOR_SOURCE_CHANGED/)
    fs.writeFileSync(path.join(vendor,'sample.txt'),'sample')
    const file = path.join(temp,'sm-qa-vendor-'+key,'cn','sample.txt')
    assert.equal(fs.realpathSync(file),file)
    fs.writeFileSync(file,'edited')
    assert.throws(() => useDependencies(pair[0],vendor),/VENDOR_COPY_CHANGED/)
    fs.writeFileSync(file,'sample')
    for (const t of pair) assert.equal(useDependencies(t,vendor),true)
    make(path.join(pair[0].app,'vendor','extra'),'test')
    assert.throws(() => returnDependencies(pair),/VENDOR_AFTER_RUN_CHANGED/)
    assert.equal(fs.readFileSync(path.join(vendor,'sample.txt'),'utf8'),'sample')
    run('dispose',key)
    assert.equal(fs.existsSync(path.join(temp,'sm-qa-vendor-'+key)),false)
  } finally {
    delete process.env.PC_QA_VENDOR_SLOT
    assert.equal(path.dirname(fs.realpathSync(root)),temp)
    assert.equal(fs.realpathSync(root),root)
    assert.match(path.basename(root),/^summon-pc-[a-z0-9_-]+$/i)
    assert.equal(fs.readFileSync(path.join(root,'.batch'),'utf8'),batch)
    fs.rmSync(root,{recursive:true,maxRetries:0})
  }
})
