import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { withLab, here, probe } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { marketRegistration, map } from './entry.mjs'
import { deploy, legacy, regionalRuntime, registration, withRegion } from './regional.mjs'

export function eventCall(t, step, data = {}, overrides = {}) {
  const schedule = ['replay', 'sweep', 'no-replay'].includes(step)
  const role = schedule ? 'schedule' : ['commit', 'rollback', 'lost', 'invalid', 'disabled'].includes(step) ? 'http' : 'worker'
  const scopes = Object.fromEntries(map[t.region].map(name => [name, ['market.audit']]))
  const pin = {
    ...marketRegistration(t).pin, role, user: t.accounts.events.name,
    qa_events_enabled: true, qa_events_accept: true,
    event_scopes: { publish: scopes, consume: scopes, replay: {} }, ...overrides
  }
  const { args, options } = regionalRuntime(t, pin, role, 'events')
  if (step === 'bootstrap') {
    const job = spawnSync('php', [...args, 'bootstrap/region-events.php', 'work'], { ...options, timeout: 45000 })
    assert.equal(job.status, 0, 'controlled worker bootstrap')
    return { exit: job.status }
  }
  const proc = spawnSync('php', [...args, path.join(here, 'events.php'), step], {
    ...options, input: JSON.stringify(data), timeout: 45000
  })
  if (step === 'interrupt' || step === 'committed') {
    assert.equal(proc.status, step === 'interrupt' ? 79 : 78)
    return { exit: proc.status }
  }
  let report
  try { report = JSON.parse(proc.stdout) } catch { throw new Error(step + ' response ' + proc.status) }
  if (proc.status !== 0 || !report.ok) throw new Error(step + ' ' + JSON.stringify(report).slice(0, 540))
  return report
}

