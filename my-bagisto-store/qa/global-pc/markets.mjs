import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, probe } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { boundary, map, host, marketRegistration } from './entry.mjs'
import { deploy, legacy, registration, withRegion, local } from './regional.mjs'
import { previous } from './previous.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'markets-'))
console.log('evidence', path.basename(dir))
const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })
const change = (t, mode, input) => php(t, 'schema', 'market-fixture.php', [mode], input)
const dictionary = { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] }
const codes = { 'test-cn': ['CNY', 2, 'Asia/Shanghai'], 'test-a': ['USD', 2, 'UTC'], 'test-b': ['JPY', 0, 'Asia/Tokyo'] }
const endpoint = '/pc-api/v1/'

async function verify(t, other, refs, foreign) {
  const cfg = marketRegistration(t)
  const [a, b] = map[t.region]
  const base = endpoint + a
  const cases = {}
  const run = async (record, work, enabled = true) => withRegion(t, record, async ({ inspect, port }) => {
    const read = async (name, url, status = 200) => {
      const res = await local(port, url, { Host: host(t), Accept: 'application/json' })
      cases[name] = res.status
      assert.equal(res.status, status, name)
      assert.doesNotMatch(res.text, /QA-SAME|QA-EXT|QA-BASE|example\.invalid|qa-b|seller_org_ref|channel_id|changed_by/)
      return status === 200 ? JSON.parse(res.text).data : undefined
    }
    return work({ read, port, inspect })
  }, enabled)
  const closed = marketRegistration(t)
  delete closed.pin.feature_caps
  const first = base + '/context?area_ref=' + refs[a][0]
  const publicList = endpoint + 'markets'
  const otherStart = probe(other).writes
  await run(closed, async ({ read }) => {
    assert.ok((await read('offList', publicList)).items.every(item => item.features.length === 0))
    assert.deepEqual((await read('offArea', first)).features, [])
  })
  const unapproved = marketRegistration(t)
  delete unapproved.pin.currency_exponents
  await run(unapproved, async ({ read }) => {
    assert.deepEqual((await read('noCurrency', publicList)).items, [])
    await read('unapproved', first, 404)
  })
  const approved = marketRegistration(t)
  approved.pin.feature_caps = { rent: ['display', 'order', 'fulfill', 'consult'], buy: ['display'] }
  const record = { cases, scope: {} }
  await run(approved, async ({ read, port, inspect }) => {
    cases.readiness = (await inspect()).status
    assert.equal(cases.readiness, 200)
    record.boundary = await boundary(t, port, cfg.pin.public_origin, refs)
    for (const code of map[t.region]) {
      const [currency, exponent, timezone] = codes[code]
      const ctx = endpoint + code + '/context'
      const empty = await read(code + 'Empty', ctx)
      assert.equal(empty.area, null)
      assert.deepEqual(empty.features, [])
      assert.deepEqual(empty.currency, { code: currency, exponent })
      const area = await read(code + 'Select', ctx + '?locale=zh&area_ref=' + refs[code][0])
      assert.equal(area.area.timezone, timezone)
      assert.deepEqual(area.features, { rent: ['display'] })
      assert.deepEqual((await read(code + 'Deny', ctx + '?area_ref=' + refs[code][1])).features, [])
      record.scope[code] = { currency, exponent, timezone, features: area.features }
    }
    await read('foreignArea', base + '/context?area_ref=' + foreign[0], 403)
    const list = base + '/service-areas'
    assert.deepEqual((await read('unserved', list + '?q=NoSuchCity')).items, [])
    assert.deepEqual((await read('otherFlow', list + '?flow=buy')).items, [])
    const token = (await read('cursor', list + '?limit=1')).next_cursor
    assert.ok(token)
    if (b) {
      const right = endpoint + b
      change(t, 'b-no-coverage')
      assert.deepEqual((await read('bNoCoverage', right + '/service-areas?flow=rent')).items, [])
      assert.deepEqual((await read('aPreserved', first)).features, { rent: ['display'] })
      await read('aRefusedB', base + '/context?area_ref=' + refs[b][0], 403)
      change(t, 'b-wrong-currency')
      await read('bCurrency', right + '/context', 404)
      assert.deepEqual((await read('onlyA', publicList)).items.map(i => i.code), [a])
      change(t, 'b-repair')
    }
    change(t, 'bad-precision')
    await read('precision', first, 404)
    change(t, 'bad-zone')
    await read('timezone', first, 404)
    change(t, 'restore')
    await read('stale', list + '?limit=1&cursor=' + encodeURIComponent(token), 409)
    change(t, 'area-zone')
    await read('areaTimezone', first, 403)
    assert.equal((await read('filteredArea', list)).items.length, 1)
    change(t, 'area-restore')
    change(t, 'expired')
    await read('expiredArea', base + '/context?area_ref=' + refs[a][1], 403)
    change(t, 'market-deny')
    assert.deepEqual((await read('marketDeny', first)).features, [])
    const rev = change(t, 'suspend').rev
    assert.deepEqual((await read('suspendedList', publicList)).items.map(i => i.code), b ? [b] : [])
    await read('suspendedArea', first, 403)
    await read('suspendedAreas', list, 403)
    const history = await read('suspendedHistory', base + '/context')
    assert.equal(history.policy_rev, String(rev))
    assert.deepEqual(history.features, [])
    record.retainedRevision = rev
  })
  await run(cfg, async ({ read }) => { await read('off', publicList, 404) }, false)
  assert.deepEqual(probe(other).writes, otherStart)
  record.otherWrites = 0
  console.log('market', t.region, Object.keys(record.boundary).length, Object.keys(cases).length)
  save(t.region, record)
}

