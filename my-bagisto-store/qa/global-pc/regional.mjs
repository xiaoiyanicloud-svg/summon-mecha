import assert from 'node:assert/strict'
import { createHash, randomBytes } from 'node:crypto'
import { spawn, spawnSync } from 'node:child_process'
import fs from 'node:fs'
import { request } from 'node:http'
import path from 'node:path'
import { once } from 'node:events'
import { setTimeout as delay } from 'node:timers/promises'
import { database, here, probe, reservePort } from './lab.mjs'
import { runtime, withHttp } from './backend.mjs'
import { adminSession, callsFor } from './profile.mjs'

const sha = value => createHash('sha256').update(value).digest('hex')
export const readiness = '/internal/region/v1/readiness'

// 只在预检通过的本次副本覆盖逐路径、逐摘要的候选文件。正常从提交复跑可不提供清单。
export function overlay(t, manifest = process.argv.slice(4)) {
  assert.ok(probe(t).ok)
  const root = fs.realpathSync(path.resolve(here, '../..'))
  for (const entry of manifest) {
    const [name, digest] = entry.split(':')
    assert.match(name, /^(?:app|bootstrap|config|packages|database|resources)\/[\w./-]+\.php$/)
    assert.doesNotMatch(name, /(^|\/)(?:\.{1,2}|cache)\//)
    const source = fs.realpathSync(path.join(root, name))
    assert.ok(source.startsWith(root + path.sep))
    const content = fs.readFileSync(source)
    assert.equal(sha(content), digest)
    const dest = path.join(t.app, name)
    fs.mkdirSync(path.dirname(dest), { recursive: true })
    assert.ok(fs.realpathSync(path.dirname(dest)).startsWith(t.app + path.sep))
    assert.ok(!fs.existsSync(dest) || fs.lstatSync(dest).isFile())
    fs.writeFileSync(dest, content)
  }
}

// 由隔离启动器模拟本区独立挂载清单。应用不能根据已有目录推断归属。
export function resourcePin(t) {
  if (!t.resources) {
    assert.ok(probe(t).ok)
    assert.equal(fs.realpathSync(t.dir), path.join(t.root, t.region))
    const scope = 'pc.testing.' + t.region
    const root = path.join(t.dir, scope)
    fs.mkdirSync(root, { mode: 0o700 })
    const bindings = {}
    for (const name of ['cache', 'locks', 'sessions', 'files', 'search', 'knowledge', 'logs', 'monitor',
      'schedule', 'backup', 'views', 'exports']) {
      const folder = path.join(root, name)
      fs.mkdirSync(folder, { mode: 0o700 })
      const marker = [scope, t.uuid, name, randomBytes(16).toString('hex')].join('\n')
      fs.writeFileSync(path.join(folder, '.region-pin'), marker, { flag: 'wx', mode: 0o400 })
      bindings[name] = sha(marker)
    }
    // Windows 的 TEMP 常为 8.3 短路径。登记与 PHP realpath 相同的绝对长路径。
    t.resources = { root: fs.realpathSync.native(root), bindings, download_host: 'files-' + t.region + '.example.invalid' }
  }
  return structuredClone(t.resources)
}

export function registration(t) {
  const token = randomBytes(32).toString('hex')
  const host = 'ops-' + t.region + '.example.invalid'
  const region = t.region.toUpperCase()
  runtime(t, 'region')
  return { token, pin: {
    region, environment: 'testing', release: 'qa-release', schema_rev: 'pc-1', role: 'http',
    host: '127.0.0.1', database, port: t.port, uuid: t.uuid, user: t.accounts.region.name,
    account_host: '127.0.0.1', key_sha256: sha(t.appKey), ops_host: host, config_digest: 'uncached',
    resources: resourcePin(t), http_budget: { slots: 6, per_minute: 600 },
    currency_exponents: t.region === 'cn' ? { CNY: 2 } : { USD: 2, JPY: 0 },
    feature_caps: { rent: ['display'] },
    probe_sha256: sha('ops:readiness:' + region + ':' + host + ':' + token)
  } }
}

export function regionalRuntime(t, pin, role = 'http', account = 'region', enabled = true) {
  const run = runtime(t, account)
  Object.assign(run.options.env, {
    PC_RESOURCE_ROOT: resourcePin(t).root, PC_DOWNLOAD_HOST: resourcePin(t).download_host,
    PC_EVENTS_ENABLED: String(pin.qa_events_enabled === true), PC_EVENTS_ACCEPT: String(pin.qa_events_accept === true),
    PC_REGION_ENABLED: String(enabled), PC_PROCESS_ROLE: role,
    PC_REGION: t.region.toUpperCase(), PC_RELEASE: 'qa-release', PC_DEPLOYMENT: JSON.stringify(pin)
  })
  return run
}

export function deploy(t, pin, dictionary = null, expectFailure = false) {
  const { args, options } = regionalRuntime(t, {
    ...pin, role: 'deploy', user: t.accounts.deploy.name, dictionary
  }, 'deploy', 'deploy')
  const proc = spawnSync('php', [...args, path.join(here, 'deploy.php')], {
    ...options, timeout: 120000, maxBuffer: 1024 * 1024
  })
  let result
  try { result = JSON.parse(proc.stdout) } catch { throw new Error('DEPLOY_FORMAT ' + proc.status) }
  if (expectFailure) {
    assert.ok(proc.status === 1 && !result.ok && result.refused === 'REGION_UNAVAILABLE', 'wrong failure')
    return result.refused
  }
  if (proc.status !== 0 || !result.ok) throw new Error('DEPLOY ' + JSON.stringify(result))
  return result
}

export function regionCli(t, pin, script, params, account = 'region', input = {}) {
  const { args, options } = regionalRuntime(t, { ...pin, role: 'worker' }, 'worker', account)
  const child = spawnSync('php', [...args, path.join(here, script), ...params], {
    ...options, input: JSON.stringify(input), timeout: 30000
  })
  let result
  try { result = JSON.parse(child.stdout) } catch { throw new Error('CLI_FORMAT ' + child.status) }
  if (child.status !== 0 || !result.ok) throw new Error(script + ' ' + params[0] + ' ' + JSON.stringify(result))
  return result
}

export function local(port, url, headers, method = 'GET', body = '') {
  return new Promise((resolve, reject) => {
    const req = request({ host: '127.0.0.1', port, path: url, headers, method, agent: false,
      signal: AbortSignal.timeout(15000) }, res => {
      const chunks = []
      res.on('data', chunk => chunks.push(chunk))
      res.on('error', reject)
      res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, text: Buffer.concat(chunks).toString() }))
    })
    req.on('error', reject)
    req.end(body)
  })
}

