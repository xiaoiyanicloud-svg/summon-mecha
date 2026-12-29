import assert from 'node:assert/strict'
import { spawn, spawnSync } from 'node:child_process'
import { randomUUID, randomBytes } from 'node:crypto'
import { once } from 'node:events'
import fs from 'node:fs'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { withLab, takeOffline, here, probe } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php } from './backend.mjs'
import { prepareLegacy, testLegacy } from './profile.mjs'
import { marketRegistration, host, map } from './entry.mjs'
import { deploy, legacy, local, regionalRuntime, registration, withRegion } from './regional.mjs'
import { eventCall } from './events.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'recovery-'))
console.log('evidence', path.basename(dir))
const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'),
  JSON.stringify(data, null, id.startsWith('window') ? 0 : 2) + '\n', { flag: 'wx' })
const baseline = JSON.parse(fs.readFileSync(path.resolve(source, '../docs/global-pc/evidence/load/profile.json')))
const dictionary = { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] }
const now = () => Math.round(performance.now())
const pc = (t, port) => local(port, '/pc-api/v1/' + map[t.region][0] + '/context',
  { Host: host(t), Accept: 'application/json' })

function checkpoint(t, step, input = {}, denial = null, overrides = {}) {
  const pin = { ...registration(t).pin, role: 'deploy', user: t.accounts.deploy.name,
    recovery_stage: step !== 'capture', ...overrides }
  const { args, options } = regionalRuntime(t, pin, 'deploy', 'deploy')
  const child = spawnSync('php', [...args, path.join(here, 'checkpoint.php'), step], {
    ...options, input: JSON.stringify(input), timeout: 30000
  })
  let result
  try { result = JSON.parse(child.stdout) } catch { throw new Error(step + ' response ' + child.status) }
  if (denial) {
    assert.ok(child.status === 1 && !result.ok && result.errors?.some(
      ([type, , , reason]) => reason === denial || type === denial), step + ' expected ' + denial + ' ' + JSON.stringify(result.errors))
    return denial
  }
  if (child.status !== 0 || !result.ok) throw new Error(step + ' ' + JSON.stringify(result))
  return result
}

async function state(t, status, record = marketRegistration(t)) {
  return withRegion(t, record, async ({ inspect, port }) => {
    const ready = await inspect()
    assert.equal(ready.status, status, t.region + ' readiness')
    assert.equal(JSON.parse(ready.text).ready, status === 200)
    const context = await pc(t, port)
    assert.equal(context.status, status, t.region + ' context')
    return { readiness: ready.status, context: context.status }
  })
}

async function withOccupiedSlot(t, run) {
  const record = marketRegistration(t)
  record.pin.http_budget.slots = 1
  const { args, options } = regionalRuntime(t, record.pin)
  const owner = spawn('php', [...args, path.join(here, 'hold.php')], { ...options, stdio: 'pipe' })
  let output = ''
  owner.stdout.on('data', buf => { output += buf })
  owner.stderr.resume()
  const ended = once(owner, 'close')
  try {
    for (let i = 0; i < 150 && !output && owner.exitCode === null; i++) await delay(100)
    assert.equal(output.trim(), 'held', 'pool ' + output.slice(0, 200))
    await withRegion(t, record, async ({ inspect, port }) => {
      const reject = async () => {
        const response = await pc(t, port)
        assert.equal(response.status, 429)
        assert.equal(response.headers['retry-after'], '60')
        assert.equal(JSON.parse(response.text).error.code, 'RATE_LIMITED')
        assert.ok(!response.headers['set-cookie'])
        return response.status
      }
      await reject()
      assert.equal((await inspect()).status, 200)
      await run(reject)
      assert.equal((await inspect()).status, 200)
      await reject()
    })
  } finally {
    if (owner.exitCode === null) owner.stdin.end('release\n')
    const timer = setTimeout(() => owner.kill(), 8000)
    await ended
    clearTimeout(timer)
  }
  assert.equal(owner.exitCode, 0)
  assert.deepEqual(output.trim().split(/\s+/), ['held', 'released'])
  await state(t, 200, record)
}