async function test(pair) {
  const [cn, intl] = pair
  const setup = await preparePair(pair, source, manifest, ['intl'])
  assert.deepEqual(setup.map(s => s.migrations), [285, 285])
  change(cn, 'numbers')
  const fixture = prepareLegacy(cn)
  assert.equal(fixture.product, 501)
  const audit = path.join(cn.app, 'storage/framework/qa-legacy-queries')
  fs.writeFileSync(audit, '', { flag: 'wx' })
  const result = { closed: await legacy(cn, fixture), migrations: {} }
  const password = { cn: fixture.password, intl: randomBytes(22).toString('hex') }
  const check = (t, o) => change(t, 'assert', { password: password[t.region], wrong: password[o.region] })
  const refs = {}
  for (const t of pair) {
    const before = change(t, 'locks').counts
    const start = performance.now()
    const installed = deploy(t, registration(t).pin, t === intl ? dictionary : null)
    const ms = Math.round(performance.now() - start)
    assert.equal(installed.applied, true)
    assert.equal(installed.ddl.statements.length, 18, 'DDL sample')
    const after = change(t, 'locks').counts
    result.migrations[t.region] = { batch: installed.batch, ms, ddl: installed.ddl,
      delta: Object.fromEntries(Object.keys(before).map(k => [k, Number(after[k]) - Number(before[k])])) }
    console.log('deployed', t.region, ms, installed.ddl.statements.length)
    refs[t.region] = php(t, 'schema', 'entry-fixture.php').refs
    change(t, 'populate', { password: password[t.region] })
  }
  const left = check(cn, intl)
  const right = check(intl, cn)
  assert.equal(left.orders.length, 1)
  assert.equal(right.orders.length, 2)
  assert.deepEqual([...left.orders, ...right.orders].map(o => o.market), ['test-cn', 'test-a', 'test-b'])
  for (const key of ['id', 'increment_id', 'out_trade_no']) assert.equal(left.orders[0][key], right.orders[0][key])
  save('samples', { cn: left, intl: right })
  await verify(cn, intl, refs.cn, refs.intl['test-a'])
  await verify(intl, cn, refs.intl, refs.cn['test-cn'])
  const retained = check(cn, intl)
  const other = check(intl, cn)
  result.current = await legacy(cn, fixture)
  assert.deepEqual(result.current, result.closed)
  console.log('switching release')
  result.release = previous(cn, source)
  result.beforeReplay = fs.readFileSync(audit, 'utf8').length
  result.previous = await legacy(cn, fixture)
  assert.deepEqual(result.previous, result.closed)
  const queries = fs.readFileSync(audit, 'utf8')
  assert.match(queries, /^\.+$/)
  assert.deepEqual(check(cn, intl), retained)
  assert.deepEqual(check(intl, cn), other)
  result.retained = retained.digests
  result.legacyQueries = queries.length
  result.newOrForeign = 0
  save('rollback', result)
  console.log('restored', result.release.files, result.legacyQueries)
}

await withLab(async pair => {
  try {
    await test(pair)
  } catch (error) {
    console.log('stopped', error.name, error.message.slice(0, 250))
    throw error
  }
})
