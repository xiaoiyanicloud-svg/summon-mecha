import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, reservePort, probe, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { withHttp } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { legacy } from './regional.mjs'
import { browserSession } from './browser.mjs'
import { signIn } from './admin-tools.mjs'
import { adminCall, approval, exposure, identity, provision, registrationFor, staffData, switchRequest } from './staff.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'grants-'))
const report = {}
const subjects = identity()
const secrets = []
console.log('evidence', path.basename(dir))

async function run(cn, fixture, profile, actor, check) {
  await withHttp(cn, async origin => {
    const base = origin + '/' + fixture.prefix
    const urlList = []
    const metrics = await browserSession({ allowed: [origin], width: 1440, height: 960 }, async (page, _, context) => {
      page.on('request', request => urlList.push(request.url()))
      page.on('pageerror', err => console.log('browser', err.name))
      await signIn(page, base, actor, fixture.password)
      console.log('active', actor)
      const call = (...args) => adminCall(page, base, ...args)
      const issue = (payload, status) => call('switch', 'POST', { ...switchRequest(cn), ...payload }, status)
      await check({ page, base, origin, context, call, issue })
      const storage = await page.evaluate(() => JSON.stringify([localStorage, sessionStorage, document.cookie]))
      for (const value of secrets) {
        assert.ok(!storage.includes(value) && !urlList.some(url => url.includes(value)), 'browser exposure')
      }
      assert.ok(!urlList.some(url => /[?&](ticket|state)=/.test(url)))
    })
    assert.deepEqual(metrics.errors, [])
    report.browser = metrics.browser
  }, profile)
}