async function compareLoad(cn, fixture) {
  await withOccupiedSlot(cn, async reject => {
    const load = await testLegacy(cn, save, fixture, async (round, cycles, interval) => {
      const start = performance.now()
      const samples = []
      for (let i = 0; i < cycles; i++) {
        await delay(Math.max(0, start + i * interval + 2100 - performance.now()))
        const begin = now()
        const status = await reject()
        samples.push({ status, ms: now() - begin })
      }
      return samples
    })
    assert.deepEqual(load.failures, [])
    assert.deepEqual(load.dataset, baseline.dataset)
    assert.deepEqual(load.pacing, baseline.pacing)
    const comparison = {}
    for (const [key, old] of Object.entries(baseline.summary)) {
      const current = load.summary[key]
      assert.equal(old.n, current.n)
      comparison[key] = { old: old.p95, current: current.p95, deltaPct: +((current.p95 / old.p95 - 1) * 100).toFixed(2),
        withinTarget: current.p95 <= old.p95 * 1.05 }
    }
    const traffic = load.rounds.flatMap(r => r.traffic)
    assert.equal(traffic.length, 102)
    assert.ok(traffic.every(r => r.status === 429))
    save('comparison', { comparison, traffic: { denied: traffic.length, maxMs: Math.max(...traffic.map(r => r.ms)) } })
    console.log('p95', comparison)
    assert.ok(Object.values(comparison).every(r => r.withinTarget), 'P95_OVER_BUDGET')
  })
}

