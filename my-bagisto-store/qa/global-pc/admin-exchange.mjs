import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { createRequire } from 'node:module'
import fs from 'node:fs'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { withLab, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { legacy, local } from './regional.mjs'
import { browserSession } from './browser.mjs'
import { signIn } from './admin-tools.mjs'
import { staffLogin } from './workspace.mjs'
import { adminCall, approval, exposure, identity, staffData, switchRequest } from './staff.mjs'
import { deliver, environment, exchange, race, internalCall, packet, provisionStaff, revoke, submit, withStaffPair } from './staff-pair.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'exchange-'))
const subjects = identity()
const secrets = []
const report = { transport: 'signed messages over QA pipe and pinned loopback only' }
console.log('evidence', path.basename(dir))
const get = (page, base, suffix = 'contexts', status = 200) => adminCall(page, base, suffix, 'GET', null, status)
const leases = t => staffData(t, 'leases', { secrets })
const action = '/admin/regional/v1/switch/accept'
const admin = zone => zone.origin + '/admin'

async function grant(page, base, t, target) {
  const ticket = await adminCall(page, base, 'switch', 'POST', switchRequest(t), 200)
  assert.equal(ticket.action, target.origin + action)
  assert.equal(ticket.method, 'POST')
  for (const field of [ticket.fields.ticket, ticket.fields.state]) {
    assert.ok(/^[a-f0-9]{64}$/.test(field) && !secrets.includes(field))
    secrets.push(field)
  }
  return ticket
}

async function post(zone, origin, fields, status, headers = {}) {
  const res = await local(zone.own, action, { Origin: origin, 'Content-Type': 'application/x-www-form-urlencoded',
    ...headers }, 'POST', new URLSearchParams(fields).toString())
  if (status) assert.equal(res.status, status, 'accept got ' + res.status)
  if (res.status !== 303) assert.ok(!res.headers['set-cookie'] && !res.headers.location)
  assert.ok(!secrets.some(key => res.text.includes(key)))
  return res.status
}

async function realPost(context, from, zone, ticket, code, screenshot, existing = false) {
  const page = await context.newPage()
  page.setDefaultTimeout(20000)
  await page.goto(from.url(), { waitUntil: 'networkidle' })
  const [res] = await Promise.all([
    page.waitForResponse(response => response.url() === ticket.action && response.request().method() === 'POST'),
    page.evaluate(({ fields, action }) => {
      const form = document.createElement('form')
      form.method = 'POST'
      form.action = action
      for (const [name, value] of Object.entries(fields)) {
        const input = document.createElement('input')
        input.name = name
        input.type = 'hidden'
        input.value = value
        form.append(input)
      }
      document.body.append(form)
      form.submit()
    }, ticket)
  ])
  assert.equal((await res.request().allHeaders()).origin, new URL(from.url()).origin, 'form origin')
  if (existing) {
    const cookies = await context.cookies()
    const sent = (await res.request().allHeaders()).cookie || ''
    assert.ok(cookies.some(c => c.name.startsWith('__Host-') && c.name.endsWith('-admin') &&
      c.secure && c.httpOnly && sent.includes(c.name + '=')), 'no protected target session')
    assert.equal(res.status(), 409, 'logged in target')
    assert.equal((await res.headerValues('set-cookie')).length, 0)
    report.loggedIn = { cookieSent: true, refused: res.status(), replaced: false }
    await page.close()
    return
  }
  assert.equal(res.status(), 303, 'handoff ' + res.status())
  const dest = admin(zone) + '/dashboard?market=' + code
  assert.equal(res.headers().location, dest)
  await page.waitForURL(dest, { waitUntil: 'networkidle' })
  await page.locator('[data-workspace][data-ready="1"] [data-current]').waitFor()
  const access = await get(page, admin(zone))
  const here = zone.service.region
  assert.deepEqual(access.allowed_regions, [here])
  assert.deepEqual(access.markets[here], [code])
  assert.equal(access.actions[here][code].includes('regional.switch'), false)
  assert.equal(await adminCall(page, admin(zone), 'switch', 'POST', switchRequest(zone.t), 403), 'ACTION_DENIED')
  await page.screenshot({ path: path.join(dir, screenshot + '.jpg'), type: 'jpeg', quality: 85 })
  report[screenshot] = { status: res.status(), region: access.current, market: code, redirect: new URL(dest).pathname,
    singleMarket: true, onward: 403 }
  return page
}

async function chrome(pair, fixture, actor, exercise, reverse = false) {
  const { domestic: d, international: i, origin } = pair
  const urls = []
  const meta = await browserSession({ allowed: [origin, d.origin, i.origin], width: 1440, height: 940 }, async (page, _, context) => {
    context.on('request', r => urls.push(r.url()))
    const base = reverse ? admin(i) : origin + '/' + fixture.prefix
    if (reverse) await staffLogin(page, base, actor, fixture.password)
    else await signIn(page, base, actor, fixture.password)
    await exercise(page, base, context)
    for (const item of context.pages()) {
      const store = await item.evaluate(() => JSON.stringify([localStorage, sessionStorage, document.cookie, document.referrer]))
      assert.ok(!secrets.some(key => store.includes(key)))
    }
    assert.ok(!secrets.some(key => urls.some(url => url.includes(key))) && !urls.some(url => /[?&](ticket|state)=/.test(url)))
  })
  assert.deepEqual(meta.errors, [])
  report.browser = meta.browser
}

async function audits(page, base) {
  const now = new Date().toISOString().slice(0, 10)
  const query = 'audits?from=' + now + '&to=' + now + '&market=test-a&target_region=INTL'
  const first = await get(page, base, query + '&limit=1')
  assert.equal(first.items.length, 1)
  assert.ok(first.next_cursor)
  const cursor = encodeURIComponent(first.next_cursor)
  const next = await get(page, base, query + '&limit=1&cursor=' + cursor)
  assert.notEqual(next.items[0].ref, first.items[0].ref)
  assert.equal(await get(page, base, query + '&limit=2&cursor=' + cursor, 409), 'CURSOR_STALE')
  assert.equal(await get(page, base, query.replace('test-a', 'test-b'), 403), 'ACTION_DENIED')
  assert.equal(await get(page, base, query + '&q=mail', 400), 'INVALID_REQUEST')
  assert.equal(await get(page, base, query.replace('from=' + now, 'from=2026-02-30'), 400), 'INVALID_REQUEST')
  const result = await get(page, base, query + '&action=regional.switch.exchange')
  assert.ok(result.items.length >= 2 && result.items.every(item => item.region === 'INTL' &&
    item.market === 'test-a' && item.result === 'consumed' && item.action === 'regional.switch.exchange'))
  assert.ok(!/subject|target_ref|digest|session_hash|issuer|ticket|admin_id|@|detail/.test(JSON.stringify(result)))
  const event = result.items[0]
  assert.deepEqual((await get(page, base, query + '&request_id=' + event.request_id)).items, [event])
  assert.deepEqual((await get(page, base, query + '&q=' + event.ref)).items, [event])
  report.audits = { exchangeRows: result.items.length, market: 403, staleCursor: 409, invalid: 400, projected: Object.keys(event) }
}

await withLab(async ([cn, intl]) => {
  try {
    await preparePair([cn, intl], source, manifest, ['intl'])
    const fixture = prepareLegacy(cn)
    report.legacy = await legacy(cn, fixture)
    const c = provisionStaff(cn, fixture.password, subjects)
    const f = provisionStaff(intl, fixture.password, subjects)
    const pair = await environment(cn, intl)
    const { domestic: d, international: i, origin } = pair
    const allSecrets = [d.service.send, i.service.send]
    console.log('ready')
    await withStaffPair(pair, async () => {
      await chrome(pair, fixture, 'shared', async (page, base, context) => {
        const t = await grant(page, base, cn, i)
        const body = { ...t.fields, audience: admin(d) }
        const envelope = packet(i, exchange, body)
        for (const headers of [{ Cookie: 'qa=synthetic' }, { Origin: origin }, { Host: i.service.host }, { Authorization: 'Bearer synthetic' }]) {
          assert.equal((await internalCall(d, exchange, envelope, headers)).status, 404)
        }
        assert.equal((await internalCall(d, exchange, { ...envelope, mac: '0'.repeat(64) })).status, 404)
        assert.equal((await internalCall(d, exchange, packet(i, exchange, body, -30))).status, 404)
        assert.equal((await internalCall(d, revoke, envelope)).status, 404)
        await submit(i, d, exchange, body, false)
        assert.equal((await local(i.own, exchange, { Origin: origin }, 'POST', '{}')).status, 404)
        const expired = new URL(t.action)
        expired.search = '?market=test-a'
        assert.equal((await local(i.own, expired.pathname + expired.search, { Origin: origin }, 'POST', '')).status, 404)
        report.refused = {
          internal: 7, wrongAudience: true, exposedInternalPath: 404, query: 404,
          source: await post(i, d.origin, t.fields, 503),
          missing: await post(i, origin, { ...t.fields, state: '' }, 403),
          state: await post(i, origin, { ...t.fields, state: '0'.repeat(64) }, 403),
          return: await post(i, origin, { ...t.fields, return_key: 'https://foreign.invalid' }, 403),
          role: await post(i, origin, { ...t.fields, role: 'all' }, 403),
          customer: await post(i, origin, t.fields, 503, { 'X-Guest-Key': 'synthetic' })
        }
        i.offline = true
        report.refused.offline = await post(i, origin, t.fields, 503)
        i.offline = false
        assert.equal(leases(intl).received.total, 0)
        assert.equal(leases(cn).issued.accepted, 0)
        assert.equal((await get(page, base)).current, 'CN')
        console.log('negative admissions')
        const target = await realPost(context, page, i, t, 'test-a', 'forward')
        report.replay = await post(i, origin, t.fields, 403)
        assert.equal(leases(intl).received.total, 1)
        assert.equal((await get(page, base)).current, 'CN')
        assert.equal(await get(page, base, 'audits?market=test-cn&from=2026-12-30&to=2026-12-30', 403), 'ACTION_DENIED')
        const event = { event_id: randomUUID(), subject: subjects.shared, auth_version: 2, reason: 'permission_changed' }
        assert.deepEqual(await submit(d, i, revoke, event), { replayed: false })
        assert.deepEqual(await submit(d, i, revoke, event), { replayed: true })
        await submit(d, i, revoke, { ...event, reason: 'disabled' }, false)
        report.revoke = leases(intl)
        assert.equal(report.revoke.withdrawals, 1)
        assert.equal(report.revoke.received.revoked, 1)
        assert.equal(await get(target, admin(i), 'contexts', 403), 'ACTION_DENIED')
        await target.goto(admin(i) + '/dashboard?market=test-a', { waitUntil: 'networkidle' })
        assert.equal(target.url(), admin(i) + '/login')
        await target.goBack({ waitUntil: 'networkidle' })
        assert.equal(await target.locator('[data-current]:visible').count(), 0)
        assert.equal((await get(page, base)).current, 'CN')
        const stale = await grant(page, base, cn, i)
        report.watermark = await post(i, origin, stale.fields, 403)
        assert.equal(leases(intl).received.total, 1)
        console.log('forward and revoke')
      })
      await chrome(pair, fixture, 'shared', async (page, base, context) => {
        const t = await grant(page, base, intl, d)
        const target = await realPost(context, page, d, t, 'test-cn', 'reverse')
        assert.equal((await local(d.own, '/admin/login', { Origin: d.origin }, 'POST')).status, 404)
        assert.equal((await local(d.own, '/admin/dashboard/customers', {})).status, 404)
        await page.locator('[data-logout] button').click()
        await page.waitForURL(base + '/login')
        assert.equal(await get(target, admin(d), 'contexts', 403), 'ACTION_DENIED')
        assert.equal(leases(intl).issued.revoked, 1)
        assert.equal(await post(d, i.origin, t.fields, 403), 403)
        report.sourceLogout = 403
        report.worker = [await deliver(i, d, true), await deliver(i, d), await deliver(i, d)]
        assert.deepEqual(report.worker, [
          { sent: 0, failed: 1, replayed: 0 }, { sent: 1, failed: 0, replayed: 1 }, { sent: 0, failed: 0, replayed: 0 }
        ])
        assert.equal(leases(cn).withdrawals, 1)
        console.log('reverse and logout')
      }, true)
      await chrome(pair, fixture, 'supervisor', async (page, base, context) => {
        const first = await grant(page, base, cn, i)
        const before = leases(intl).received.total
        const results = await Promise.all([post(i, origin, first.fields), post(i, origin, first.fields)])
        assert.deepEqual(results.sort(), [303, 403])
        assert.equal(leases(intl).received.total - before, 1)
        report.doubleClick = results
        const signed = await grant(page, base, cn, i)
        const target = await realPost(context, page, i, signed, 'test-a', 'manager')
        await audits(page, base)
        const pending = await grant(page, base, cn, i)
        const chrome = (await get(target, admin(i))).current
        const { request } = createRequire(import.meta.url)(process.env.PC_QA_PLAYWRIGHT || 'playwright')
        const api = await request.newContext({ storageState: await context.storageState() })
        try {
          const client = await api.get(admin(i) + '/regional/v1/contexts', { maxRedirects: 0 })
          const sentCookie = !!client.headers()['set-cookie']
          assert.ok(client.status() === 200 || (client.status() === 403 && !sentCookie), 'error overwrote session')
          report.clientContext = { api: client.status(), responseCookie: sentCookie, chrome }
          console.log('isolated clients', report.clientContext)
        } finally {
          await api.dispose()
        }
        const anonymous = await local(i.own, '/admin/regional/v1/contexts', {})
        assert.equal(anonymous.status, 403)
        assert.ok(!anonymous.headers['set-cookie'])
        await realPost(context, page, i, pending, 'test-a', '', true)
        assert.equal((await get(target, admin(i))).current, 'INTL')
        await target.locator('[data-logout] button').click()
        await target.waitForURL(admin(i) + '/login')
        assert.equal((await get(page, base)).current, 'CN')
        const until = Date.parse(pending.expires_at)
        assert.ok(until > Date.now() && until - Date.now() <= 45000)
        const start = until - 45000
        await delay(Math.max(0, until - Date.now() + 300))
        report.expiry = { refused: await post(i, origin, pending.fields, 403), elapsedMs: Date.now() - start }
        assert.ok(report.expiry.elapsedMs >= 45000)
        console.log('double click and TTL')
        const parallel = await grant(page, base, cn, i)
        report.parallel = await race(i, d, { ...parallel.fields, audience: admin(i) })
        assert.equal(await post(i, origin, parallel.fields, 403), 403)
        const lost = await grant(page, base, cn, i)
        staffData(intl, 'expire', { subject: subjects.supervisor, region: 'INTL', market: 'test-a' })
        report.lostLocal = await post(i, origin, lost.fields, 403)
        const withdrawn = await grant(page, base, cn, i)
        staffData(cn, 'expire', { subject: subjects.supervisor, region: 'INTL', market: 'test-a' })
        report.lostSource = await post(i, origin, withdrawn.fields, 403)
        assert.equal(leases(intl).received.total, before + 2)
        for (const [t, profile] of [[cn, c], [intl, f]]) {
          const stop = approval(t, { region: t.region.toUpperCase(), issuer: 'qa-staff', mode: 'stop',
            approval_ref: randomUUID(), approved_by: profile.users.supervisor })
          assert.equal(stop.status, 'stopped')
        }
        assert.equal((await get(page, base)).current, 'CN')
      })
    })
    report.traffic = [d.traffic, i.traffic]
    report.filesScanned = 0
    for (const t of [cn, intl]) {
      const summary = leases(t)
      for (const row of [summary.issued, summary.received]) assert.equal(row.revoked, row.total)
      report[t.region] = summary
      report.filesScanned += exposure(t, [...secrets, ...allSecrets])
    }
    report.secretsChecked = secrets.length
    report.exposures = 0
    await takeOffline(intl)
    report.rollback = await legacy(cn, fixture)
    assert.deepEqual(report.rollback, report.legacy)
    fs.writeFileSync(path.join(dir, 'exchange.json'), JSON.stringify(report, null, 2) + '\n', { flag: 'wx' })
    console.log('passed', report.cn, report.intl)
  } catch (e) {
    console.log('stopped', e.name, e.message.slice(0, 165).replace(/[a-f0-9]{40,}/g, '[redacted]'),
      e.stack.split('\n').filter(x => /at .*?(?:staff|exchange|workspace)\.mjs/.test(x)).slice(0, 4))
    throw new Error('EXCHANGE_QA')
  }
})
