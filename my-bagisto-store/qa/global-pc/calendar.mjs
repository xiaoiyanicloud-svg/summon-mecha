import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { spawn, spawnSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { fileURLToPath } from 'node:url'
import { here, probe, takeOffline, withLab } from './lab.mjs'
import { runtime } from './backend.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { legacy } from './regional.mjs'
import { actors } from './catalog-tools.mjs'
import { asOperator, bootstrap, command, record, runMarket, withOperators } from './market-tools.mjs'
import { bind } from './price-tools.mjs'
import { local } from './staff.mjs'

const users = actors()

function check(t, mode, input = {}, open = true) {
  const { args, options } = runtime(t, mode === 'seed' ? 'schema' : 'app')
  Object.assign(options.env, { SCENE_RESERVATIONS_ENABLED: 'true', PC_CALENDAR_MARKETS: open ? local(t) : '' })
  const proc = spawnSync('php', [...args, path.join(here, 'calendar.php'), mode], {
    ...options, input: JSON.stringify(input), timeout: 35000,
  })
  assert.ok(proc.stdout, 'calendar subprocess exited ' + (proc.error?.code || proc.status))
  const result = JSON.parse(proc.stdout)
  assert.ok(proc.status === 0 && result.ok, JSON.stringify(result))
  return result.data
}

function contender(t, action, data, first) {
  const { args, options } = runtime(t, 'app')
  options.env.SCENE_RESERVATIONS_ENABLED = 'true'
  options.env.PC_CALENDAR_MARKETS = local(t)
  const child = spawn('php', [...args, path.join(here, 'calendar.php'), action], {
    ...options, stdio: ['pipe', 'pipe', 'pipe'],
  })
  let stdout = '', timeline = ''
  child.stdout.setEncoding('utf8').on('data', chunk => { stdout += chunk })
  child.stderr.setEncoding('utf8').on('data', chunk => { timeline += chunk })
  child.stdin.on('error', () => {})
  const done = new Promise((resolve, reject) => {
    child.once('error', reject)
    child.once('close', code => {
      if (code !== 0) reject(new Error(action + ' ' + code + ': ' + stdout.slice(0, 600)))
      else {
        try { resolve(JSON.parse(stdout).data) } catch (error) { reject(error) }
      }
    })
  })
  // Deferred rejections are observed while waiting at either barrier.
  done.catch(() => {})
  child.stdin.write(JSON.stringify({ ...data, first }) + '\n')
  if (!first) child.stdin.end()
  return { child, done, async wait(signal) {
    for (let i = 0; i < 200; i++) {
      if (timeline.includes(signal)) return
      if (child.exitCode !== null) {
        const outcome = await done
        throw new Error('Contender exited before reaching ' + signal + ': ' + JSON.stringify(outcome))
      }
      await delay(100)
    }
    throw new Error('Contender did not reach ' + signal)
  } }
}

async function race(t, input, firstAction) {
  const data = { ...input, ...check(t, 'race-fixture', { ...input, case: firstAction }) }
  const first = contender(t, firstAction, data, true)
  let second
  try {
    await first.wait('LOCKED')
    second = contender(t, firstAction === 'rent' ? 'sale' : 'rent', data, false)
    await second.wait('ATTEMPT')
    await delay(450)
    assert.equal(second.child.exitCode, null, 'Contender did not wait for the held row')
    first.child.stdin.end('RELEASE\n')
    const [winner, loser] = await Promise.all([first.done, second.done])
    assert.equal(winner.status, 'accepted')
    assert.equal(loser.status, firstAction === 'rent' ? 'ASSET_OCCUPIED' : 'SCHEDULE_INCOMPLETE')
    assert.notEqual(winner.process, loser.process)
    assert.notEqual(winner.connection, loser.connection)
    assert.ok(loser.elapsedMs >= 300, 'No measurable database lock wait')
    const state = check(t, 'race-state', data)
    assert.deepEqual(state, firstAction === 'rent'
      ? { allocationKinds: ['accessory', 'operator', 'operator', 'robot', 'robot'], legacyOccupancy: 0 }
      : { allocationKinds: [], legacyOccupancy: 1 })
    check(t, 'race-clean', data)
    return { winner, loser, state }
  } finally {
    const children = [first, second].filter(Boolean)
    for (const handle of children) if (handle.child.exitCode === null) handle.child.kill()
    await Promise.allSettled(children.map(handle => handle.done))
  }
}

export async function verifyCalendar(pair, directory, report) {
    const old = prepareLegacy(pair[0])
    report.legacyBefore = await legacy(pair[0], old)
    for (const t of pair) {
      const log = report.regions[t.region] = { identity: probe(t).identity }
      const extra = {
        modules: ['market.resources', 'market.calendars', 'pc.identity', 'pc.assets', 'pc.orders', 'pc.cancellations', 'pc.rentals'],
        localuser: ['resource.bind'], approver: ['resource.read', 'resource.pause'],
      }
      const sample = bootstrap(t, old.password, users, extra)
      console.log(t.region, 'calendar modules ready')
      const policy = { resources: { [local(t)]: { read: true, pause: true, calendar: true } } }
      let sourceRef
      await runMarket(t, old, base => withOperators(t, base, old, async cached => {
        const supply = await bind(t, base, cached, users, sample)
        sourceRef = supply.source.source_ref
        const input = { market: local(t), source_ref: sourceRef }
        const { members, until } = check(t, 'seed', input)
        const calendar = {
          source_ref: sourceRef, approval_ref: randomUUID(), version: 0,
          valid_until: until, before_minutes: 0, after_minutes: 0, members,
        }
        record(t, command(t, users.localuser, 'calendar', { ...calendar, members: members.slice(0, -1) }),
          'RESOURCE_INCOMPLETE')
        log.registered = record(t, command(t, users.localuser, 'calendar', calendar)).version
        assert.equal(log.registered, 1)
        log.windows = check(t, 'verify', input)
        console.log(t.region, 'calendar windows passed')
        log.contention = [await race(t, input, 'rent'), await race(t, input, 'sale')]
        log.disabled = check(t, 'disabled', input, false)
        await asOperator(t, base, cached, 'approver', async ({ page, read, post }) => {
          const sourceRow = (await read('resources?q=' + sourceRef)).items[0]
          const member = sourceRow.members.find(item => item.kind === 'operator')
          assert.ok(member)
          const toggle = page.locator('[data-admin-regions]:not([open]) > summary')
          if (await toggle.count()) await toggle.click()
          await page.locator('[data-listing-open]:visible').first().click()
          const pane = page.locator('dialog.sm-listings[open]')
          await pane.locator('[data-listing-list] button').first().click()
          await pane.locator('[data-listing-message][data-error]').waitFor({ state: 'hidden' })
          await page.screenshot({ path: path.join(directory, t.region + '-calendar.jpg'), type: 'jpeg' })
          const ack = await post('resources/' + member.ref + '/pause', { version: 0, reason: 'QA pause one operator' }, 200)
          assert.equal(ack.status, 'paused')
          log.pause = { version: ack.version, retainedCommitments: ack.review_count,
            ...check(t, 'paused', input) }
        })
      }), true, policy)
      console.log(t.region, 'calendar and SU09 passed')
    }
    return old
}

export async function verifyCalendarOffline(pair, old, report) {
    await takeOffline(pair[1])
    report.legacyAfter = await legacy(pair[0], old)
    assert.deepEqual(report.legacyAfter, report.legacyBefore)
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [source, output] = process.argv.slice(2)
  const report = { regions: {} }
  const directory = fs.mkdtempSync(path.join(fs.realpathSync(output), 'calendar-'))
  try {
    await withLab(async pair => {
      await preparePair(pair, source, [], ['intl'])
      const old = await verifyCalendar(pair, directory, report)
      await verifyCalendarOffline(pair, old, report)
    })
    report.exit = 0
  } catch (error) {
    report.exit = 1
    report.failure = { name: error.name, message: error.message, cause: error.cause?.message, stack: error.stack?.split('\n').slice(1, 7) }
    throw error
  } finally {
    fs.writeFileSync(path.join(directory, 'results.json'), JSON.stringify(report, null, 2) + '\n', { flag: 'wx' })
    console.log('evidence', directory)
  }
}
