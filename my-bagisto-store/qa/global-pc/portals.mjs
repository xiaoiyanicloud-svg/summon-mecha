import assert from 'node:assert/strict'
import { withHttp } from './backend.mjs'
import { browserSession } from './browser.mjs'

// 只用于集成边界。扩展表创建前后复用合成浏览器会话，旧接口始终经过原内核。
export async function portalReplay(cn, fixture, migrate) {
  const report = { pages: {}, requests: [] }
  await withHttp(cn, async origin => {
    const metrics = await browserSession({ allowed: [origin], width: 1440, height: 900 }, async page => {
      page.setDefaultTimeout(20000)
      page.on('response', response => {
        const path = new URL(response.url()).pathname
        if (response.request().isNavigationRequest() || path.startsWith('/pc-api/')) {
          report.requests.push([response.request().method(), path, response.status()])
        }
      })
      const check = async (name, expected) => {
        const response = await page.goto(origin + '/' + name, { waitUntil: 'load' })
        assert.equal(response.status(), expected, name)
        assert.equal(page.url(), origin + '/' + name)
        const required = await page.locator('[required][name]').evaluateAll(nodes => nodes.map(n => n.name))
        return { status: response.status(), required, title: await page.title() }
      }
      // 商家未入驻分支重定向时没有消费 Laravel 共享的 intended。分别核验独立门户与同浏览器顺序。
      const login = async (tab, name, landing) => {
        const pre = await tab.goto(origin + '/' + name, { waitUntil: 'load' })
        assert.equal(pre.status(), 200)
        assert.equal(new URL(tab.url()).pathname, '/' + name + '/login')
        const required = await tab.locator('[required][name]').evaluateAll(nodes => nodes.map(n => n.name))
        assert.deepEqual(required, ['email', 'password'])
        await tab.locator('input[name=email]').fill('case01@example.invalid')
        await tab.locator('input[name=password]').fill(fixture.password)
        const [reply] = await Promise.all([
          tab.waitForResponse(r => r.url() === origin + '/' + name + '/login' && r.request().method() === 'POST'),
          tab.locator('form button[type=submit]').first().click()
        ])
        assert.equal(reply.status(), 302)
        assert.equal(new URL(reply.headers().location, origin).pathname, '/' + landing)
        await tab.waitForURL(origin + '/' + landing, { waitUntil: 'load' })
        return required
      }
      const direct = async () => {
        const isolated = await browserSession({ allowed: [origin], width: 1440, height: 900 }, async tab => {
          await login(tab, 'dev', 'dev')
          const response = await tab.reload({ waitUntil: 'load' })
          assert.equal(response.status(), 200)
          assert.equal(tab.url(), origin + '/dev')
        })
        assert.deepEqual(isolated.errors, [])
        return 200
      }
      report.directBefore = await direct()
      for (const [name, status] of [['merchant', 403], ['dev', 200]]) {
        const required = await login(page, name, 'merchant')
        report.pages[name] = { required, before: await check(name, status) }
      }
      const sample = async () => {
        const results = {}
        for (const [route, expected, body] of [['portal/backends', 200], ['scenes', 200],
          ['scene-requests', 401, {}], ['ai/conversations/sync', 401, {}], ['summon-stream', 200, { q: '合成测试机型' }]]) {
          const response = await fetch(origin + '/api/' + route, {
            method: body ? 'POST' : 'GET', redirect: 'manual', signal: AbortSignal.timeout(15000),
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Guest-Key': fixture.guest },
            body: body && JSON.stringify(body)
          })
          const raw = await response.text()
          const type = response.headers.get('content-type')?.split(';')[0]
          assert.equal(response.status, expected, route)
          const json = type === 'application/json' ? JSON.parse(raw) : null
          const fields = json ? Object.keys(json).sort() : [...raw.matchAll(/^event: ([a-z_]+)/gm)].map(m => m[1])
          assert.ok(fields.length > 0, route)
          results[route] = { status: response.status, fields, type }
        }
        return results
      }
      report.before = await sample()
      migrate()
      report.after = await sample()
      assert.deepEqual(report.after, report.before)
      for (const [name, item] of Object.entries(report.pages)) {
        item.after = await check(name, item.before.status)
        assert.deepEqual(item.after, item.before)
      }
      report.directAfter = await direct()
      // 迁移后重新走同一顺序，校验原交叉回跳。保留原商家和开发者会话重载断言。
      const second = await browserSession({ allowed: [origin], width: 1440, height: 900 }, async tab => {
        for (const name of ['merchant', 'dev']) {
          assert.deepEqual(await login(tab, name, 'merchant'), report.pages[name].required)
        }
        const res = await tab.goto(origin + '/dev', { waitUntil: 'load' })
        assert.equal(res.status(), 200)
        assert.equal(tab.url(), origin + '/dev')
      })
      assert.deepEqual(second.errors, [])
      report.interleaved = { before: '/merchant', after: '/merchant', direct: '/dev' }
      assert.ok(!report.requests.some(row => row[1].startsWith('/pc-api/')))
    })
    assert.deepEqual(metrics.errors, [])
    report.browser = metrics.browser
    report.errors = metrics.errors
  })
  return report
}

export async function closedSite(base) {
  const checks = []
  const requests = []
  const metrics = await browserSession({ allowed: [base], width: 1440, height: 900 }, async page => {
    page.on('request', req => {
      const path = new URL(req.url()).pathname
      if (path.startsWith('/pc-api/')) requests.push(path)
    })
    for (const path of ['/', '/en/', '/ja/']) {
      const response = await page.goto(base + path, { waitUntil: 'load', timeout: 30000 })
      assert.equal(response.status(), 200)
      await page.locator('.dir-btn--service[data-flow="rent"]').click()
      await page.locator('#summonInput').fill('Synthetic robot service evaluation, no delivery requested.')
      const turn = page.waitForResponse(r => r.url() === base + '/api/advisor/turn' && r.request().method() === 'POST')
      await page.locator('#summonBtn').click()
      const reply = await turn
      assert.equal(reply.status(), 200)
      assert.equal((await reply.json()).flow, 'rent')
      await page.waitForFunction(() => document.querySelector('#advisorReviewConfirm') && !document.querySelector('#summonBtn').disabled)
      const visible = await page.locator('.dir-btn--service:visible').count()
      assert.equal(visible, 6)
      checks.push({ path, status: response.status(), visible, advisor: true })
    }
  })
  assert.deepEqual(requests, [])
  assert.deepEqual(metrics.errors, [])
  return { checks, requests, errors: metrics.errors }
}
