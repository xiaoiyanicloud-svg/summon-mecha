import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { createHmac, randomBytes } from 'node:crypto'
import { createInterface } from 'node:readline'
import { once } from 'node:events'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { here, reservePort } from './lab.mjs'
import { withHttp } from './backend.mjs'
import { deploy, local, regionalRuntime, registration } from './regional.mjs'
import { marketRegistration } from './entry.mjs'
import { registrationFor, provision, region } from './staff.mjs'
import { withWorkspace } from './workspace.mjs'

export const exchange = '/internal/region/v1/admin/exchange'
export const revoke = '/internal/region/v1/admin/revoke'
const host = t => 'ops-' + t.region + '.example.invalid'
const site = port => 'http://127.0.0.1:' + port
const key = () => randomBytes(32).toString('hex')
const mac = (data, secret) => createHmac('sha256', Buffer.from(secret, 'hex')).update(data).digest('hex')

export function provisionStaff(t, password, subjects, exports = false) {
  const result = provision(t, password, subjects, false, false, exports)
  const pin = { ...registration(t).pin, modules: ['admin.sessions'] }
  assert.equal(deploy(t, pin).modules['admin.sessions'], 'installed')
  assert.equal(deploy(t, pin).modules['admin.sessions'], 'verified')
  if (exports) {
    const extra = { ...pin, modules: ['admin.exports'] }
    assert.equal(deploy(t, extra).modules['admin.exports'], 'installed')
    assert.equal(deploy(t, extra).modules['admin.exports'], 'verified')
  }
  return result
}

export async function environment(cn, intl) {
  const ports = new Set()
  while (ports.size < 5) ports.add(await reservePort())
  const [old, restricted, foreign, c, i] = [...ports]
  const a = key()
  const b = key()
  const link = (t, peer, send, receive, port, own, other, source) => {
    const service = { region: region(t), environment: 'testing', host: host(t), peer: host(peer), send, receive }
    const profile = registrationFor(t, site(other), { exchange: true })
    profile.transfers.peer.source_origin = site(source)
    return {
      t, service, port, own, origin: site(own), profile, offline: false, traffic: { exchange: 0, revoke: 0 },
      configure(p, env) {
        p.transfers = profile.transfers
        env.PC_ADMIN_SERVICE = JSON.stringify(service)
      }
    }
  }
  const domestic = link(cn, intl, a, b, c, restricted, foreign, foreign)
  const international = link(intl, cn, b, a, i, foreign, restricted, old)
  return { old, origin: site(old), domestic, international }
}

export function packet(from, route, message, skew = 0) {
  const c = from.service
  const data = JSON.stringify([route, c.environment, c.host, c.peer, Math.floor(Date.now() / 1000) + skew,
    { ...message, nonce: randomBytes(16).toString('hex') }])
  return { data, mac: mac(data, c.send) }
}

export function internalCall(to, route, body, headers = {}) {
  assert.ok([exchange, revoke].includes(route))
  return local(to.port, route, { Host: to.service.host, 'Content-Type': 'application/json', ...headers }, 'POST', JSON.stringify(body))
}

export async function submit(from, to, route, message, expected = true) {
  const body = packet(from, route, message)
  const result = await internalCall(to, route, body)
  assert.equal(result.status, 200, 'internal ' + route + ' ' + result.status)
  const answer = JSON.parse(result.text)
  assert.ok(answer.mac === mac(answer.data, from.service.receive))
  const [purpose, env, source, target, time, payload] = JSON.parse(answer.data)
  assert.ok(purpose === route + '#' + body.mac && env === 'testing' && source === to.service.host && target === from.service.host)
  assert.ok(Math.abs(Date.now() / 1000 - time) <= 15)
  if (expected === null) return payload.ok
  assert.equal(payload.ok, expected)
  return payload.data
}