async function test([cn, intl], target) {
  const started = now()
  const side = {}
  for (const field of ['batch', 'root', 'uuid', 'pid', 'storage', 'port', 'serverId']) {
    assert.notEqual(target[field], intl[field])
    assert.notEqual(target[field], cn[field])
  }
  assert.notEqual(target.accounts.deploy.name, intl.accounts.deploy.name)
  assert.notEqual(target.accounts.region.name, intl.accounts.region.name)
  await preparePair([cn, intl, target], source, manifest, ['intl'])
  const fixture = prepareLegacy(cn)
  const audit = path.join(cn.app, 'storage/framework/qa-legacy-queries')
  fs.writeFileSync(audit, '', { flag: 'wx' })
  side.closed = await legacy(cn, fixture)
  const old = async label => {
    const start = now()
    const rows = await legacy(cn, fixture)
    assert.deepEqual(rows, side.closed)
    side[label] = { ms: now() - start, rows }
  }
  assert.ok(deploy(cn, registration(cn).pin).applied)
  php(cn, 'schema', 'entry-fixture.php')
  const rate = marketRegistration(cn)
  rate.pin.http_budget.per_minute = 1
  side.window = await withRegion(cn, rate, async ({ port }) => {
    const codes = []
    for (let i = 0; i < 4; i++) codes.push((await pc(cn, port)).status)
    assert.equal(codes[0], 200, 'initial budget ' + codes)
    assert.ok(codes.every(c => [200, 429].includes(c)) && codes.filter(c => c === 429).length >= 2)
    return codes
  })
  const malformed = marketRegistration(cn)
  malformed.pin.http_budget.slots = 0
  side.invalidBudget = await state(cn, 503, malformed)
  await withOccupiedSlot(cn, () => old('saturated'))
  console.log('admission', side.window, side.invalidBudget)
  assert.ok(deploy(intl, registration(intl).pin, dictionary).applied)
  php(intl, 'schema', 'entry-fixture.php')
  const password = randomBytes(24).toString('hex')
  php(intl, 'schema', 'market-fixture.php', ['populate'], { password })
  const ledger = t => php(t, 'schema', 'market-fixture.php', ['assert'], { password, wrong: randomUUID() })
  const expected = ledger(intl)
  const build = now()
  target.appKey = intl.appKey
  assert.notEqual(cn.appKey, intl.appKey)
  const staged = { ...registration(target).pin, recovery_stage: true }
  assert.equal(deploy(target, { ...staged, recovery_stage: 'true' }, dictionary, true), 'REGION_UNAVAILABLE')
  assert.ok(deploy(target, staged, dictionary).applied)
  php(target, 'schema', 'entry-fixture.php', ['channels-only'])
  const report = { targetStageMs: now() - build, setupMs: now() - started,
    source: probe(intl).identity.fingerprint, target: probe(target).identity.fingerprint }
  report.quiet = await state(target, 503)
  report.original = await state(intl, 200)
  const cache = marketRegistration(intl)
  cache.pin.resources.bindings.cache = '0'.repeat(64)
  const before = probe(cn).writes
  side.cache = await state(intl, 503, cache)
  assert.deepEqual(probe(cn).writes, before)
  await old('cacheUnavailable')
  const fault = { id: randomUUID() }
  assert.equal(eventCall(intl, 'lost', fault).wakeDelta, 0)
  side.lost = eventCall(intl, 'inspect', fault)
  assert.deepEqual([side.lost.pending, side.lost.queue, side.lost.effects], [1, 0, 0])
  await old('queueUnavailable')
  eventCall(intl, 'age', { ...fault, field: 'lost' })
  assert.equal(eventCall(intl, 'sweep').wakes, 1)
  assert.equal(eventCall(intl, 'work').count, 1)
  let stopped
  await withRegion(intl, marketRegistration(intl), async ({ port }) => { stopped = port })
  const refused = async () => assert.rejects(pc(intl, stopped), { code: 'ECONNREFUSED' })
  await refused()
  await old('httpUnavailable')
  const pending = { id: randomUUID() }
  assert.equal(eventCall(intl, 'commit', pending).wakeDelta, 1)
  report.backlog = eventCall(intl, 'inspect', pending)
  assert.deepEqual([report.backlog.queue, report.backlog.pending, report.backlog.receipts], [1, 1, 1])
  const capture = now()
  const ticket = checkpoint(intl, 'capture')
  assert.equal(ticket.manifest.origin, intl.uuid)
  assert.equal(ticket.manifest.region, 'INTL')
  assert.ok(ticket.manifest.counts.orders === 2 && ticket.manifest.counts.jobs === 1)
  report.captureMs = now() - capture
  const archive = t => path.join(t.resources.root, 'backup', 'qa.checkpoint')
  fs.copyFileSync(archive(intl), archive(target), fs.constants.COPYFILE_EXCL)
  assert.equal(fs.readFileSync(archive(target), 'utf8').includes('case01@example.invalid'), false)
  report.denials = {}
  const reject = (name, change, why, pin = {}) => {
    const bad = structuredClone(ticket)
    change(bad)
    report.denials[name] = checkpoint(target, 'restore', bad, why, pin)
  }
  const noWrites = probe(target).writes
  reject('watermark', b => { b.manifest.watermark = '0'.repeat(64) }, 'WATERMARK')
  reject('source', b => { b.manifest.origin = target.uuid }, 'WATERMARK')
  reject('region', b => { b.manifest.region = 'CN' }, 'WATERMARK')
  reject('queue', b => { b.manifest.counts.jobs = 0 }, 'WATERMARK')
  reject('digest', b => { b.sha256 = '0'.repeat(64) }, 'ARTIFACT')
  reject('identity', () => {}, 'REGION_UNAVAILABLE', { uuid: intl.uuid })
  reject('key', () => {}, 'REGION_UNAVAILABLE', { key_sha256: '0'.repeat(64) })
  const wrongKey = { ...target, appKey: 'base64:' + randomBytes(32).toString('base64') }
  report.denials.wrongCipherKey = checkpoint(wrongKey, 'restore', ticket, 'Illuminate\\Contracts\\Encryption\\DecryptException')
  reject('role', () => {}, 'REGION_UNAVAILABLE', { role: 'worker' })
  reject('notStaged', () => {}, 'STAGE_ONLY', { recovery_stage: false })
  assert.deepEqual(probe(target).writes, noWrites)
  report.denials.interrupted = checkpoint(target, 'interrupt', ticket, 'INJECTED_INTERRUPT')
  report.afterInterrupt = checkpoint(target, 'empty')
  report.held = await state(target, 503)
  assert.deepEqual(ledger(intl), expected)
  assert.deepEqual(eventCall(intl, 'inspect', pending), report.backlog)
  console.log('rejected', Object.keys(report.denials).length, 'source intact')
  await withRegion(intl, marketRegistration(intl), async ({ inspect, port }) => {
    assert.equal((await inspect()).status, 200)
    const begin = now()
    await takeOffline(intl)
    report.shutdownMs = now() - begin
    const cnWrites = probe(cn).writes
    side.database = [(await inspect()).status, (await pc(intl, port)).status]
    assert.deepEqual(side.database, [503, 503])
    assert.deepEqual(probe(cn).writes, cnWrites)
    await old('databaseUnavailable')
    const restore = now()
    report.imported = checkpoint(target, 'restore', ticket)
    report.importMs = now() - restore
    assert.deepEqual(report.imported.counts, ticket.manifest.counts)
    assert.equal(report.imported.watermark, ticket.manifest.watermark)
    assert.deepEqual(ledger(target), expected)
    report.orders = expected.orders
    const checked = eventCall(target, 'inspect', pending)
    assert.deepEqual(checked, report.backlog)
    report.ready = await state(target, 200)
    report.readyMs = now() - begin
    report.denials.overwrite = checkpoint(target, 'restore', ticket, 'STAGE_ONLY')
    report.replay = eventCall(target, 'work', {}, { qa_events_accept: false })
    report.drained = eventCall(target, 'inspect', pending)
    assert.deepEqual([report.drained.receipts, report.drained.effects, report.drained.unique, report.drained.selected,
      report.drained.queue, report.drained.failed, report.drained.pending], [2, 2, 2, 1, 0, 0, 0])
    report.drainedMs = now() - begin
    assert.equal(eventCall(target, 'commit', pending).wakeDelta, 0)
    assert.equal(eventCall(target, 'work').count, 0)
    assert.deepEqual(eventCall(target, 'inspect', pending), report.drained)
    assert.deepEqual(ledger(target), expected)
    report.lost = { orders: 0, queued: 0, duplicated: 0, writesSinceCapture: 0 }
    console.log('verified', report.readyMs, 'drained', report.drainedMs)
  })
  save('restoration', report)
  // 整个原国际实例退出，原服务不可达，本地缓存绑定无效，停止调度与消费。新实例仅在此前单独核验。
  await refused()
  assert.ok(intl.cleanStop && intl.child.exitCode === 0)
  await old('combined')
  const queries = fs.readFileSync(audit, 'utf8')
  assert.match(queries, /^\.+$/)
  side.oldQueries = queries.length
  side.foreignOrRegional = 0
  assert.ok(probe(cn).ok && fs.realpathSync(audit).startsWith(cn.app + path.sep))
  fs.renameSync(audit, path.join(cn.dir, 'end-audit'))
  save('isolation', side)
  const untouched = probe(target).writes
  await compareLoad(cn, fixture)
  assert.deepEqual(probe(target).writes, untouched)
  const rollback = {}
  await withRegion(cn, marketRegistration(cn), async ({ port, inspect }) => {
    rollback.withdrawn = [(await inspect()).status, (await pc(cn, port)).status]
    assert.deepEqual(rollback.withdrawn, [404, 404])
  }, false)
  rollback.original = await legacy(cn, fixture)
  assert.deepEqual(rollback.original, side.closed)
  rollback.reopened = await state(cn, 200)
  rollback.otherDelta = 0
  assert.deepEqual(probe(target).writes, untouched)
  save('rollback', rollback)
  console.log('rollback', rollback.withdrawn, rollback.reopened)
}

await withLab(pair => withLab(async standby => {
  try {
    await test(pair, standby[1])
  } catch (error) {
    console.log('stopped', error.name, error.message.slice(0, 480), error.stack.split('\n').find(x => x.includes('recovery.mjs')))
    throw error
  }
}))
