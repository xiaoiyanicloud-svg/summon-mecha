import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { browserSession, withH5 } from './browser.mjs'

export async function h5(build, output, api = {}) {
  const { origin, credentials, product = 1 } = api
  return withH5(build, base => browserSession({ allowed: [base], proxyApi: origin, width: 375, height: 812 },
    async (page, metrics) => {
      const snap = async (name) => page.screenshot({ path: path.join(output, 'h5-' + name + '.jpg'),
        type: 'jpeg', quality: 86, animations: 'disabled' })
      await page.addInitScript(() => {
        if (!sessionStorage.getItem('qa-initialized')) {
          sessionStorage.setItem('qa-initialized', 'yes')
          localStorage.setItem('robotTab', 'rent')
          localStorage.setItem('robotBrand', 'yushu')
          localStorage.setItem('robotType', 'humanoid')
        }
      })
      const go = route => page.goto(base + '/#/' + route, { waitUntil: 'load', timeout: 18000 })
      await go('pages/robot/index')
      const active = page.locator('.tob-sub-pill.active:visible')
      await active.waitFor()
      metrics.deepLink = { tab: (await active.innerText()).trim(), brand: (await page.locator('.brand-item.active:visible').first().innerText()).trim(),
        ignored: await page.evaluate(() => ['robotTab', 'robotBrand', 'robotType'].filter(k => !!localStorage.getItem(k))) }
      await page.waitForLoadState('networkidle')
      await snap('rent')
      await page.locator('.tob-sub-pill:visible').filter({ hasText: '购买' }).first().click()
      await page.locator('.enterprise-banner:visible').first().click()
      await page.waitForURL(/pages\/scene\/request/)
      metrics.localDraft = await page.evaluate(() => (localStorage.getItem('scene_request_v1:guest') || '').includes('采购定制'))
      assert.equal(metrics.localDraft, true)
      if (origin) {
        const form = page.locator('textarea:visible').first()
        await form.waitFor()
        metrics.purchaseConsultation = (await form.inputValue()).includes('采购定制')
        assert.equal(metrics.purchaseConsultation, true)
      } else {
        await page.getByText(/加载失败|网络|重试/).first().waitFor()
      }
      await snap('request')
      await go('pages/order/checkout?productId=' + product + '&type=buy&qty=1&price=125&name=' + encodeURIComponent('合成测试机甲'))
      const login = page.locator('.login-guard-btn:visible').first()
      await login.waitFor()
      await snap('guest')
      await login.click()
      const email = page.locator('.auth-input input:visible').first()
      await email.waitFor()
      await snap('login')
      metrics.guestLoginPrompt = true
      if (credentials) {
        await email.fill(credentials.email)
        const password = page.locator('.auth-input input:visible').nth(1)
        await password.fill('wrong-qa-value')
        await page.locator('.agree-box:visible').click()
        const submit = page.locator('.auth-submit-btn:visible')
        const signIn = async () => {
          const returned = page.waitForResponse(r => r.url().includes('/api/customer/login') && r.request().method() === 'POST')
          await submit.click()
          return (await returned).status()
        }
        metrics.invalidLogin = await signIn()
        assert.equal(metrics.invalidLogin, 403)
        await password.fill(credentials.password)
        const addresses = page.waitForResponse(r => r.url().includes('/api/customer/addresses') && r.request().method() === 'GET')
        metrics.validLogin = await signIn()
        metrics.addresses = (await addresses).status()
        assert.equal(metrics.addresses, 200)
        assert.equal(metrics.validLogin, 200)
        await login.waitFor({ state: 'hidden' })
        await submit.waitFor({ state: 'hidden' })
        await page.waitForFunction(() => !!localStorage.getItem('token'))
        await page.waitForLoadState('networkidle')
        await snap('signed-in')
      }
    }))
}

if (path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const out = fs.mkdtempSync(path.resolve(process.argv[3], 'offline-'))
  console.log(path.basename(out))
  console.log(JSON.stringify(await h5(process.argv[2], out)))
}
