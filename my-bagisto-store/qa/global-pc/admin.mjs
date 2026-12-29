import assert from 'node:assert/strict'
import { randomBytes, createHash } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { here, withLab } from './lab.mjs'
import { copyBackend, php, withHttp } from './backend.mjs'
import { browserSession } from './browser.mjs'
import { pest } from './pest.mjs'

export const suites = ['Dashboard/DashboardTest', 'Settings/RoleTest', 'Reporting/SalesReportTest',
  'Customers/CustomersTest', 'Sales/OrdersTest'].map(x => 'Admin/tests/Feature/' + x + '.php')

export async function captureAdmin(t, output, { seed = true, installed = false,
  password = 'Qa9!' + randomBytes(12).toString('hex'), profile = null } = {}) {
  const data = php(t, 'app', 'admin.php', [], installed ? {} : { password })
  assert.equal(data.actors, 2)
  assert.match(data.prefix, /^[a-zA-Z0-9_-]+$/)
  if (seed) {
    const { guestOrder } = php(t, 'app', 'fixtures.php', ['fixtures'], { password, guest: randomBytes(16).toString('hex') }).values
    php(t, 'app', 'admin.php', [], { guestOrder })
  }
  const report = { permissions: data.permissions, actors: {}, failures: [] }
  const check = (ok, where) => { if (!ok) report.failures.push(where) }
  await withHttp(t, async origin => {
    const base = origin + '/' + data.prefix
    const pre = await fetch(base + '/dashboard', { redirect: 'manual', signal: AbortSignal.timeout(15000) })
    report.guest = [pre.status, new URL(pre.headers.get('location') || '/', origin).pathname]
    check(pre.status === 302 && report.guest[1] === '/' + data.prefix + '/login', 'guest redirect')
    await pre.arrayBuffer()
    for (const actor of ['ordinary', 'all']) {
      const result = report.actors[actor] = { network: [], refused: [], checks: {} }
      let step = 'start', snap
      try {
        result.metrics = await browserSession({ allowed: [origin], width: 1440, height: 960 },
          async (page, metrics, context) => {
            page.setDefaultTimeout(18000)
            page.on('response', r => {
              const url = new URL(r.url())
              if (url.origin === origin && (url.pathname.startsWith('/' + data.prefix) || r.status() >= 400)) {
                const stat = url.pathname.endsWith('/stats') ? url.searchParams.get('type') : ''
                result.network.push([r.request().method(), url.pathname + (stat ? '?type=' + stat : ''), r.status()])
              }
            })
            const ready = () => page.waitForLoadState('networkidle', { timeout: 30000 })
            snap = name => page.screenshot({ path: path.join(output, actor + '-' + name + '.jpg'),
              type: 'jpeg', quality: 82, animations: 'disabled' })
            const go = async route => {
              step = route
              const response = await page.goto(base + '/' + route, { waitUntil: 'load', timeout: 30000 })
              result.checks[route] = response.status()
              await ready()
              return response.status()
            }
            try {
              check(await go('login') === 200, actor + '-login')
              await snap('login')
              const login = async pass => {
                await page.locator('input[name="email"]:visible').first().fill(actor + '@example.invalid')
                await page.locator('input[name="password"]:visible').first().fill(pass)
                const [response] = await Promise.all([
                  page.waitForResponse(r => r.request().method() === 'POST' && r.url() === base + '/login'),
                  page.locator('form button:visible').last().click()
                ])
                return response.status()
              }
              step = 'bad-login'
              const rejected = await login('wrong-qa-login')
              await page.waitForURL(base + '/login', { waitUntil: 'networkidle' })
              check(rejected === 302 && page.url() === base + '/login', actor + '-invalid-login')
              step = 'login-submit'
              check(await login(password) === 302, actor + '-session')
              await page.waitForURL(base + '/dashboard', { waitUntil: 'networkidle', timeout: 45000 })
              await snap('dashboard')
              check(await page.locator('[data-admin-regions]').count() === 0, actor + '-no-switch')
              if (profile) {
                const direct = await context.request.get(base + '/regional/v1/contexts', { maxRedirects: 0 })
                check(direct.status() === 403 && (await direct.json()).error?.code === 'ACTION_DENIED', actor + '-no-context')
              }
              result.menu = await page.locator('a[href]').evaluateAll(links => Array.from(new Set(links
                .filter(a => a.getBoundingClientRect().width > 0 && a.origin === location.origin)
                .map(a => a.pathname))).sort())
              result.cookies = (await context.cookies()).map(({ name, path, sameSite, httpOnly, secure }) =>
                ({ name, path, sameSite, httpOnly, secure })).sort((x, y) => x.name.localeCompare(y.name))
              check(result.menu.every(s => !s.includes('/regional')) && !result.network.some(r => r[1].includes('/regional')), actor + '-new-menu')
              const local = async (route, extra = {}) => {
                step = route.split('?')[0]
                const res = await context.request.get(base + '/' + route, { maxRedirects: 0, timeout: 22000, ...extra })
                const bytes = await res.body()
                const entry = { status: res.status(), bytes: bytes.length,
                  type: res.headers()['content-type']?.split(';')[0], download: !!res.headers()['content-disposition'] }
                if (entry.download) entry.sha256 = createHash('sha256').update(bytes).digest('hex')
                if (entry.type === 'application/json') entry.keys = Object.keys(await res.json()).sort()
                result.checks[route] = entry
                await res.dispose()
                return entry
              }
              if (actor === 'ordinary') {
                for (const route of ['customers', 'sales/orders', 'reporting/sales']) {
                  const response = await local(route)
                  check([401, 403].includes(response.status), actor + '-' + route)
                  result.refused.push(response.status)
                }
              } else {
                for (const route of ['customers', 'sales/orders', 'catalog/products', 'reporting/sales']) {
                  check(await go(route) === 200, 'all-' + route)
                  if (route === 'sales/orders') {
                    const html = await page.locator('body').innerText()
                    check(html.includes('QA-HIST-01') && html.includes('199.00'), 'order-base-price')
                  }
                  await snap(route.replace('/', '-'))
                }
                const listing = await local('customers?pagination[page]=1&pagination[per_page]=10',
                  { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
                check(listing.status === 200 && listing.keys?.includes('records'), 'customers-data')
                const query = '?type=total-sales&start=2026-12-01&end=2026-12-30&period=day'
                const stats = await local('reporting/sales/stats' + query)
                check(stats.status === 200 && stats.keys?.includes('statistics'), 'sales-stats')
                const file = await local('reporting/sales/export' + query + '&format=csv')
                check(file.status === 200 && file.download && file.bytes > 0, 'sales-export')
                check(await go('account') === 200, 'account')
                step = 'account-edit'
                const name = page.locator('input[name="name"]:visible').first()
                await name.fill('QA Updated')
                await page.locator('input[name="current_password"]:visible').first().fill(password)
                const [changed] = await Promise.all([
                  page.waitForResponse(r => ['PUT', 'POST'].includes(r.request().method()) && r.url() === base + '/account'),
                  page.locator('button.primary-button:visible').first().click()
                ])
                check(changed.status() === 302, 'account-save')
                await page.waitForURL(base + '/account', { waitUntil: 'networkidle' })
                await go('account')
                check(await name.inputValue() === 'QA Updated', 'account-confirm')
                await snap('account')
              }
              step = 'logout'
              // 保留无 CSRF 的拒绝样本，并验证原下拉菜单内表单可正常退出。
              const rejectedLogout = await context.request.delete(base + '/logout', { maxRedirects: 0 })
              result.noCsrf = rejectedLogout.status()
              check(result.noCsrf === 419, actor + '-csrf')
              const stillValid = await local('dashboard')
              check(stillValid.status === 200, actor + '-rejected-logout')
              await page.locator('button.rounded-full.bg-blue-400:visible').first().click()
              const [exit] = await Promise.all([
                page.waitForResponse(r => r.url() === base + '/logout' && r.request().method() === 'POST'),
                page.locator('a[href$="/logout"]:visible').first().click()
              ])
              await page.waitForURL(base + '/login', { waitUntil: 'networkidle' })
              result.logout = [exit.status(), new URL(page.url()).pathname]
              const signedOut = await local('dashboard')
              check(exit.status() === 302 && signedOut.status === 302, actor + '-logout')
            } catch (e) {
              result.error = { type: e.name, step, line: e.stack.match(/admin\.mjs:\d+/)?.[0],
                page: new URL(page.url()).pathname, errors: metrics.errors }
              await snap('failure').catch(() => {})
              throw e
            }
          })
        check(result.network.every(([, , status]) => status < 500), actor + '-network')
        check(result.network.some(([, path, status]) => path.endsWith('dashboard/stats?type=today') && status === 200), actor + '-today')
        check(result.metrics.errors.length === 0, actor + '-browser')
      } catch (e) {
        report.failures.push(actor + '-' + step + '-' + e.name)
      }
      console.log(actor, result.error || result.checks, result.network.filter(x => x[2] >= 400).slice(0, 4))
    }
  }, profile)
  const after = php(t, 'app', 'admin.php')
  report.edited = after.edited
  check(after.edited === 1, 'edit-db')
  console.log('admin', report.failures)
  return report
}

if (path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [source, parent] = process.argv.slice(2).map(x => path.resolve(x))
  const dir = fs.mkdtempSync(path.join(parent, 'admin-'))
  const save = (name, data) => fs.writeFileSync(path.join(dir, name + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })
  console.log('evidence', path.basename(dir))
  await withLab(async ([cn]) => {
    copyBackend(cn, source)
    save('schema', php(cn, 'schema', 'migrate.php'))
    // 旧测试要求空业务数据。其事务回滚后再录入浏览器对照样本。
    const tests = pest(cn, suites)
    save('pest', tests)
    const additional = 'Admin/tests/Feature/Customers/LegacyCustomerEvidenceTest.php'
    const target = path.join(cn.app, 'packages/Webkul', additional)
    fs.copyFileSync(path.join(here, 'customer-evidence.php'), target, fs.constants.COPYFILE_EXCL)
    const supplemental = pest(cn, [additional])
    save('customer-evidence', supplemental)
    if (supplemental.status !== 0 || !supplemental.summary.some(s => /^Tests:\s+5 passed/.test(s))) process.exitCode = 1
    const report = await captureAdmin(cn, dir)
    save('admin', report)
    if (report.failures.length || tests.status !== 0 || !tests.summary.some(s => s.startsWith('Tests:'))) process.exitCode = 1
  })
}
