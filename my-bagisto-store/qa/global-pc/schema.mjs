import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { isDeepStrictEqual } from 'node:util'
import { withLab, probe } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php } from './backend.mjs'
import { verifyIdentity } from './identity.mjs'
import { boundary, host, map } from './entry.mjs'
import { prepareLegacy } from './profile.mjs'
import { deploy, legacy, registration, withRegion } from './regional.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'schema-'))
console.log('evidence', path.basename(dir))
const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })
const baseline = JSON.parse(fs.readFileSync(path.resolve(source, '../docs/global-pc/evidence/load/inventory.json')))
const dictionary = { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] }
const diff = current => Object.keys(baseline).filter(key => !isDeepStrictEqual(baseline[key], current[key]))
const tables = ['business_markets', 'market_features', 'region_identity', 'service_areas']
await withLab(async pair => {
  try {
    const [cn, intl] = pair
    const setup = await preparePair(pair, source, manifest, ['intl'])
    assert.deepEqual(setup.map(s => s.migrations), [285, 285])
    const fixture = prepareLegacy(cn)
    const audit = path.join(cn.app, 'storage/framework/qa-legacy-queries')
    fs.writeFileSync(audit, '', { flag: 'wx' })
    const closed = await legacy(cn, fixture)
    const reports = []
    for (const t of pair) {
      const inventory = () => php(t, 'app', 'profile.php', ['inventory']).values
      const facts = mode => php(t, 'app', 'schema-inspect.php', [mode])
      const r = { from: t === cn ? 'existing' : 'empty', legacy: diff(inventory()) }
      assert.deepEqual(r.legacy, [])
      r.before = facts('before')
      const record = registration(t)
      console.log('apply', t.region)
      await withRegion(t, record, async ({ inspect }) => {
        r.missing = (await inspect()).status
        assert.equal(r.missing, 503)
        const prior = probe(t).writes
        r.wrong = deploy(t, { ...record.pin, uuid: '00000000-0000-0000-0000-000000000000' }, null, true)
        r.plan = deploy(t, record.pin, t === cn ? dictionary : null, true)
        assert.deepEqual(probe(t).writes, prior)
        const start = performance.now()
        r.install = deploy(t, record.pin, t === intl ? dictionary : null)
        r.durationMs = Math.round(performance.now() - start)
        assert.equal(r.install.applied, true)
        r.ready = (await inspect()).status
        assert.equal(r.ready, 200)
        const before = probe(t).writes
        r.repeat = deploy(t, record.pin)
        assert.equal(r.repeat.applied, false)
        assert.deepEqual(probe(t).writes, before)
      })
      r.after = facts('after')
      if (t === cn) assert.equal(r.before.digest, r.after.digest)
      else {
        for (const key of ['admins', 'customers', 'orders', 'products', 'product_inventories', 'inventory_sources',
          'core_config', 'device_binding', 'merchant_profiles', 'personal_access_tokens']) assert.equal(r.after.counts[key], 0, key)
        assert.equal(r.after.counts.channels, 1)
        assert.equal(r.after.counts.locales, 3)
        assert.equal(r.after.counts.currencies, 2)
      }
      assert.deepEqual(r.after.orphanRelations, [])
      const current = inventory()
      r.updated = diff(current)
      assert.deepEqual(r.updated, [])
      assert.deepEqual(Object.keys(current).filter(s => !(s in baseline)).sort(), tables)
      r.additions = Object.fromEntries(tables.map(key => [key, current[key]]))
      reports.push(r)
      console.log('installed', t.region, r.durationMs, 'ms', r.after.foreignKeys, 'FK')
      save(t.region, r)
    }
    assert.deepEqual(reports[0].additions, reports[1].additions)
    const tests = {}
    const record = { cn: registration(cn), intl: registration(intl) }
    for (const t of pair) {
      const id = await verifyIdentity(t, record)
      const refs = php(t, 'schema', 'entry-fixture.php').refs
      const r = registration(t)
      r.pin.public_origin = 'https://store.example.invalid'
      r.pin.pc_host = host(t)
      r.pin.markets = Object.fromEntries([...map[t.region], 'hidden', 'paused', 'unbound'].map(
        code => [code, code === 'unbound' ? 'missing-channel' : 'default']))
      r.sessionProof = true
      const http = await withRegion(t, r, async ({ port }) => boundary(t, port, r.pin.public_origin, refs))
      tests[t.region] = { id, http }
      console.log('checked', t.region, id.filtered.length, Object.keys(http).length)
    }
    save('regression', tests)
    const replay = await legacy(cn, fixture)
    assert.deepEqual(closed, replay)
    const queries = fs.readFileSync(audit, 'utf8')
    assert.match(queries, /^\.+$/)
    save('replay', { closed, replay, queries: queries.length, newOrForeign: 0 })
    console.log('rollback', queries.length)
  } catch (e) {
    console.log('phase error', e.name, e.message.slice(0, 500))
    throw e
  }
})