async function internal(zone, work) {
  const { t, service, port, origin, profile } = zone
  const { pin } = marketRegistration(t)
  pin.user = t.accounts.staff.name
  const { args, options } = regionalRuntime(t, pin, 'http', 'staff')
  Object.assign(options.env, {
    PC_ADMIN_REGION_SWITCH: 'true', PC_ADMIN_INTERNAL: 'true', PC_ADMIN_SERVICE: JSON.stringify(service),
    PC_ADMIN_DEPLOYMENT: JSON.stringify({ ...profile, origin, prefix: 'admin', account: pin.user + '@127.0.0.1' })
  })
  const server = spawn('php', [...args, '-S', '127.0.0.1:' + port, '-t', 'public', path.join(here, 'staff-internal-router.php')],
    { ...options, stdio: ['ignore', 'ignore', 'pipe'] })
  server.stderr.resume()
  try {
    for (let j = 0; j < 60; j++) {
      assert.equal(server.exitCode, null)
      try {
        const check = await local(port, '/up', { Host: service.host })
        assert.equal(check.status, 404)
        break
      } catch (error) {
        if (error.code !== 'ECONNREFUSED' || j === 59) throw error
        await delay(100)
      }
    }
    return await work()
  } finally {
    if (server.exitCode === null && !server.signalCode) {
      const done = once(server, 'exit')
      server.kill()
      await done
    }
  }
}

// 模拟 HTTPS 传输，但两端验签、Laravel 会话和事务使用实际实现。
// 主机、路径和端口只来自本批预检。不会根据请求内容构造外部连接。
function workspace(zone, other, work) {
  const bridge = async (url, body) => {
    const route = [exchange, revoke].find(x => url === 'https://' + other.service.host + x)
    assert.ok(route && typeof body.data === 'string' && body.data.length < 4096)
    zone.traffic[route === exchange ? 'exchange' : 'revoke']++
    if (zone.offline) return {}
    const res = await internalCall(other, route, body)
    if (res.status !== 200) {
      console.log('bridge refusal', res.status)
      return {}
    }
    return JSON.parse(res.text)
  }
  return withWorkspace(zone.t, work, true, zone.configure, 'staff', zone.own, bridge)
}

export function withStaffPair({ old, domestic: d, international: i }, work) {
  return internal(d, () => internal(i, () =>
    withHttp(d.t, () => workspace(d, i, () => workspace(i, d, work)), d.profile, old)))
}

export async function deliver(zone, peer, loseAck = false, exports = false) {
  const { t, service } = zone
  const { pin } = marketRegistration(t)
  pin.user = t.accounts.staff.name
  pin.role = 'worker'
  const { args, options } = regionalRuntime(t, pin, 'worker', 'staff')
  Object.assign(options.env, { PC_ADMIN_REVOKE: 'true', PC_ADMIN_SERVICE: JSON.stringify(service) })
  if (exports) Object.assign(options.env, {
    PC_ADMIN_REGION_SWITCH: 'true', PC_ADMIN_EXPORT_WORKER: 'true', APP_ADMIN_URL: 'admin',
    PC_ADMIN_DEPLOYMENT: JSON.stringify({ ...zone.profile, origin: zone.origin, prefix: 'admin', account: pin.user + '@127.0.0.1' })
  })
  const process = spawn('php', [...args, path.join(here, 'staff-worker.php')], {
    ...options, timeout: 60000, stdio: ['pipe', 'pipe', 'pipe']
  })
  process.stderr.resume()
  const done = once(process, 'exit')
  let answer
  try {
    const route = exports ? exchange : revoke
    for await (const line of createInterface({ input: process.stdout })) {
      const payload = JSON.parse(line)
      if (payload.ok === false) throw new Error('staff worker ' + payload.at + ' ' + payload.code)
      if (payload.ok) {
        answer = payload.result
        continue
      }
      assert.ok(Array.isArray(payload) && payload[0] === 'https://' + peer.service.host + route)
      const response = await internalCall(peer, route, payload[1])
      assert.equal(response.status, 200)
      process.stdin.write((loseAck ? '{}' : response.text) + '\n')
    }
    const [code] = await done
    assert.equal(code, loseAck ? 2 : 0)
    return answer
  } finally {
    if (process.exitCode === null && !process.signalCode) {
      process.kill()
      await done
    }
  }
}

export async function race(from, to, message) {
  const twin = { ...to, port: await reservePort() }
  assert.notEqual(twin.port, to.port)
  return internal(twin, async () => {
    const results = await Promise.all([to, twin].map(target => submit(from, target, exchange, message, null)))
    assert.ok(results.every(x => typeof x === 'boolean'))
    assert.equal(results.filter(Boolean).length, 1)
    return { processes: results.length, accepted: 1 }
  })
}
