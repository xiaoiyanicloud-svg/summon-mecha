import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { runtime } from './backend.mjs'
import { map } from './entry.mjs'

export function staffProfile(t) {
  runtime(t, 'app')
  return {
    region: t.region.toUpperCase(), environment: 'testing', issuer: 'qa-staff',
    database: 'summon_mecha_step10_test', account: t.accounts.app.name + '@127.0.0.1', uuid: t.uuid,
    port: t.port, key_sha256: createHash('sha256').update(t.appKey).digest('hex'),
    markets: { CN: map.cn, INTL: map.intl }
  }
}

export async function signIn(page, base, actor, password) {
  page.setDefaultTimeout(25000)
  await page.goto(base + '/login', { waitUntil: 'load' })
  await page.locator('input[name="email"]:visible').first().fill(actor + '@example.invalid')
  await page.locator('input[name="password"]:visible').first().fill(password)
  const [res] = await Promise.all([
    page.waitForResponse(r => r.request().method() === 'POST' && r.url() === base + '/login'),
    page.locator('form button:visible').last().click()
  ])
  assert.equal(res.status(), 302)
  assert.equal(res.headers().location, base + '/dashboard')
  await page.waitForURL(base + '/dashboard', { waitUntil: 'networkidle', timeout: 45000 })
}

export async function adminContext(client, base, status, suffix = '', headers = {}) {
  const res = await client.get(base + '/regional/v1/contexts' + suffix, {
    headers: { Accept: 'application/json', ...headers }, maxRedirects: 0
  })
  assert.equal(res.status(), status, 'AD01 got ' + res.status())
  const json = await res.json()
  assert.ok(json.meta.request_id && res.headers()['cache-control'].includes('no-store'))
  assert.ok(!/subject|approved_by|admin_id|ticket|password|example\.invalid/.test(JSON.stringify(json)))
  return status === 200 ? json.data : json.error.code
}
