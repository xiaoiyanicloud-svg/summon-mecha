import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { withLab, probe } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { deploy, legacy, registration, local, withRegion } from './regional.mjs'
import { mobile } from './mobile.mjs'
import { compareMobile } from './compare-mobile.mjs'

export const map = { cn: ['test-cn'], intl: ['test-a', 'test-b'] }
export const host = t => 'pc-' + t.region + '.example.invalid'

export function marketRegistration(t, origin = 'https://store.example.invalid') {
  const r = registration(t)
  r.pin.public_origin = origin
  r.pin.pc_host = host(t)
  r.pin.markets = Object.fromEntries([...map[t.region], 'hidden', 'paused', 'unbound'].map(
    code => [code, code === 'unbound' ? 'missing-channel' : code === 'test-b' ? 'qa-b' : 'default']))
  return { ...r, sessionProof: true }
}

export async function boundary(t, port, origin, refs) {
  const [code, other] = map[t.region]
  const prefix = '/pc-api/v1/' + code
  const report = {}
  const get = async (name, url, status, headers = {}, method = 'GET', body = '') => {
    const result = await local(port, url, { Host: host(t), Accept: 'application/json', ...headers }, method, body)
    const json = result.text.startsWith('{') ? JSON.parse(result.text) : {}
    report[name] = result.status
    assert.equal(result.status, status, name + ' ' + (json.error?.code || ''))
    if (status !== 404 || json.error) {
      assert.match(result.headers['cache-control'], /no-store/)
      assert.ok(json.meta?.request_id)
    }
    return { json, cookies: result.headers['set-cookie'] ?? [] }
  }
  const start = probe(t).writes
  const info = (await get('published', '/pc-api/v1/markets?locale=ja', 200)).json.data
  assert.deepEqual(info.items.map(i => i.code), map[t.region])
  assert.ok(info.items.every(i => i.label.startsWith('テスト ') && i.features.rent[0] === 'display'))
  const first = await get('context', prefix + '/context', 200, { 'Accept-Language': 'ja-JP,zh;q=0.6' })
  assert.equal(first.json.data.locale, 'ja')
  assert.equal(first.json.data.region, t.region.toUpperCase())
  assert.deepEqual(first.json.data.features, [])
  assert.equal(first.json.data.area, null)
  assert.equal(first.cookies.length, 1)
  const raw = first.cookies[0]
  for (const pattern of [/; secure/i, /; httponly/i, /; samesite=lax/i]) assert.match(raw, pattern)
  assert.ok(raw.includes('path=' + prefix + '/') && !/;\s*domain=/i.test(raw))
  const cookie = raw.split(';')[0]
  const csrf = first.json.data.csrf_token
  assert.ok(csrf?.length >= 32)
  const ctx = (await get('resume', prefix + '/context?locale=en&area_ref=' + refs[code][0], 200,
    { Cookie: cookie, 'Accept-Language': 'ja' })).json.data
  assert.equal(ctx.locale, 'en')
  assert.equal(ctx.csrf_token, csrf)
  assert.equal(ctx.area.mode, 'onsite')
  assert.deepEqual(ctx.features.rent, ['display'])
  const page = prefix + '/service-areas?limit=1'
  const rows = (await get('areas', page, 200)).json.data
  assert.equal(rows.items[0].mode, 'remote')
  assert.ok(rows.next_cursor)
  const suffix = '&cursor=' + encodeURIComponent(rows.next_cursor)
  const last = (await get('next', page + suffix, 200)).json.data
  assert.equal(last.items[0].mode, 'onsite')
  assert.equal(last.next_cursor, null)
  assert.equal((await get('flow', prefix + '/service-areas?flow=rent', 200)).json.data.items.length, 1)
  await get('changedFilter', page + '&locale=ja' + suffix, 409)
  await get('invalidLimit', prefix + '/service-areas?limit=49', 422)
  await get('disabledArea', prefix + '/context?area_ref=' + refs[code][2], 403)
  await get('otherCountry', prefix + '/service-areas?country=XX', 200)
  for (const bad of ['unknown', 'hidden', 'unbound', t.region === 'cn' ? 'test-a' : 'test-cn']) {
    assert.equal((await get('unknown-' + bad, '/pc-api/v1/' + bad + '/context', 404)).json.error.code, 'MARKET_UNKNOWN')
  }
  await get('wrongHost', prefix + '/context', 404, { Host: 'unknown.example.invalid' })
  await get('spoofed', prefix + '/context', 404, { 'X-Forwarded-Host': host(t) })
  await get('oldBearer', prefix + '/context', 404, { Authorization: 'Bearer synthetic' })
  await get('wrongOrigin', prefix + '/context', 404, { Origin: 'https://example.invalid' })
  await get('expired', prefix + '/context', 401, { Cookie: cookie.split('=')[0] + '=unknown' })
  for (const field of ['db', 'region_override', 'market', 'customer_id', 'buyer_id', 'approved', 'paid']) {
    await get(field, prefix + '/context?' + field + '=1', 400)
  }
  for (const route of ['/api/tob-catalog', '/install', '/admin', '/merchant', '/developer', '/',
    '/internal/region/v1/readiness', '/payment-hooks/v1/a/b', '/admin/regional/v1', '/pc-api/v1/%2e%2e/admin']) {
    await get(route, route, 404)
  }
  if (other) {
    const target = '/pc-api/v1/' + other
    await get('otherMarket', target + '/context?area_ref=' + refs[code][0], 403)
    await get('otherCookie', target + '/context', 401, { Cookie: cookie.replace('pc-' + code, 'pc-' + other) })
    await get('otherCursor', target + '/service-areas?limit=1' + suffix, 409)
  }
  const post = (id, headers, status, body = '{}') => get(id, prefix + '/session-proof', status,
    { 'Content-Type': 'application/json', Cookie: cookie, ...headers }, 'POST', body)
  const headers = { Origin: origin, 'X-CSRF-TOKEN': csrf }
  await post('missingOrigin', { 'X-CSRF-TOKEN': csrf }, 403)
  await post('missingCsrf', { Origin: origin }, 403)
  await post('wrongCsrf', { Origin: origin, 'X-CSRF-TOKEN': 'wrong' }, 403)
  await post('serverField', headers, 400, '{"details":{"paid":true}}')
  assert.equal((await post('protected', headers, 200)).json.data.value, 1)
  assert.equal((await post('accepted', headers, 200)).json.data.value, 2)
  assert.deepEqual(probe(t).writes, start)
  return report
}