export async function withRegion(t, record, work, enabled = true) {
  const { pin, token } = record
  const port = await reservePort()
  const { args, options } = regionalRuntime(t, pin, 'http', 'region', enabled)
  if (record.sessionProof === true) options.env.PC_QA_BOUNDARY = 'proof'
  const server = spawn('php', [...args, '-S', '127.0.0.1:' + port, '-t', 'public', path.join(here, 'region-router.php')],
    { ...options, stdio: ['ignore', 'ignore', 'pipe'] })
  server.stderr.resume()
  const inspect = (headers = {}, method = 'GET', url = readiness) =>
    local(port, url, { Host: pin.ops_host, Authorization: 'RegionProbe ' + token, ...headers }, method)
  try {
    let up
    for (let attempt = 0; attempt < 40; attempt++) {
      assert.equal(server.exitCode, null, 'REGIONAL_SERVER')
      try { up = await inspect({ Authorization: '' }) } catch (e) {
        if (e.code !== 'ECONNREFUSED') throw e
        await delay(100)
        continue
      }
      assert.equal(up.status, 404, 'probe hidden')
      break
    }
    assert.ok(up)
    return await work({ inspect, port })
  } finally {
    if (server.exitCode === null && !server.signalCode) {
      const stop = once(server, 'exit')
      server.kill()
      await stop
    }
  }
}

export async function legacy(t, fixture) {
  return withHttp(t, async origin => {
    const cookie = await adminSession(origin, fixture.prefix, fixture.password)
    const samples = []
    for (const req of callsFor(origin, fixture, cookie)) {
      const item = await req()
      assert.ok(item.valid, item.name)
      samples.push([item.name, item.status])
    }
    return samples
  })
}
