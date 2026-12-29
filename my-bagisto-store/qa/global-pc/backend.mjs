import { strict as assert } from 'node:assert'
import { execFileSync, spawnSync, spawn } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { useDependencies, checkDependencies } from './vendor-slot.mjs'
import { childOptions } from './child.mjs'
import { once } from 'node:events'
import { setTimeout as delay } from 'node:timers/promises'
import { cleanEnv, here, probe, reservePort } from './lab.mjs'

export function copyBackend(t, source) {
  assert.ok(probe(t).ok)
  assert.ok(probe(t, childOptions(t, 'schema').options.env).ok)
  const base = fs.realpathSync(source)
  const list = execFileSync('git', ['ls-files', '-z', '--', 'app', 'bootstrap', 'config', 'database', 'lang',
    'packages', 'public', 'resources', 'routes', 'tests', 'composer.json', 'composer.lock', 'artisan', 'phpunit.xml'],
  { cwd: base, env: cleanEnv(), encoding: 'utf8', windowsHide: true, maxBuffer: 8e6 }).split('\0').filter(Boolean)
  assert.ok(['artisan', 'bootstrap/app.php', 'packages/Webkul/Shop/src/Routes/api.php'].every(f => list.includes(f)))
  for (const name of list) {
    if (/^(?:public\/storage|bootstrap\/cache)(\/|$)/.test(name)) continue
    assert.doesNotMatch(name, /(?:^|\/)(?:\.\.|\.env(?:\.|$))|\.(?:sqlite|sql|pem|key|pfx|p12)$/i)
    const src = path.join(base, name)
    const dst = path.join(t.app, name)
    assert.ok(fs.lstatSync(src).isFile() && fs.realpathSync(src).startsWith(base + path.sep))
    fs.mkdirSync(path.dirname(dst), { recursive: true })
    fs.copyFileSync(src, dst, fs.constants.COPYFILE_EXCL)
  }
  for (const part of ['app/public', 'app/private', 'framework/cache/data', 'framework/sessions',
    'framework/testing', 'framework/views', 'logs']) {
    fs.mkdirSync(path.join(t.app, 'storage', part), { recursive: true })
  }
  // 复制依赖，本批运行不回写原 vendor、composer 缓存或工作树。
  const vendor = path.join(base, 'vendor')
  if (!useDependencies(t, vendor)) {
    fs.cpSync(vendor, path.join(t.app, 'vendor'), {
      recursive: true, force: false, errorOnExist: true,
      filter(src) {
        assert.ok(!fs.lstatSync(src).isSymbolicLink(), 'vendor link')
        return !/^\.env($|\.)/.test(path.basename(src))
      }
    })
    checkDependencies(t)
  }
  return list.length
}

export function runtime(t, role) {
  const { args, options } = childOptions(t, role)
  Object.assign(options.env, {
    APP_LOCALE: 'zh_CN', APP_FALLBACK_LOCALE: 'en', APP_CURRENCY: 'CNY',
    APP_TIMEZONE: 'Asia/Shanghai', BCRYPT_ROUNDS: '4'
  })
  return { args: [...args, '-d', 'memory_limit=768M'], options }
}

export function php(t, role, script, params = [], input = {}) {
  const { args, options } = runtime(t, role)
  const result = spawnSync('php', [...args, path.join(here, script), ...params], { ...options,
    input: JSON.stringify(input), timeout: 230000, maxBuffer: 8e6 })
  let report
  try { report = JSON.parse(result.stdout) } catch {
    throw new Error(script + ' invalid response ' + (result.error?.code || result.status))
  }
  if (result.status !== 0 || !report.ok) throw new Error(script + ': ' + JSON.stringify(report))
  return report
}

export async function withHttp(t, work, adminProfile = null, requestedPort = null) {
  const port = requestedPort ?? await reservePort()
  assert.ok(Number.isInteger(port) && port >= 1024 && port < 65536)
  const site = 'http://127.0.0.1:' + port
  const { args, options } = runtime(t, 'app')
  if (adminProfile) {
    assert.equal(t.region, 'cn')
    assert.equal(adminProfile.region, 'CN')
    options.env.PC_ADMIN_REGION_SWITCH = 'true'
    options.env.PC_ADMIN_DEPLOYMENT = JSON.stringify({ ...adminProfile, origin: site })
  }
  const server = spawn('php', [...args, '-S', '127.0.0.1:' + port, '-t', 'public', path.join(here, 'router.php')],
    { ...options, stdio: ['ignore', 'ignore', 'pipe'] })
  server.stderr.resume()
  try {
    let response
    for (let i = 0; i < 60; i++) {
      assert.equal(server.exitCode, null, 'HTTP server exited')
      try {
        response = await fetch(site + '/up', { redirect: 'error', signal: AbortSignal.timeout(15000) })
        break
      } catch { await delay(120) }
    }
    if (!response || response.status !== 200) {
      const text = await response?.text()
      const reason = text?.match(/"code":"[A-Z0-9_]+"/)?.[0]
      throw new Error('HTTP startup ' + response?.status + ' ' + (reason || 'not ready'))
    }
    await response.text()
    return await work(site)
  } finally {
    if (server.exitCode === null && !server.signalCode) {
      const ended = once(server, 'exit')
      server.kill()
      await ended
    }
  }
}
