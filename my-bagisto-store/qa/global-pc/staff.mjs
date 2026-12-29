import assert from 'node:assert/strict'
import { createHash, randomUUID } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import path from 'node:path'
import fs from 'node:fs'
import { here } from './lab.mjs'
import { php } from './backend.mjs'
import { regionalRuntime, registration, deploy } from './regional.mjs'
import { staffProfile } from './admin-tools.mjs'

export const identity = () => Object.fromEntries(['supervisor', 'shared', 'localuser'].map(n => [n, randomUUID()]))
export const local = t => t.region === 'cn' ? 'test-cn' : 'test-a'
export const remote = t => t.region === 'cn' ? 'test-a' : 'test-cn'
export const region = t => t.region.toUpperCase()
export const peer = t => t.region === 'cn' ? 'INTL' : 'CN'
export const registrationFor = (t, origin, change = {}) => ({ ...staffProfile(t), transfers: {
  issue: true, generation: 1, manage: true, peer: { region: peer(t), origin, prefix: 'admin' }, ...change
} })
export const staffData = (t, step, data = {}) => php(t, 'schema', 'staff-fixture.php', [step], data).values

export function approval(t, data, reject = false, corrupt = false) {
  const { pin } = registration(t)
  const { args, options } = regionalRuntime(t, { ...pin, role: 'deploy', user: t.accounts.deploy.name }, 'deploy', 'deploy')
  const input = JSON.stringify(data)
  Object.assign(options.env, { PC_ADMIN_PROVISION_ENABLED: 'true',
    PC_ADMIN_APPROVAL_SHA256: createHash('sha256').update(corrupt ? input + 'x' : input).digest('hex') })
  const proc = spawnSync('php', [...args, path.join(here, 'staff-approval.php')], { ...options, input, timeout: 45000 })
  let result
  try { result = JSON.parse(proc.stdout) } catch { throw new Error('APPROVAL_FORMAT') }
  if (reject) {
    assert.ok(proc.status === 1 && result.ok === false, 'unapproved')
    return
  }
  assert.ok(proc.status === 0 && result.ok, 'APPROVAL ' + result.at + ' ' + result.code)
  return result.result
}

export function enroll(t, users, subjects, actor, actions, other = false) {
  return { region: region(t), issuer: 'qa-staff', mode: 'enroll', approval_ref: randomUUID(),
    approved_by: users.approver, admin_id: users[actor], subject: subjects[actor], actions,
    target_region: other ? peer(t) : region(t), market_key: other ? remote(t) : local(t),
    valid_from: '2020-01-01 00:00:00', expires_at: '2099-01-01 00:00:00' }
}

export function provision(t, password, subjects, full = false, configure = false, auditExport = false) {
  const { pin } = registration(t)
  deploy(t, pin, t.region === 'intl' ? { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] } : null)
  if (full) {
    assert.equal(deploy(t, { ...pin, modules: ['admin.transfers'] }, null, true), 'REGION_UNAVAILABLE')
  }
  const modules = ['admin.access', 'admin.transfers']
  assert.equal(deploy(t, { ...pin, modules }).modules['admin.transfers'], 'installed')
  if (full) assert.equal(deploy(t, { ...pin, modules }).modules['admin.transfers'], 'verified')
  php(t, 'schema', 'entry-fixture.php')
  const users = staffData(t, 'seed', { password })
  const manager = ['regional.enter', 'regional.switch', 'regional.grants.read', 'regional.grants.write', 'market.read', 'regional.audit']
  if (configure) manager.push('market.configure')
  if (auditExport) manager.push('regional.audit.export')
  const ordinary = ['regional.enter', 'regional.switch', 'market.read']
  const record = {}
  for (const [actor, actions] of [['supervisor', manager], ['shared', ordinary]]) {
    for (const other of [false, true]) {
      const payload = enroll(t, users, subjects, actor, actions, other)
      const result = approval(t, payload)
      record[actor + (other ? 'Remote' : '')] = result.ref
      if (full && actor === 'supervisor' && !other) {
        approval(t, payload, true)
        approval(t, { ...payload, approval_ref: randomUUID(), admin_id: users.approver }, true)
        approval(t, { ...payload, approval_ref: randomUUID(), admin_id: users.shared }, true)
        approval(t, enroll(t, users, subjects, 'localuser', ordinary), true, true)
      }
    }
  }
  return { users, record }
}

export function exposure(t, secrets) {
  let checked = 0
  const scan = root => {
    for (const item of fs.readdirSync(root, { withFileTypes: true })) {
      assert.ok(!item.isSymbolicLink())
      const file = path.join(root, item.name)
      if (item.isDirectory()) scan(file)
      else {
        const body = fs.readFileSync(file)
        for (const value of secrets) assert.ok(!body.includes(value), 'secret in logs/session/cache')
        checked++
      }
    }
  }
  for (const name of ['logs', 'framework/cache', 'framework/sessions']) scan(path.join(t.app, 'storage', name))
  for (const name of ['logs', 'cache', 'sessions']) scan(path.join(t.resources.root, name))
  return checked
}

export async function adminCall(page, base, suffix, method, payload, expected, headers = {}) {
  const get = method === 'GET'
  const target = base + '/regional/v1/' + suffix
  const result = await page.evaluate(async ({ target, method, payload, headers, get }) => {
    const csrf = document.querySelector('input[name="_token"]')?.value
    if (!get && !csrf) return { status: -1 }
    const res = await fetch(target, { method, cache: 'no-store', redirect: 'manual',
      headers: { Accept: 'application/json', ...(get ? {} : { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json' }), ...headers },
      body: get ? undefined : JSON.stringify(payload)
    })
    return { status: res.status, cache: res.headers.get('cache-control'),
      result: res.headers.get('content-type')?.includes('json') ? await res.json() : null }
  }, { target, method, payload, headers, get })
  assert.equal(result.status, expected, method + ' ' + suffix.split('?')[0] + ' got ' + result.status + ' ' + (result.result?.error?.code ?? 'html'))
  if (result.result) {
    assert.ok(result.cache.includes('no-store') && result.result.meta.request_id)
    return result.result.data || result.result.error.code
  }
  return result.status
}

export const switchRequest = (t, version = 2) => ({
  target_region: peer(t), target_market: remote(t), version, return_key: 'dashboard'
})
