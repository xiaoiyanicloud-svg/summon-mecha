import assert from 'node:assert/strict'
import { randomBytes } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { withLab } from './lab.mjs'
import { copyBackend, php, withHttp } from './backend.mjs'
import { workload, runWindow, environment, summarize, distribution } from './load.mjs'

export function prepareLegacy(t) {
  const password = 'Qa9!' + randomBytes(12).toString('hex')
  const guest = randomBytes(16).toString('hex')
  const { product, guestOrder } = php(t, 'app', 'fixtures.php', ['fixtures'], { password, guest }).values
  const { prefix } = php(t, 'app', 'admin.php', [], { password, guestOrder })
  assert.match(prefix, /^[a-zA-Z0-9_-]+$/)
  return { prefix, guest, guestOrder, product, password }
}

export async function adminSession(origin, prefix, password) {
  assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/)
  const endpoint = origin + '/' + prefix + '/login'
  const values = new Map()
  const cookies = res => {
    for (const item of res.headers.getSetCookie()) {
      const entry = item.split(';')[0]
      values.set(entry.split('=')[0], entry)
    }
    return [...values.values()].join('; ')
  }
  const first = await fetch(endpoint, { redirect: 'manual', signal: AbortSignal.timeout(15000) })
  const token = (await first.text()).match(/name="_token"\s+value="([^"]+)"/)?.[1]
  assert.ok(first.status === 200 && token, 'admin form')
  const login = await fetch(endpoint, { method: 'POST', redirect: 'manual', signal: AbortSignal.timeout(15000),
    headers: { Cookie: cookies(first), Origin: origin },
    body: new URLSearchParams({ _token: token, email: 'all@example.invalid', password }) })
  await login.arrayBuffer()
  assert.ok(login.status === 302 && login.headers.get('location') === origin + '/' + prefix + '/dashboard', 'admin login')
  return cookies(login)
}

export function callsFor(origin, fixture, cookie) {
  const call = workload(origin)
  const { product, guest, guestOrder, prefix } = fixture
  const headers = { Accept: 'application/json', 'X-Guest-Key': guest }
  const admin = '/' + prefix
  return [
    () => call('catalog', '/api/tob-catalog', s => !!JSON.parse(s).data, { headers }),
    () => call('detail', '/api/products/' + product, s => !!JSON.parse(s).data, { headers }),
    () => call('preview', '/api/tob-order/preview', s => JSON.parse(s).data?.grand_total === 125, {
      method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' },
      body: JSON.stringify({ product_id: product, type: 'buy', qty: 1, name: '合成甲',
        phone: '10000000001', city: '合成城市', address: '隔离样本地址' })
    }),
    () => call('guestHistory', '/api/guest-orders?id=' + guestOrder, s => {
      const result = JSON.parse(s)
      return (result.total ?? result.data?.total) === 1
    }, { headers }),
    () => call('dashboard', admin + '/dashboard', s => s.includes('QA all') && s.includes('adminLogout'),
      { headers: { Cookie: cookie } }),
    () => call('adminOrders', admin + '/sales/orders?pagination[page]=1&pagination[per_page]=10',
      s => JSON.parse(s).records?.some(r => r.increment_id === 'QA-HIST-01') || s.includes('QA-HIST-01'),
      { headers: { Cookie: cookie, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
  ]
}

export async function testLegacy(cn, save, input = prepareLegacy(cn), background = null) {
  const sample = () => php(cn, 'app', 'profile.php', ['sample']).values
  const profile = { host: environment(), server: 'php -S 127.0.0.1 single server',
    pacing: { cycles: 34, intervalMs: 3000, rounds: 3, concurrency: 2 },
    dataset: { orders: 1, customers: 1, products: 1, admins: 2, currency: 'CNY' },
    rounds: [], failures: [] }
  const check = (ok, id) => { if (!ok) profile.failures.push(id) }
  const observe = (rows, label) => {
    const failed = rows.filter(r => !r.valid)
    if (failed.length) {
      profile.failures.push(label)
      console.log(label, failed.slice(0, 6))
    }
  }
  const cold = async (origin, cookie) => {
    const calls = callsFor(origin, input, cookie)
    const rows = []
    for (const call of calls) rows.push(await call())
    return rows
  }
  const original = sample()
  save('initial', original)
  let resume, cookie
  await withHttp(cn, async origin => {
    const start = performance.now()
    cookie = await adminSession(origin, input.prefix, input.password)
    profile.firstLoginMs = Math.round(performance.now() - start)
    profile.first = await cold(origin, cookie)
    save('first', profile.first)
    observe(profile.first, 'cold')
    console.log('cold', profile.first.map(x => [x.name, x.status, x.ms]))
    for (let round = 1; round <= 3; round++) {
      let worker
      try {
        const push = php(cn, 'app', 'profile.php', ['push', String(round)]).values
        const handled = php(cn, 'app', 'profile.php', ['work', String(round)]).values
        worker = { ...push, ...handled, summary: distribution(handled.ms) }
      } catch (e) {
        console.log('worker', e.message.slice(0, 380))
        profile.failures.push('worker-' + round)
      }
      if (profile.failures.includes('cold')) break
      const before = sample()
      const { cycles, intervalMs } = profile.pacing
      const [data, traffic] = await Promise.all([
        runWindow(callsFor(origin, input, cookie), cycles, intervalMs),
        background?.(round, cycles, intervalMs)
      ])
      if (traffic) data.traffic = traffic
      const after = sample()
      data.worker = worker
      data.db = { before, after }
      observe(data.samples, 'requests-' + round)
      for (const field of ['queued', 'failed', 'orders', 'transactions', 'reserved']) {
        check(after[field] === original[field], 'side-effect-' + field + '-' + round)
      }
      save('window-' + round, data)
      console.log('window', round, data.samples.length, 'overrun', data.overrunMs, 'delay', worker?.summary, 'failures', profile.failures)
      profile.rounds.push(data)
    }
    resume = performance.now()
  })
  await withHttp(cn, async origin => {
    profile.replay = await cold(origin, cookie)
    profile.resumeMs = Math.round(performance.now() - resume)
    observe(profile.replay, 'relaunch')
    profile.resumed = sample()
    for (const k of ['queued', 'failed', 'orders', 'transactions', 'reserved']) check(profile.resumed[k] === original[k], 'resume-' + k)
  })
  const duration = profile.rounds.reduce((n, r) => n + r.durationMs, 0)
  profile.summary = summarize(profile.rounds.flatMap(r => r.samples), duration)
  const delays = profile.rounds.flatMap(r => r.worker?.ms || [])
  if (delays.length) profile.queue = distribution(delays)
  check(delays.length === 36 && profile.rounds.length === 3, 'rounds')
  save('profile', { ...profile, rounds: profile.rounds.length })
  return profile
}

if (path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [source, parent] = process.argv.slice(2).map(f => path.resolve(f))
  const out = fs.mkdtempSync(path.join(parent, 'load-'))
  const save = (key, value) => fs.writeFileSync(path.join(out, key + '.json'),
    JSON.stringify(value, null, key.startsWith('window') ? 0 : 2) + '\n', { flag: 'wx' })
  console.log('evidence', path.basename(out))
  await withLab(async ([cn]) => {
    copyBackend(cn, source)
    const migration = php(cn, 'schema', 'migrate.php')
    save('schema', migration)
    save('inventory', php(cn, 'app', 'profile.php', ['inventory']).values)
    const result = await testLegacy(cn, save)
    if (result.failures.length) process.exitCode = 1
    console.log('profile', JSON.stringify(result.summary), 'resume', result.resumeMs, 'failures', result.failures)
  })
}
