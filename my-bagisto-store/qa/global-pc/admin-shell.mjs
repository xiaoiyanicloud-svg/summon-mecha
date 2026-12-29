import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, probe, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { deploy, legacy, registration } from './regional.mjs'
import { browserSession } from './browser.mjs'
import { withWorkspace, staffLogin } from './workspace.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'workspace-'))
console.log('evidence', path.basename(dir))
const report = {}
const fail = (message, status) => message + ' got ' + status
const compare = async (response, status) => {
  assert.equal(response.status(), status, fail(new URL(response.url()).pathname, response.status()))
  return response
}

async function exercise(t, password, subjects) {
  await withWorkspace(t, async (origin, base) => {
    const metrics = await browserSession({ allowed: [origin], width: 1440, height: 920 }, async (page, _, context) => {
      page.on('pageerror', error => console.log('browser', error.name))
      page.on('response', response => {
        if (response.status() >= 500) console.log('failed response', new URL(response.url()).pathname, response.status())
      })
      const get = async (url, status) => compare(await context.request.get(base + url, { maxRedirects: 0 }), status)
      const api = async (url, status = 200) => {
        const result = await page.evaluate(async url => {
          const res = await fetch(url, { cache: 'no-store' })
          return [res.status, await res.json()]
        }, base + '/regional/v1/' + url)
        assert.equal(result[0], status, fail(url, result[0]))
        assert.ok(result[1].meta.request_id)
        return result[1].data
      }
      const snap = name => page.screenshot({ path: path.join(dir, name + '.jpg'), type: 'jpeg', quality: 85 })
      const logout = async () => {
        await page.locator('[data-logout] button').click()
        await page.waitForURL(base + '/login', { waitUntil: 'networkidle' })
      }
      const list = async () => page.locator('[data-navigate=market] option').allTextContents()
      const login = (name, status) => staffLogin(page, base, name, password, status)
      const stats = { legacy: {}, auth: {}, widths: [] }
      const paths = ['/customers', '/sales/orders', '/catalog/products', '/settings/users', '/reporting/sales/export',
        '/notification', '/account', '/login/', '/regional/v1/unknown', '/dashboard/../unknown']
      for (const route of paths) stats.legacy[route] = (await get(route, 404)).status()
      assert.equal((await fetch(origin + '/pc-api/v1/markets')).status, 404)
      const csrf = await context.request.post(base + '/login', { headers: { Origin: origin }, form: {}, maxRedirects: 0 })
      assert.equal(csrf.status(), 419, fail('CSRF', csrf.status()))
      stats.noCsrf = csrf.status()
      for (const source of ['null', 'https://foreign.invalid']) {
        const res = await context.request.post(base + '/login', { headers: { Origin: source }, form: {}, maxRedirects: 0 })
        assert.equal(res.status(), 404)
      }
      console.log('login')
      await login('noaccess', 403)
      await login('limited')
      await api('markets', 403)
      assert.equal(await page.locator('nav a,table').count(), 0)
      await logout()
      await login('agent')
      assert.deepEqual(await list(), ['test-a'])
      const access = await api('contexts')
      stats.auth = access
      assert.deepEqual(access.actions.INTL['test-a'], ['regional.enter', 'market.read'])
      const rows = (await api('markets')).items
      assert.equal(rows.length, 3)
      assert.ok(rows.every(x => x.code === 'test-a' && x.currency === 'USD'))
      await api('markets?market=test-b', 403)
      await api('markets?market=test-cn', 403)
      await api('markets?export=1', 400)
      await api('markets?market%5B%5D=test-a', 400)
      for (const query of ['market=test-b', 'module=orders']) {
        const direct = await page.evaluate(async url => (await fetch(url)).status, base + '/dashboard?' + query)
        assert.equal(direct, 403)
      }
      await snap('agent')
      const filter = page.locator('[name=enabled]')
      const apply = async value => {
        await filter.selectOption(value)
        await page.locator('[data-filter] button').click()
        assert.equal(await page.locator('[data-stale]:visible').count(), 0)
        await page.waitForFunction(n => document.querySelectorAll('[data-setting]:not([hidden])').length === n, value === 'off' ? 1 : 2)
      }
      await apply('off')
      await page.reload({ waitUntil: 'networkidle' })
      assert.equal(await filter.inputValue(), 'off')
      const state = () => page.evaluate(() => Object.keys(sessionStorage).filter(x => x.startsWith('regional.')))
      const agentKey = (await state())[0]
      assert.match(agentKey, /^regional\.[a-f0-9]{64}$/)
      await logout()
      assert.deepEqual(await state(), [])
      await page.evaluate(key => sessionStorage.setItem(key, 'off'), agentKey)
      await login('manager')
      console.log('manager')
      assert.deepEqual(await list(), ['test-a', 'test-b'])
      assert.equal(await filter.inputValue(), 'all')
      await apply('on')
      assert.equal((await state()).length, 2)
      const choose = page.locator('[data-navigate=market]')
      await filter.selectOption('off')
      let prompts = 0
      const confirm = accept => page.once('dialog', async dialog => {
        assert.equal(dialog.type(), 'confirm')
        prompts++
        await (accept ? dialog.accept() : dialog.dismiss())
      })
      confirm(false)
      await choose.selectOption('test-b')
      assert.equal(await choose.inputValue(), 'test-a')
      assert.equal(await filter.inputValue(), 'off')
      confirm(true)
      await choose.selectOption('test-b')
      await page.waitForURL(/dashboard\?market=test-b&lang=zh_CN$/, { waitUntil: 'networkidle' })
      assert.equal(prompts, 2)
      assert.equal(await filter.inputValue(), 'all')
      assert.match(await page.locator('section').innerText(), /JPY/)
      await apply('off')
      assert.equal((await state()).length, 3)
      await page.goBack({ waitUntil: 'networkidle' })
      assert.equal(await choose.inputValue(), 'test-a')
      assert.equal(await filter.inputValue(), 'on')
      stats.prompts = prompts
      stats.scopedKeys = (await state()).length
      for (const [language, width] of [['zh_CN', 1440], ['en', 1024], ['ja', 720], ['zh_CN', 375]]) {
        await page.setViewportSize({ width, height: 920 })
        if (await page.locator('[data-navigate=lang]').inputValue() !== language) {
          await page.locator('[data-navigate=lang]').selectOption(language)
          await page.waitForURL('**/dashboard?market=test-a&lang=' + language, { waitUntil: 'networkidle' })
        }
        assert.equal(await filter.inputValue(), 'on')
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)
        assert.ok(overflow <= 1, 'overflow ' + width + ' ' + overflow)
        stats.widths.push({ language, width, overflow })
        await snap('manager-' + width)
      }
      await page.locator('[data-theme]').click()
      await page.locator('html.dark').waitFor()
      stats.cookies = (await context.cookies()).filter(x => x.name.endsWith('-admin')).map(({ name, secure, httpOnly, path }) =>
        ({ name, secure, httpOnly, path }))
      assert.equal(stats.cookies.length, 1)
      assert.ok(stats.cookies[0].secure && stats.cookies[0].httpOnly)
      assert.equal(stats.cookies[0].path, '/')
      assert.equal(await page.evaluate(() => localStorage.getItem('datagrids')), null)
      assert.equal(php(t, 'schema', 'workspace-fixture.php', ['revoke'], { subject: subjects.manager }).valid, 2)
      await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')))
      await page.locator('[data-stale]').waitFor()
      assert.equal(await page.locator('table,nav,form').count(), 0)
      await api('contexts', 403)
      await api('markets', 403)
      stats.revoked = true
      await snap('expired')
      await login('agent')
      await logout()
      stats.relogin = true
      report.staff = stats
    })
    assert.deepEqual(metrics.errors, [])
    assert.equal(metrics.blocked, 0)
    report.browser = metrics
  })
}

