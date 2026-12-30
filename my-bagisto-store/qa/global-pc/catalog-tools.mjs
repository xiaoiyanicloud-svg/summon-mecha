import assert from 'node:assert/strict'
import { createHash, randomUUID } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import path from 'node:path'
import { here } from './lab.mjs'
import { php } from './backend.mjs'
import { regionalRuntime, registration, deploy } from './regional.mjs'
import { signIn } from './admin-tools.mjs'
import { browserSession } from './browser.mjs'
import { staffLogin } from './workspace.mjs'
import { approval, enroll, identity, local, provision } from './staff.mjs'

export const digest = input => createHash('sha256').update(input).digest('hex')
export const desk = { publisher_region:'CN', review:true, market:'test-cn' }
export const actors = () => ({ ...identity(), approver:randomUUID() })
export const observe = (t, step = 'registry', input = {}) => php(t, 'schema', 'catalog-observe.php', [step], input).values

export function publisher(t, password, users, release = false, mapping = false, assets = false) {
  const staff = provision(t, password, users)
  const {pin} = registration(t)
  const modules = ['catalog.versions','catalog.records']
  if (t.region === 'cn') {
    if (release) modules.push('catalog.stream','catalog.approval')
    assert.equal(deploy(t, { ...pin, modules:['catalog.records'] }, null, true), 'REGION_UNAVAILABLE')
    for (const status of ['installed','verified']) {
      const result = deploy(t, { ...pin, modules })
      for (const n of modules) assert.equal(result.modules[n],status)
    }
  }
  for (const name of ['localuser','approver']) {
    const actions = ['regional.enter','market.read','catalog.master.read']
    if (name === 'localuser') actions.push('catalog.master.stage','catalog.master.freeze')
    if (mapping) actions.push('catalog.local.submit','catalog.local.approve','catalog.local.read')
    if (assets && name === 'approver') actions.push('catalog.asset.accept','catalog.asset.verify','catalog.asset.freeze')
    if (release) actions.push('catalog.master.publish','catalog.master.withdraw')
    const command = enroll(t,staff.users,users,name,actions)
    if (name === 'approver') command.approved_by = staff.users.supervisor
    staff.record[name] = approval(t,command).ref
  }
  return staff
}

export function intake(t, payload, expected = null, options = {}) {
  const { pin } = registration(t)
  const run = regionalRuntime(t, { ...pin,role:'deploy',user:t.accounts.deploy.name },'deploy','deploy')
  const input = JSON.stringify(payload)
  Object.assign(run.options.env, {
    PC_CATALOG_DESK:JSON.stringify({ ...desk, issuer:'qa-staff', environment:'testing' }),
    PC_CATALOG_INPUT_SHA256:digest(input),
    PC_CATALOG_INTAKE:String(payload.mode==='stage'), PC_CATALOG_FREEZE:String(payload.mode==='freeze'),
    ...options
  })
  const mapping = ['submit','approve'].includes(payload.mode)
  if (mapping) Object.assign(run.options.env, {
    PC_CATALOG_LOCAL_DESK:JSON.stringify({ region:t.region.toUpperCase(), market:local(t), issuer:'qa-staff',environment:'testing' }),
    PC_CATALOG_IMPORT:'true',...options
  })
  const proc = spawnSync('php',[...run.args,path.join(here,mapping?'catalog-map.php':'catalog-draft.php')], { ...run.options,input,timeout:45000 })
  let v
  try { v=JSON.parse(proc.stdout) } catch { throw new Error('INTAKE_FORMAT '+proc.status) }
  if (expected) {
    assert.equal(proc.status,1)
    assert.equal(v.ok,false)
    if (expected!==true) assert.equal(v.code,expected)
    return v.code
  }
  assert.ok(proc.status===0 && v.ok,'INTAKE '+v.at+' '+v.code)
  return v.result
}

export function proposal(subject, overrides = {}) {
  return { mode:'stage', region:'CN', market:'test-cn', subject, draft_ref:randomUUID(),
    source_key:'registry:'+randomUUID(), kind:'model',version:0,
    data:{titles:{zh:'合成机型',en:'Test model',ja:'試験機'}, scope:{CN:['sale','display'],INTL:['display']},
      technical:{brand_ref:randomUUID(), category_ref:randomUUID(),model_code:'QA-X1'},valid_until:'2099-01-01T00:00:00Z'},
    ...overrides }
}

export function freeze(item, row) {
  return { mode:'freeze',region:item.region,market:item.market,subject:item.subject,draft_ref:item.draft_ref,version:row.version }
}

export async function session(t, base, password, name, work, width = 1440) {
  const result = await browserSession({ allowed:[new URL(base).origin], width,height:960 }, async page => {
    await (t.region === 'cn' ? signIn : staffLogin)(page,base,name,password)
    const {scope,status} = await page.evaluate(async url => {
      const response = await fetch(url,{cache:'no-store',redirect:'manual'})
      const scope = response.headers.get('X-Admin-Scope')
      await response.arrayBuffer()
      return {scope,status:response.status}
    },base + '/regional/v1/contexts')
    assert.equal(status,200,'admin context HTTP '+status)
    assert.match(scope,/^[0-9a-f]{64}$/)
    await work(page,{ 'X-Admin-Scope':scope, 'X-Admin-Market':local(t) })
  })
  assert.deepEqual(result.errors,[])
  return result.browser
}

export function failure(error) {
  console.log('stopped', error.name, error.message.slice(0,500).replace(/[a-f0-9]{40,}/g,'[digest]'),
    error.stack.split('\n').filter(x => /at .*?(?:catalog|staff|matrix|workspace).*?\.mjs/.test(x)).slice(0,5))
  throw new Error('CATALOG_QA')
}
