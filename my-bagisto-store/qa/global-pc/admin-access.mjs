import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, probe, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php, withHttp } from './backend.mjs'
import { prepareLegacy, adminSession } from './profile.mjs'
import { deploy, legacy, registration } from './regional.mjs'
import { captureAdmin } from './admin.mjs'
import { compareAdmin } from './compare-admin.mjs'
import { browserSession } from './browser.mjs'
import { staffProfile, signIn, adminContext } from './admin-tools.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'admin-scope-'))
console.log('evidence', path.basename(dir))
const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })
const report = {}
const baseline = JSON.parse(fs.readFileSync(path.resolve(source, '../docs/global-pc/evidence/admin/admin.json')))
const key = 'admin.access'

async function test([cn, intl]) {
  await preparePair([cn], source, manifest)
  const fixture = prepareLegacy(cn)
  const { password, prefix } = fixture
  const profile = staffProfile(cn)
  const audit = path.join(cn.app, 'storage/framework/qa-legacy-queries')
  const before = probe(intl).writes
  fs.writeFileSync(audit, '', { flag: 'wx' })
  report.closed = await legacy(cn, fixture)
  const pin = registration(cn).pin
  assert.equal(deploy(cn, { ...pin, modules: [key] }, null, true), 'REGION_UNAVAILABLE')
  assert.equal(deploy(cn, pin).applied, true)
  php(cn, 'schema', 'entry-fixture.php')
  assert.equal(deploy(cn, { ...pin, modules: ['missing'] }, null, true), 'REGION_UNAVAILABLE')
  report.plan = deploy(cn, { ...pin, modules: [key] }).modules
  assert.equal(report.plan[key], 'installed')
  report.repeat = deploy(cn, { ...pin, modules: [key] }).modules
  assert.equal(report.repeat[key], 'verified')
  assert.deepEqual(await legacy(cn, fixture), report.closed)
  const trace = fs.readFileSync(audit, 'utf8')
  assert.match(trace, /^\.+$/)
  report.closedQueries = trace.length
  fs.renameSync(audit, path.join(cn.dir, 'before-admin-audit'))
  const bad = async (name, change) => withHttp(cn, async origin => {
    const cookie = await adminSession(origin, prefix, password)
    const get = async route => fetch(origin + '/' + prefix + '/' + route, {
      headers: { Cookie: cookie }, redirect: 'manual', signal: AbortSignal.timeout(15000)
    })
    const res = await get('regional/v1/contexts')
    assert.equal(res.status, 503, name)
    assert.equal((await res.json()).error.code, 'REGION_UNAVAILABLE')
    const home = await get('dashboard')
    assert.equal(home.status, 200)
    assert.doesNotMatch(await home.text(), /data-admin-regions/)
    report[name] = [res.status, home.status]
  }, { ...profile, ...change })
  await bad('wrongRegion', { region: 'CN', uuid: intl.uuid })
  await bad('wrongUser', { account: 'unknown@127.0.0.1' })
  assert.deepEqual(probe(intl).writes, before)
  report.foreignWrites = 0
  await takeOffline(intl)
  console.log('modules', report.plan, 'international offline')
  const browser = await captureAdmin(cn, dir, { installed: true, seed: false, profile, password })
  save('admin', browser)
  report.delta = compareAdmin(baseline, browser)
  console.log('P00 delta', report.delta)
  assert.deepEqual(report.delta, [])
  const action = (name, data = {}) => php(cn, 'schema', 'admin-access-fixture.php', [name], data)
  report.seed = action('seed', { password, subject: randomUUID() })
  assert.equal(report.seed.grants, 4)
  await withHttp(cn, async origin => {
    const base = origin + '/' + prefix
    const metrics = await browserSession({ allowed: [origin], width: 1440, height: 960 }, async (page, _, context) => {
      const client = context.request
      const direct = (status, ...args) => adminContext(client, base, status, ...args)
      const panel = page.locator('[data-admin-regions]')
      const calls = []
      page.on('request', req => {
        const url = new URL(req.url())
        if (url.pathname.includes('/regional/')) calls.push(url.pathname)
      })
      report.guest = await direct(403)
      await signIn(page, base, 'dual', password)
      const scope = report.context = await direct(200)
      assert.deepEqual(scope, {
        current: 'CN', allowed_regions: ['CN', 'INTL'], markets: { CN: ['test-cn'], INTL: ['test-a'] },
        actions: { CN: { 'test-cn': ['regional.enter', 'regional.switch'] },
          INTL: { 'test-a': ['regional.enter', 'regional.switch'] } }, grant_version: 7
      })
      assert.equal(await direct(400, '?region_override=INTL'), 'INVALID_REQUEST')
      assert.equal(await direct(503, '', { 'X-Region': 'INTL' }), 'REGION_UNAVAILABLE')
      assert.equal(await direct(503, '', { Origin: 'https://untrusted.invalid' }), 'REGION_UNAVAILABLE')
      await panel.locator('summary').click()
      const label = await panel.innerText()
      assert.ok(label.includes('test-a') && label.includes('test-cn') && !label.includes('test-b') && !label.includes('unlisted'))
      assert.equal(await panel.locator('form,button,a').count(), 0)
      report.viewports = []
      for (const width of [1440, 1024, 720, 375]) {
        await page.setViewportSize({ width, height: 960 })
        const bounds = await panel.locator('div').first().boundingBox()
        assert.ok(bounds && bounds.x >= 0 && bounds.x + bounds.width <= width + 1, 'panel bounds ' + width)
        const overflow = await page.locator('header').first().evaluate(node => node.scrollWidth - node.clientWidth)
        report.viewports.push({ width, overflow, panel: [bounds.x, bounds.width] })
        assert.ok(overflow <= 1, 'header overflow at ' + width + ': ' + overflow)
        await page.screenshot({ path: path.join(dir, 'authorized-' + width + '.jpg'), type: 'jpeg', quality: 84 })
      }
      await page.setViewportSize({ width: 1440, height: 960 })
      await panel.locator('summary').click()
      const theme = page.locator('header .icon-dark, header .icon-light').first()
      await theme.click()
      await page.locator('header .icon-light').first().waitFor({ state: 'visible' })
      await theme.click()
      await page.locator('header .icon-dark').first().waitFor({ state: 'visible' })
      report.revoked = action('revoke')
      const next = await direct(200)
      assert.deepEqual(next.allowed_regions, ['CN'])
      assert.equal(next.grant_version, 8)
      await page.reload({ waitUntil: 'networkidle' })
      assert.equal(await panel.count(), 0)
      assert.equal(action('restore').version, 9)
      assert.deepEqual((await direct(200)).allowed_regions, ['CN', 'INTL'])
      assert.equal(action('unlink').version, 10)
      report.unlinked = await direct(403)
      await page.reload({ waitUntil: 'networkidle' })
      assert.equal(await panel.count(), 0)
      assert.deepEqual(calls, [])
      report.extraCalls = calls.length
    })
    assert.deepEqual(metrics.errors, [])
    report.browser = metrics.browser
  }, profile)
  fs.writeFileSync(audit, '', { flag: 'wx' })
  report.rollback = await legacy(cn, fixture)
  assert.deepEqual(report.rollback, report.closed)
  const traceAfter = fs.readFileSync(audit, 'utf8')
  assert.match(traceAfter, /^\.+$/)
  report.rollbackQueries = traceAfter.length
  report.foreignOrNewWhenClosed = 0
  console.log('scope', report.context.allowed_regions, report.viewports, 'rollback', traceAfter.length)
  save('access', report)
}

await withLab(async pair => {
  try {
    await test(pair)
  } catch (error) {
    console.log('stopped', error.name, error.message.slice(0, 380), error.stack.split('\n').find(x => x.includes('admin-access.mjs')))
    throw error
  }
})