await withLab(async pair => {
  try {
    const [cn, intl] = pair
    await preparePair(pair, source, manifest, ['intl'])
    const fixture = prepareLegacy(cn)
    report.closed = await legacy(cn, fixture)
    const { pin } = registration(intl)
    deploy(intl, pin, { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] })
    deploy(intl, { ...pin, modules: ['admin.access'] })
    php(intl, 'schema', 'entry-fixture.php')
    const subjects = Object.fromEntries(['manager', 'agent', 'limited', 'noaccess'].map(name => [name, randomUUID()]))
    assert.equal(php(intl, 'schema', 'workspace-fixture.php', ['seed'], { password: fixture.password, subjects }).valid, 4)
    console.log('deployed')
    const before = probe(cn).writes
    await exercise(intl, fixture.password, subjects)
    await withWorkspace(intl, async (_, base) => {
      const response = await fetch(base + '/login', { redirect: 'manual' })
      assert.equal(response.status, 404)
      report.disabled = response.status
    }, false)
    assert.deepEqual(probe(cn).writes, before)
    report.crossWrites = 0
    await takeOffline(intl)
    report.rollback = await legacy(cn, fixture)
    assert.deepEqual(report.rollback, report.closed)
    fs.writeFileSync(path.join(dir, 'shell.json'), JSON.stringify(report, null, 2) + '\n', { flag: 'wx' })
    console.log('verified', report.staff.widths, report.disabled)
  } catch (error) {
    console.log(error.name, error.message.slice(0, 360), error.stack.split('\n').filter(x => /admin-shell|workspace.mjs/.test(x)).slice(0, 3))
    throw error
  }
})