await withLab(async ([cn, intl]) => {
  try {
    const before = probe(intl).writes
    await preparePair([cn], source, manifest)
    const fixture = prepareLegacy(cn)
    report.closed = await legacy(cn, fixture)
    const { users, record } = provision(cn, fixture.password, subjects, true)
    const peer = 'http://127.0.0.1:' + await reservePort()
    const profile = registrationFor(cn, peer)
    assert.deepEqual(probe(intl).writes, before)
    await takeOffline(intl)
    const inspect = () => staffData(cn, 'report', { secrets })
    report.initial = inspect()
    assert.equal(report.initial.subjects, 2)
    await run(cn, fixture, profile, 'all', async ({ page, call, issue }) => {
      assert.equal(await page.locator('[data-admin-regions]').count(), 0)
      report.all = [await issue({}, 403), await call('grants?market=test-cn', 'GET', null, 403)]
    })
    await run(cn, fixture, profile, 'shared', async ({ page, base, origin, context, call, issue }) => {
      assert.equal(await page.locator('[data-open-grants]').count(), 0)
      const noCsrf = await context.request.post(base + '/regional/v1/switch', {
        headers: { Origin: origin, Accept: 'application/json' }, data: switchRequest(cn), maxRedirects: 0
      })
      assert.equal(noCsrf.status(), 419)
      const csrf = await page.locator('input[name="_token"]').first().inputValue()
      const wrong = await context.request.post(base + '/regional/v1/switch', {
        headers: { Origin: 'https://foreign.invalid', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        data: switchRequest(cn), maxRedirects: 0
      })
      assert.equal(wrong.status(), 403)
      assert.equal((await wrong.json()).error.code, 'ACTION_DENIED')
      report.refused = {
        csrf: noCsrf.status(), origin: wrong.status(),
        own: await issue({ target_region: 'CN' }, 422), foreign: await issue({ target_market: 'test-b' }, 403),
        version: await issue({ version: 1 }, 409), url: await issue({ return_key: 'https://foreign.invalid/' }, 422),
        extra: await issue({ db: 'cn' }, 422), source: await call('switch', 'POST', switchRequest(cn), 403, { 'X-Admin-Market': 'test-b' }),
        list: await call('grants?market=test-cn', 'GET', null, 403)
      }
      assert.equal(inspect().issued, 0)
      const grant = await issue({}, 200)
      assert.equal(grant.action, peer + '/admin/regional/v1/switch/accept')
      assert.equal(grant.method, 'POST')
      assert.equal(grant.fields.return_key, 'dashboard')
      for (const field of ['ticket', 'state']) {
        assert.ok(/^[a-f0-9]{64}$/.test(grant.fields[field]))
        secrets.push(grant.fields[field])
      }
      assert.equal(new Set(secrets).size, 2)
      assert.equal(await issue({}, 409), 'STATE_CONFLICT')
      report.issued = inspect()
      assert.equal(report.issued.live, 1)
      assert.ok(report.issued.maxLifetime > 0 && report.issued.maxLifetime <= 45)
    })
    await run(cn, fixture, profile, 'supervisor', async ({ page, call, issue }) => {
      const list = (query, status = 200) => call('grants?' + query, 'GET', null, status)
      const key = randomUUID()
      const update = (ref, data, expected, id = key) => call('grants/' + ref, 'PUT', data, expected, { 'Idempotency-Key': id })
      const query = 'market=test-cn&limit=1'
      const first = await list(query)
      assert.equal(first.items.length, 1)
      assert.ok(first.next_cursor)
      const second = await list(query + '&cursor=' + encodeURIComponent(first.next_cursor))
      assert.equal(second.items[0].ref, record.shared)
      assert.equal(second.next_cursor, null)
      assert.equal(await list('market=test-a&target_region=INTL&limit=1&cursor=' + encodeURIComponent(first.next_cursor), 409), 'CURSOR_STALE')
      assert.equal(await list('market=test-b&target_region=INTL', 403), 'ACTION_DENIED')
      const command = { target_region: 'INTL', market_scope: ['test-a'], actions: ['regional.enter'], reason: 'role_change', version: 1 }
      assert.equal(await update(record.supervisorRemote, command, 403), 'ACTION_DENIED')
      assert.equal(await update(record.shared, command, 404), 'NOT_VISIBLE')
      assert.equal(await update(record.sharedRemote, { ...command, actions: ['regional.enter', 'payment.refund'] }, 403), 'ACTION_DENIED')
      assert.equal(await update(record.sharedRemote, { ...command, reason: '' }, 422), 'VALIDATION_FAILED')
      assert.equal(await update(record.sharedRemote, { ...command, version: 4 }, 409), 'VERSION_CONFLICT')
      assert.equal(inspect().changes, 0)
      const box = page.locator('[data-ref="' + record.shared + '"]')
      await page.locator('[data-admin-regions] summary').click()
      await page.locator('[data-open-grants]').click()
      await box.waitFor()
      const modal = page.locator('dialog.staff-grants')
      report.dialog = []
      for (const width of [375, 1440]) {
        await page.setViewportSize({ width, height: 960 })
        const visible = await modal.evaluate(el => {
          const css = getComputedStyle(el)
          const rect = el.getBoundingClientRect()
          return { padding: css.paddingLeft, overflow: el.scrollWidth - el.clientWidth,
            inside: rect.left >= 0 && rect.right <= innerWidth }
        })
        assert.deepEqual(visible, { padding: '24px', overflow: 0, inside: true })
        report.dialog.push({ width, ...visible })
      }
      await box.locator('input[value="market.read"]').uncheck()
      await box.locator('select').selectOption('review')
      await page.screenshot({ path: path.join(dir, 'review.jpg'), type: 'jpeg', quality: 84 })
      page.once('dialog', dialog => dialog.accept())
      const [saved] = await Promise.all([page.waitForResponse(r => r.request().method() === 'PUT'),
        box.locator('button').click()])
      assert.equal(saved.status(), 200)
      await box.locator('input[value="market.read"]:not(:checked)').waitFor()
      report.review = inspect()
      assert.equal(report.review.revoked, 1)
      assert.equal(report.review.live, 0)
      await page.locator('[data-close]').click()
      const written = await update(record.sharedRemote, command, 200)
      assert.deepEqual(written, { ref: record.sharedRemote, status: 'active', version: 2, replayed: false })
      assert.deepEqual(await update(record.sharedRemote, command, 200), { ...written, replayed: true })
      assert.equal(await update(record.sharedRemote, { ...command, actions: [] }, 409), 'IDEMPOTENCY_CONFLICT')
      assert.equal(await update(record.sharedRemote, command, 409, randomUUID()), 'VERSION_CONFLICT')
      const revoke = { ...command, actions: [], reason: 'leave', version: 2 }
      assert.equal((await update(record.sharedRemote, revoke, 200, randomUUID())).status, 'revoked')
      report.result = inspect()
      assert.equal(report.result.receipts, 3)
      assert.equal(report.result.changes, 3)
      assert.deepEqual(report.result.reasons, ['review', 'role_change', 'leave'])
      const issued = await issue({}, 200)
      secrets.push(issued.fields.ticket, issued.fields.state)
      report.stop = approval(cn, { region: 'CN', issuer: 'qa-staff', mode: 'stop',
        approval_ref: randomUUID(), approved_by: users.supervisor })
      assert.equal(report.stop.count, 1)
      staffData(cn, 'expire', { subject: subjects.supervisor, region: 'INTL', market: 'test-a' })
      report.expired = await issue({}, 403)
    })
    await run(cn, fixture, registrationFor(cn, peer, { issue: false }), 'supervisor', async ({ issue }) => {
      report.off = await issue({}, 503)
      assert.equal(report.off, 'FEATURE_DISABLED')
    })
    report.final = inspect()
    assert.equal(report.final.live, 0)
    assert.equal(report.final.revoked, 2)
    report.filesExamined = exposure(cn, secrets)
    report.browserExposures = 0
    report.rollback = await legacy(cn, fixture)
    assert.deepEqual(report.rollback, report.closed)
    fs.writeFileSync(path.join(dir, 'grants.json'), JSON.stringify(report, null, 2) + '\n', { flag: 'wx' })
    console.log('grants', report.final, report.off)
  } catch (error) {
    console.log('stopped', error.name, error.message.slice(0, 155), error.stack.split('\n').filter(x => /staff\.mjs|admin-grants/.test(x)).slice(0, 2))
    throw error
  }
})