async function test(pair, source, manifest, save) {
  const [cn, intl] = pair
  await preparePair(pair, source, manifest, ['intl'])
  const fixture = prepareLegacy(cn)
  const audit = path.join(cn.app, 'storage/framework/qa-legacy-queries')
  fs.writeFileSync(audit, '', { flag: 'wx' })
  const old = { closed: await legacy(cn, fixture) }
  const scene = randomUUID()
  const first = randomUUID()
  const setup = {}
  const ciphers = {}
  for (const t of pair) {
    const dictionary = t === intl ? { locales: ['en', 'ja', 'zh_CN'], currencies: ['USD', 'JPY'] } : null
    const record = registration(t)
    assert.equal(deploy(t, record.pin, dictionary).applied, true)
    php(t, 'schema', 'entry-fixture.php')
    const initial = php(t, 'app', 'events.php', ['seed-scene'], { id: scene })
    const run = (step, id = first, pin) => eventCall(t, step, { id }, pin)
    const r = setup[t.region] = { oldJobs: initial.defaultJobs }
    await withRegion(t, record, async ({ inspect }) => assert.equal((await inspect()).status, 200))
    const start = probe(t).writes
    assert.equal(run('disabled', first, { qa_events_enabled: false }).refused, 'disabled')
    assert.equal(run('disabled', first, { qa_events_accept: false }).refused, 'disabled')
    assert.equal(run('disabled', first, { event_scopes: {} }).refused, 'disabled')
    assert.equal(run('invalid').refused, 'invalid')
    assert.deepEqual(probe(t).writes, start)
    r.rollback = run('rollback')
    r.commit = run('commit')
    r.duplicate = run('commit')
    assert.deepEqual([r.rollback.wakeDelta, r.commit.wakeDelta, r.duplicate.wakeDelta], [0, 1, 0])
    ciphers[t.region] = run('signals').cipher
    run('faults')
    assert.equal(run('sweep').wakes, 0)
    r.before = run('inspect')
    assert.equal(r.before.queue, 9)
    assert.equal(r.before.blocked, 4)
    console.log('published', t.region, r.before.queue, r.before.quarantine)
  }
  for (const t of pair) {
    const r = setup[t.region]
    const other = t === cn ? intl : cn
    const before = probe(other).writes
    eventCall(t, 'foreign', { cipher: ciphers[other.region] })
    r.worker = eventCall(t, 'work', {}, { qa_events_accept: false })
    r.after = eventCall(t, 'inspect', { id: first })
    console.log('consumed', t.region, r.worker, r.after)
    assert.equal(r.worker.count, 10)
    assert.deepEqual([r.after.selected, r.after.receipts, r.after.effects, r.after.unique, r.after.queue, r.after.failed],
      [1, 1, 1, 1, 0, 0])
    assert.deepEqual(r.after.quarantine.slice().sort(), ['TARGET', 'VERSION', 'MARKET', 'FACT', 'TARGET', 'VERSION',
      'PURPOSE', 'SCOPE', 'MISMATCH', 'UNKNOWN', 'ENVELOPE'].sort())
    assert.equal(r.after.defaultJobs, r.oldJobs)
    r.scene = php(t, 'app', 'events.php', ['scene'], { id: scene, pc: first })
    assert.equal(r.scene.receipt, 1)
    assert.equal(r.scene.afterCommit, false)
    assert.deepEqual(probe(other).writes, before)
    r.otherWrites = 0
    save(t.region, r)
  }
  const retry = {}
  const id = randomUUID()
  const otherId = randomUUID()
  const run = (step, extra = {}, pin) => eventCall(cn, step, { id, ...extra }, pin)
  const overseas = probe(intl).writes
  assert.equal(run('commit').wakeDelta, 1)
  assert.equal(run('commit', { id: otherId }).wakeDelta, 1)
  retry.first = run('fail')
  assert.deepEqual([retry.first.faults, retry.first.count, retry.first.clean], [1, 2, 2])
  retry.attempts = []
  for (let attempt = 1; attempt <= 3; attempt++) {
    const state = run('inspect')
    assert.deepEqual([state.tries, state.selected, state.effects, state.receipts, state.last],
      [attempt, 0, 2, 2, attempt === 3 ? 'REVIEW_REQUIRED' : 'RETRY'])
    retry.attempts.push({ attempt, error: state.last, committed: state.selected })
    if (attempt < 3) {
      run('age', { field: 'retry' })
      assert.equal(run('sweep').wakes, 1)
      assert.equal(run('fail').faults, 1)
    }
  }
  const allowed = { 'test-cn': ['market.audit'] }
  const permission = { replay_actor: 1, event_scopes: { consume: allowed, replay: allowed } }
  for (const pin of [{}, { replay_actor: 1 }, { ...permission, replay_actor: 999 },
    { ...permission, event_scopes: { consume: allowed, replay: { 'test-a': ['market.audit'] } } }]) {
    assert.equal(run('no-replay', {}, pin).refused, 'no-replay')
  }
  retry.denials = 4
  run('replay', {}, permission)
  assert.equal(run('no-replay', {}, permission).refused, 'no-replay')
  run('work')
  assert.equal(run('no-replay', {}, permission).refused, 'no-replay')
  retry.resumed = run('inspect')
  assert.deepEqual([retry.resumed.replays, retry.resumed.selected, retry.resumed.receipts], [1, 1, 3])
  const lost = { id: randomUUID() }
  assert.equal(run('lost', lost).wakeDelta, 0)
  assert.equal(run('sweep').wakes, 0)
  run('age', { ...lost, field: 'lost' })
  assert.equal(run('sweep').wakes, 1)
  retry.interrupted = run('interrupt')
  retry.reserved = run('inspect', lost)
  assert.deepEqual([retry.reserved.reserved, retry.reserved.selected], [1, 0])
  run('age', { field: 'reservation' })
  retry.fresh = run('work')
  retry.final = run('inspect', lost)
  assert.deepEqual([retry.final.queue, retry.final.effects, retry.final.receipts, retry.final.selected, retry.final.unique],
    [0, 4, 4, 1, 4])
  const committed = { id: randomUUID() }
  assert.equal(run('commit', committed).wakeDelta, 1)
  retry.postCommit = run('committed', committed)
  retry.unacked = run('inspect', committed)
  assert.deepEqual([retry.unacked.reserved, retry.unacked.selected, retry.unacked.receipts], [1, 1, 5])
  run('age', { ...committed, field: 'reservation' })
  retry.resumeAfterCommit = run('work')
  retry.acked = run('inspect', committed)
  assert.deepEqual([retry.acked.reserved, retry.acked.queue, retry.acked.selected, retry.acked.effects, retry.acked.receipts], [0, 0, 1, 5, 5])
  assert.equal(retry.final.defaultJobs, setup.cn.oldJobs)
  assert.deepEqual(probe(intl).writes, overseas)
  save('recovery', retry)
  console.log('replayed', retry.final.effects, retry.final.receipts)
  const waiting = { id: randomUUID() }
  run('commit', waiting)
  const stopped = run('inspect', waiting)
  assert.equal(stopped.queue, 1)
  run('disabled', {}, { qa_events_enabled: false, qa_events_accept: false })
  old.replay = await legacy(cn, fixture)
  assert.deepEqual(old.replay, old.closed)
  const query = fs.readFileSync(audit, 'utf8')
  assert.match(query, /^\.+$/)
  old.queries = query.length
  old.foreign = 0
  old.pending = run('inspect', waiting)
  assert.deepEqual(old.pending, stopped)
  old.bootstrap = run('bootstrap', {}, { qa_events_accept: false })
  old.drained = run('inspect', waiting)
  assert.equal(old.drained.queue, 0)
  assert.equal(old.drained.selected, 1)
  save('rollback', old)
  console.log('rollback', old.queries, 'then drained')
}

if (path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [source, output, ...manifest] = process.argv.slice(2)
  const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'events-'))
  console.log('evidence', path.basename(dir))
  const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })
  await withLab(async pair => {
    try { await test(pair, source, manifest, save) } catch (error) {
      console.log('stopped', error.name, error.message.slice(0, 600), error.stack.split('\n').find(x => x.includes('events.mjs')))
      throw error
    }
  })
}
