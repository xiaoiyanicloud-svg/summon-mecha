import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, probe } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php } from './backend.mjs'
import { prepareLegacy, testLegacy } from './profile.mjs'
import { marketRegistration, host, map } from './entry.mjs'
import { deploy, legacy, local, regionCli, registration, withRegion } from './regional.mjs'
import { stockLock } from './stock-lock.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'resources-'))
console.log('evidence', path.basename(dir))
const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })
const baseline = JSON.parse(fs.readFileSync(path.resolve(source, '../docs/global-pc/evidence/load/profile.json')))
const dictionary = { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] }
const cli = (t, step, input) => regionCli(t, marketRegistration(t).pin, 'resources.php', [step], 'region', input)

async function checkBindings(t, other) {
  const checks = []
  const invalid = (key, change) => {
    const { pin } = marketRegistration(t)
    change(pin)
    const result = regionCli(t, pin, 'region-scope.php', [key])
    assert.equal(result.refused, key)
    checks.push(key)
  }
  invalid('missing', p => { delete p.resources })
  invalid('host', p => { p.resources.download_host = other.resources.download_host })
  invalid('directory', p => { p.resources.root += '-unknown' })
  invalid('alias', p => { p.resources.bindings.files = p.resources.bindings.sessions })
  for (const name of Object.keys(t.resources.bindings)) {
    invalid(name, p => { p.resources.bindings[name] = other.resources.bindings[name] })
  }
  const record = marketRegistration(t)
  record.pin.resources.bindings.logs = other.resources.bindings.logs
  await withRegion(t, record, async ({ inspect }) => assert.equal((await inspect()).status, 503))
  return checks
}

async function compareCookies(pair) {
  const cookies = []
  const pass = {}
  for (const t of pair) {
    const record = marketRegistration(t)
    const code = map[t.region][0]
    const uri = '/pc-api/v1/' + code + '/context'
    await withRegion(t, record, async ({ inspect, port }) => {
      assert.equal((await inspect()).status, 200)
      const res = await local(port, uri, { Host: host(t) })
      assert.equal(res.status, 200)
      const cookie = res.headers['set-cookie'][0].split(';')[0]
      const csrf = JSON.parse(res.text).data.csrf_token
      cookies.push({ cookie, csrf })
      const folder = path.join(t.resources.root, 'sessions', code)
      const names = fs.readdirSync(folder)
      assert.equal(names.length, 1)
      const contents = fs.readFileSync(path.join(folder, names[0]), 'utf8')
      assert.ok(contents.length > 64 && !contents.includes(csrf) && !contents.includes('scope'))
    })
  }
  for (const [i, t] of pair.entries()) {
    const code = map[t.region][0]
    const record = marketRegistration(t)
    await withRegion(t, record, async ({ port }) => {
      const uri = '/pc-api/v1/' + code + '/context'
      const get = cookie => local(port, uri, { Host: host(t), Cookie: cookie })
      const own = await get(cookies[i].cookie)
      assert.equal(own.status, 200)
      assert.equal(JSON.parse(own.text).data.csrf_token, cookies[i].csrf)
      const foreign = await get(cookies[1 - i].cookie.replace(/^__Secure-pc-[a-z-]+=/, '__Secure-pc-' + code + '='))
      assert.equal(foreign.status, 401)
      pass[t.region] = { local: own.status, foreign: foreign.status, encrypted: true }
    })
    await withRegion(t, record, async ({ port }) => {
      assert.equal((await local(port, '/pc-api/v1/markets', { Host: host(t) })).status, 404)
    }, false)
  }
  return pass
}

async function test(pair) {
  const [cn, intl] = pair
  await preparePair(pair, source, manifest, ['intl'])
  const fixture = prepareLegacy(cn)
  const proof = { closed: await legacy(cn, fixture), cases: {} }
  const primed = {}
  for (const t of pair) {
    const record = registration(t)
    assert.ok(deploy(t, record.pin, t === intl ? dictionary : null).applied)
    php(t, 'schema', 'entry-fixture.php')
    primed[t.region] = cli(t, 'prime')
    console.log('primed', t.region)
  }
  assert.notEqual(primed.cn.queue, primed.intl.queue)
  for (const t of pair) {
    const other = t === cn ? intl : cn
    const before = probe(other).writes
    const { owner, ticket, queue, variants } = primed[t.region]
    const result = cli(t, 'test', { owner, ticket, foreign: primed[other.region].ticket })
    const second = cli(t, 'other', { ticket })
    const faults = await checkBindings(t, other)
    assert.equal(faults.length, 16)
    assert.deepEqual(probe(other).writes, before)
    proof.cases[t.region] = { ...result, denied: { ...result.denied, ...second.denied },
      queue, variants, faults, otherWrites: 0 }
    console.log('verified', t.region, faults.length)
  }
  proof.cookies = await compareCookies(pair)
  const audit = path.join(cn.app, 'storage/framework/qa-legacy-queries')
  fs.writeFileSync(audit, '', { flag: 'wx' })
  proof.replay = await legacy(cn, fixture)
  assert.deepEqual(proof.replay, proof.closed)
  const queries = fs.readFileSync(audit, 'utf8')
  assert.match(queries, /^\.+$/)
  proof.legacyQueries = queries.length
  proof.newOrForeign = 0
  assert.ok(probe(cn).ok && fs.realpathSync(audit).startsWith(cn.app + path.sep))
  fs.renameSync(audit, path.join(cn.dir, 'audit-finished'))
  save('checks', proof)
  console.log('checks', proof.cookies)
  const profile = await testLegacy(cn, save, fixture)
  assert.deepEqual(profile.failures, [])
  assert.deepEqual(profile.dataset, baseline.dataset)
  assert.deepEqual(profile.pacing, baseline.pacing)
  const comparison = {}
  for (const [key, old] of Object.entries(baseline.summary)) {
    const current = profile.summary[key]
    assert.equal(old.n, current.n)
    comparison[key] = { old: old.p95, current: current.p95, deltaPct: +((current.p95 / old.p95 - 1) * 100).toFixed(2),
      withinTarget: current.p95 <= old.p95 * 1.05 }
  }
  save('comparison', comparison)
  console.log('p95', comparison)
  const start = probe(intl).writes
  const locked = await stockLock(cn, fixture)
  assert.deepEqual(probe(intl).writes, start)
  locked.rollback = await legacy(cn, fixture)
  assert.deepEqual(locked.rollback, proof.closed)
  save('inventory', locked)
  console.log('inventory', locked.waiters, locked.orders, locked.reserved)
}

await withLab(async pair => {
  try {
    await test(pair)
  } catch (error) {
    console.log('stopped', error.name, error.message.slice(0, 360), error.stack.split('\n').find(x => x.includes('resources.mjs')))
    throw error
  }
})