export async function entries({ source, output, manifest, full, website, closed }) {
  const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'entry-'))
  const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })
  console.log('evidence', path.basename(dir))
  await withLab(async pair => {
    const [cn, intl] = pair
    const schemas = await preparePair(pair, source, manifest, ['intl'])
    console.log('schemas', schemas.map(s => s.migrations))
    const audit = path.join(cn.app, 'storage/framework/qa-legacy-queries')
    fs.writeFileSync(audit, '', { flag: 'wx' })
    let fixture
    const report = {}
    if (full) {
      const sample = await mobile(cn, async ({ credentials, product, guest, guestOrder }) => {
        const { password } = credentials
        const { prefix } = php(cn, 'app', 'admin.php', [], { password, guestOrder })
        fixture = { password, product, guest, guestOrder, prefix }
      })
      const baseline = JSON.parse(fs.readFileSync(path.resolve(source, '../docs/global-pc/evidence/mobile/http.json')))
      report.mobile = { count: sample.results.length, delta: compareMobile(baseline, sample) }
      assert.deepEqual(report.mobile.delta, [])
    } else fixture = prepareLegacy(cn)
    report.closed = await legacy(cn, fixture)
    const refs = {}
    const migrate = () => {
      for (const t of pair) {
        const dictionary = t === intl ? { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] } : null
        assert.equal(deploy(t, registration(t).pin, dictionary).applied, true)
        refs[t.region] = php(t, 'schema', 'entry-fixture.php').refs
      }
    }
    if (closed) report.portals = await closed(cn, fixture, migrate)
    else migrate()
    const run = async (origin, through) => {
      const config = t => marketRegistration(t, origin)
      const ports = {}
      await withRegion(cn, config(cn), async domestic => {
        ports.cn = domestic.port
        await withRegion(intl, config(intl), async international => {
          ports.intl = international.port
          for (const t of pair) {
            report[t.region] = await boundary(t, ports[t.region], origin, refs[t.region])
            console.log(t.region, Object.keys(report[t.region]).length)
          }
          if (through) report.website = await through({ ports, refs, map })
        })
        report.degraded = await legacy(cn, fixture)
        assert.deepEqual(report.degraded, report.closed)
        assert.equal((await local(ports.cn, '/pc-api/v1/test-cn/context', { Host: host(cn) })).status, 200)
      })
      for (const t of pair) {
        await withRegion(t, config(t), async ({ port }) => {
          assert.equal((await local(port, '/pc-api/v1/markets', { Host: host(t) })).status, 404)
        }, false)
      }
    }
    if (website) await website(run)
    else await run('https://store.example.invalid')
    report.replay = await legacy(cn, fixture)
    assert.deepEqual(report.replay, report.closed)
    const trace = fs.readFileSync(audit, 'utf8')
    assert.match(trace, /^\.+$/)
    report.legacyQueries = trace.length
    report.newOrForeign = 0
    save('entry', report)
    console.log('replay', report.legacyQueries)
  })
}

if (path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  await entries({ source: process.argv[2], output: process.argv[3], manifest: process.argv.slice(4) })
}
