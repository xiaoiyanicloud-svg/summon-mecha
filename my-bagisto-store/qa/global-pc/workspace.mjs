import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { once } from 'node:events'
import fs from 'node:fs'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { here, reservePort } from './lab.mjs'
import { regionalRuntime } from './regional.mjs'
import { marketRegistration } from './entry.mjs'
import { staffProfile } from './admin-tools.mjs'

export async function withWorkspace(t, work, open = true, configure = () => {}, account = 'region', requestedPort = null) {
  assert.equal(t.region, 'intl')
  assert.ok(['region', 'staff'].includes(account))
  const port = requestedPort ?? await reservePort()
  assert.ok(Number.isInteger(port) && port >= 1024 && port < 65536)
  const origin = 'http://127.0.0.1:' + port
  const { pin } = marketRegistration(t)
  pin.user = t.accounts[account].name
  const { args, options } = regionalRuntime(t, pin, 'http', account)
  const profile = { ...staffProfile(t), prefix: 'admin', account: t.accounts[account].name + '@127.0.0.1', origin }
  configure(profile, options.env)
  Object.assign(options.env, {
    PC_ADMIN_REGION_SWITCH: 'true', PC_ADMIN_WORKSPACE: String(open), APP_ADMIN_URL: 'admin',
    PC_ADMIN_DEPLOYMENT: JSON.stringify(profile)
  })
  const server = spawn('php', [...args, '-S', '127.0.0.1:' + port, '-t', 'public', path.join(here, 'workspace-router.php')],
    { ...options, stdio: ['ignore', 'ignore', 'pipe'] })
  server.stderr.resume()
  try {
    let up = false
    for (let i = 0; i < 40; i++) {
      assert.equal(server.exitCode, null)
      try {
        const check = await fetch(origin + '/up', { redirect: 'manual', signal: AbortSignal.timeout(10000) })
        await check.arrayBuffer()
        assert.equal(check.status, 404, 'legacy route')
        up = true
        break
      } catch (e) {
        if (e.cause?.code !== 'ECONNREFUSED') throw e
        await delay(100)
      }
    }
    assert.ok(up)
    return await work(origin, origin + '/admin')
  } catch (error) {
    const file = path.join(t.app, 'storage/framework/qa-staff-errors')
    if (fs.existsSync(file)) console.log('locations', fs.readFileSync(file, 'utf8').slice(0, 450))
    throw error
  } finally {
    if (server.exitCode === null && !server.signalCode) {
      const stop = once(server, 'exit')
      server.kill()
      await stop
    }
  }
}

export async function staffLogin(page, base, actor, password, status = 303) {
  page.setDefaultTimeout(14000)
  const initial = await page.goto(base + '/login', { waitUntil: 'networkidle' })
  assert.equal(initial.status(), 200, 'workspace login GET')
  await page.locator('[name=email]').fill(actor + '@example.invalid')
  await page.locator('[name=password]').fill(password)
  const [result] = await Promise.all([
    page.waitForResponse(r => r.url() === base + '/login' && r.request().method() === 'POST'),
    page.locator('form button').click()
  ])
  assert.equal((await result.request().allHeaders()).origin, new URL(base).origin, 'same-origin form')
  assert.equal(result.status(), status, 'workspace login POST ' + actor + ' ' + result.status())
  if (status === 303) {
    assert.equal(result.headers().location, base + '/dashboard?market=test-a')
    await page.waitForURL(result.headers().location, { waitUntil: 'networkidle' })
    await page.locator('[data-workspace][data-ready="1"] [data-current]').waitFor()
  } else {
    await page.locator('[role=alert]').waitFor()
  }
}
