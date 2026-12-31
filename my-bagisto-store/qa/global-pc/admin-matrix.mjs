import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, reservePort, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { withHttp } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { legacy } from './regional.mjs'
import { browserSession } from './browser.mjs'
import { signIn } from './admin-tools.mjs'
import { withWorkspace, staffLogin } from './workspace.mjs'
import { adminCall, approval, enroll, identity, local, provision, registrationFor, staffData, switchRequest } from './staff.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'matrix-'))
console.log('evidence', path.basename(dir))
const report = { matrix: [], screens: [], missing: [] }
const subjects = { ...identity(), operator: randomUUID(), finance: randomUUID(), headquarters: randomUUID() }
const policy = { configure: true, caps: { rent: ['display', 'order'] } }
const snapshot = t => staffData(t, 'policies')
const profile = (t, peer) => ({ ...registrationFor(t, peer), market_policy: policy })
const requestId = () => randomUUID()
const audit = code => {
  const today = new Date().toISOString().slice(0, 10)
  return 'audits?market=' + code + '&from=' + today + '&to=' + today
}
const command = (version = 1, enabled = false, area = 'test-0') => ({
  area_key: area, flow: 'rent', feature: 'display', enabled, value: { schema: 1 }, version, reason: 'supply_change'
})
const pathOf = ref => 'markets/' + ref + '/features'
const view = (page, base, suffix, code = 200) => adminCall(page, base, suffix, 'GET', null, code)

function prepare(t, password) {
  const staff = provision(t, password, subjects, false, true)
  const roles = t.region === 'cn'
    ? { headquarters: ['dashboard', 'regional.enter', 'hq.summary'] }
    : { operator: ['regional.enter', 'market.read', 'market.configure', 'catalog.price'],
        finance: ['regional.enter', 'payment.review', 'regional.audit'] }
  const users = { ...staff.users, ...staffData(t, 'matrix', { roles, password }) }
  for (const [name, actions] of Object.entries(roles)) {
    const allowed = actions.filter(x => x !== 'dashboard')
    if (name === 'finance') allowed.push('market.configure', 'market.read')
    approval(t, enroll(t, users, subjects, name, allowed))
  }
  return staff
}

async function session(t, base, password, name, check) {
  const meta = await browserSession({ allowed: [new URL(base).origin], width: 1440, height: 960 }, async page => {
    if (t.region === 'cn') await signIn(page, base, name, password)
    else await staffLogin(page, base, name, password)
    await check(page)
  })
  assert.deepEqual(meta.errors, [])
  report.browser = meta.browser
}

async function scopeOf(page, base) {
  const scope = await page.evaluate(async url => (await fetch(url, { cache:'no-store' })).headers.get('X-Admin-Scope'),
    base + '/regional/v1/contexts')
  assert.ok(/^[a-f0-9]{64}$/.test(scope))
  return scope
}

async function checkRole(t, base, staff, password, name, scenario, after) {
  await session(t, base, password, name, async page => {
    const { enter, read, auditRead, grants, switchable, configure } = scenario
    const code = local(t)
    const status = x => x ? 200 : 403
    const row = { region: t.region, role: name, code, calls: {} }
    const verify = async (id, path, expected) => {
      const data = await view(page, base, path, expected)
      row.calls[id] = expected
      return data
    }
    const info = await verify('AD01', 'contexts', status(enter))
    const addresses = await verify('AD07-list', 'markets?market=' + code, status(read))
    if (read) {
      assert.equal(addresses.items.length, 3)
      assert.ok(addresses.items.every(x => x.code === code && x.editable === !!configure && !('market_id' in x)))
    }
    if (enter) {
      row.regions = info.allowed_regions
      row.actions = info.actions[t.region.toUpperCase()][code]
      assert.equal(row.actions.includes('market.configure'), !!configure)
      assert.equal(row.actions.includes('regional.switch'), !!switchable)
      if (name === 'finance') assert.deepEqual(row.actions, ['payment.review', 'regional.audit', 'regional.enter'])
      if (name === 'headquarters') assert.deepEqual(row.actions, ['hq.summary', 'regional.enter'])
    }
    await verify('AD07-other', 'markets?market=test-b', 403)
    await verify('AD06-list', 'grants?market=' + code, status(grants))
    await verify('HQ04', audit(code), status(auditRead))
    await verify('HQ04-other', audit('test-b'), 403)
    const unregistered = await page.evaluate(async url => (await fetch(url, { redirect:'manual' })).status,
      base + '/regional/v1/unregistered-qa-probe')
    assert.equal(unregistered, 404)
    row.calls['unregistered'] = unregistered
    const hqSummary = await page.evaluate(async url => (await fetch(url, { redirect:'manual' })).status,
      base + '/regional/v1/hq/summary')
    assert.equal(hqSummary, name === 'headquarters' ? 404 : 403)
    row.calls['HQ02-guard'] = hqSummary
    const start = snapshot(t)
    const version = switchable ? 2 : 1
    const res = await adminCall(page, base, 'switch', 'POST', switchRequest(t, version), status(switchable))
    if (switchable) assert.ok(res.fields.ticket && res.fields.state)
    row.calls.AD02 = status(switchable)
    const post = (suffix, body, expected, headers = {}) =>
      adminCall(page, base, suffix, 'PUT', body, expected, { 'Idempotency-Key': requestId(), ...headers })
    await post('grants/' + staff.record.supervisor, { target_region: t.region.toUpperCase(), market_scope: [code],
      version: 1, actions: [], reason: 'review' }, 403)
    row.calls['AD06-self-or-denied'] = 403
    const scope = enter ? await scopeOf(page, base) : '0'.repeat(64)
    const change = (ref, body, expected, headers = {}) => post(pathOf(ref), body, expected,
      { 'X-Admin-Market': code, 'X-Admin-Scope': scope, ...headers })
    if (!configure) await change(start[code].ref, command(), 403)
    else await change(start[code].ref, command(), 403, { 'X-Admin-Market': 'test-b' })
    row.calls['AD07-forbidden'] = 403
    assert.deepEqual(snapshot(t)[code], start[code])
    if (!enter) assert.equal(await page.locator('[data-admin-regions]').count(), 0)
    if (name === 'headquarters') assert.equal(await page.locator('[data-open-policies]').count(), 0)
    if (after) await after(page, change, row, start)
    report.matrix.push(row)
    console.log('role', name, t.region)
  })
}

async function policyScreen(page, base, lang, width, name, change = false) {
  await page.setViewportSize({ width, height: 920 })
  const destination = base + '/dashboard?market=test-a&lang=' + lang
  await page.goto(destination, { waitUntil: 'networkidle' })
  const tool = page.locator('dialog.staff-policy')
  await page.locator('[data-open-policies]').click()
  const row = tool.locator('[data-area="test-0"]')
  await row.waitFor()
  const overflow = await tool.evaluate(node => {
    const r = node.getBoundingClientRect()
    return [node.scrollWidth - node.clientWidth, r.left >= 0 && r.right <= innerWidth, getComputedStyle(node).paddingLeft]
  })
  assert.deepEqual(overflow, [0, true, width < 560 ? '16px' : '22px'])
  const save = row.locator('[data-policy-save]')
  await row.locator('select').selectOption('approval')
  assert.ok(await save.isEnabled())
  await page.screenshot({ path: path.join(dir, name + '.jpg'), type: 'jpeg', quality: 82 })
  report.screens.push({ lang, width, overflow: overflow[0] })
  if (!change) {
    page.once('dialog', d => d.accept())
    await tool.locator('[data-dismiss-policy]').click()
    return
  }
  page.once('dialog', d => d.dismiss())
  await save.click()
  assert.ok(await save.isEnabled())
  page.once('dialog', d => d.accept())
  const [res] = await Promise.all([page.waitForResponse(r => r.request().method() === 'PUT' && r.url().endsWith('/features')), save.click()])
  assert.equal(res.status(), 200, 'screen change ' + res.status())
  const body = await res.json()
  assert.equal(body.data.enabled, true)
  assert.equal(body.data.version, 3)
  await tool.locator('[role=status]').filter({hasText:'变更已记录'}).waitFor()
  const table = page.locator('[data-policy-key="test-a/test-0/rent/display"]')
  assert.equal(await table.getAttribute('data-setting'), 'on')
  assert.equal(await table.locator('[data-policy-version]').textContent(), '3')
  assert.equal(page.url(), destination)
  await tool.locator('[data-policy-scope]').selectOption('audit/INTL/test-a')
  await tool.locator('[name=request_id]').fill(body.meta.request_id)
  await tool.locator('button[type=submit]').click()
  await tool.locator('fieldset').filter({hasText: body.meta.request_id}).waitFor()
  await page.screenshot({ path: path.join(dir, 'audit.jpg'), type: 'jpeg', quality: 82 })
  const history = await view(page, base, audit('test-a') + '&request_id=' + body.meta.request_id)
  assert.equal(history.items.length, 1)
  const item = history.items[0]
  assert.deepEqual([item.action, item.result, item.reason, item.before, item.after, item.previous_enabled, item.enabled],
    ['market.configure', 'changed', 'approval', 2, 3, false, true])
  assert.deepEqual([item.flow, item.feature, item.area_key], ['rent', 'display', 'test-0'])
  report.filteredAudit = { action: item.action, reason: item.reason, before: item.before, after: item.after }
}

async function edgeCases(change, row, start, intl, fixture, setup) {
  const ref = start['test-a'].ref
  const token = { 'Idempotency-Key': requestId() }
  const created = { ...command(), flow: 'buy', feature: 'order', area_key: '*' }
  delete created.version
  assert.equal(await change(start['test-b'].ref, command(), 404), 'NOT_VISIBLE')
  assert.equal(await change(ref, command(), 409, { 'X-Admin-Scope': '0'.repeat(64) }), 'VERSION_CONFLICT')
  assert.equal(await change(ref, { ...command(), region_override: 'CN' }, 422), 'VALIDATION_FAILED')
  assert.equal(await change(ref, { ...command(), value: { schema: 1, price: 1 } }, 422), 'VALIDATION_FAILED')
  assert.equal(await change(ref, { ...command(), reason: '' }, 422), 'VALIDATION_FAILED')
  assert.equal(await change(ref, { ...created, area_key: 'test-b-city' }, 404), 'NOT_VISIBLE')
  assert.equal(await change(ref, { ...created, enabled: true }, 403), 'ACTION_DENIED')
  let receipt
  await withWorkspace(intl, async (_, otherBase) => {
    await session(intl, otherBase, fixture.password, 'operator', async other => {
      const scope = await scopeOf(other, otherBase)
      const results = await Promise.all([
        change(ref, command(), 200, token),
        adminCall(other, otherBase, pathOf(ref), 'PUT', command(), 200, {
          ...token, 'X-Admin-Market': 'test-a', 'X-Admin-Scope': scope
        })
      ])
      receipt = results.find(x => !x.replayed)
      assert.ok(receipt)
      assert.deepEqual(results.find(x => x.replayed), { ...receipt, replayed: true })
      report.concurrent = { processes: 2, sessions: 2, applied: 1, replayed: 1 }
    })
  }, true, setup, 'staff')
  assert.deepEqual(receipt, { ref, version: 2, policy_rev: 2, enabled: false, replayed: false })
  assert.deepEqual(await change(ref, command(), 200, token), { ...receipt, replayed: true })
  assert.equal(await change(ref, { ...command(), reason: 'rollback' }, 409, token), 'IDEMPOTENCY_CONFLICT')
  assert.equal(await change(ref, command(), 409), 'VERSION_CONFLICT')
  const disabled = await change(ref, created, 200)
  assert.equal(disabled.version, 1)
  assert.equal(disabled.enabled, false)
  assert.equal(await change(ref, { ...created, version: 1, enabled: true }, 403), 'ACTION_DENIED')
  const wide = await change(ref, command(1, false, '*'), 200)
  assert.equal(wide.version, 2)
  assert.equal(await change(ref, command(2, true), 403), 'ACTION_DENIED')
  assert.equal((await change(ref, command(2, true, '*'), 200)).version, 3)
  row.calls['AD07-configure'] = 200
  report.edge = { wrongObject: 404, staleScope: 409, regionOverride: 422, payload: 422, emptyReason: 422, area: 404,
    cap: 403, disabledFirst: true, marketOff: 403, idempotent: true, changedIntent: 409, oldVersion: 409 }
}

await withLab(async ([cn, intl]) => {
  try {
    await preparePair([cn, intl], source, manifest, ['intl'])
    const fixture = prepareLegacy(cn)
    report.closed = await legacy(cn, fixture)
    const c = prepare(cn, fixture.password)
    const i = prepare(intl, fixture.password)
    const domestic = 'http://127.0.0.1:' + await reservePort()
    const foreign = 'http://127.0.0.1:' + await reservePort()
    const initialCN = snapshot(cn)
    const initial = snapshot(intl)
    const supervisor = { enter:true, read:true, switchable:true, auditRead:true, grants:true, configure:true }
    console.log('ready')
    await withHttp(cn, async origin => {
      const base = origin + '/' + fixture.prefix
      const role = (...args) => checkRole(cn, base, c, fixture.password, ...args)
      await role('ordinary', {})
      await role('all', {})
      await role('headquarters', { enter:true })
      await role('supervisor', supervisor, async (page, change, row, start) => {
        await page.locator('[data-admin-regions] summary').click()
        await page.locator('[data-open-policies]').click()
        const dialog = page.locator('dialog.staff-policy')
        await dialog.locator('[data-area="test-0"]').waitFor()
        await dialog.locator('[data-dismiss-policy]').click()
        const ref = start['test-cn'].ref
        assert.equal(await change(initial['test-a'].ref, command(), 404), 'NOT_VISIBLE')
        assert.equal((await change(ref, command(), 200)).version, 2)
        assert.equal((await change(ref, { ...command(2, true), reason: 'rollback' }, 200)).version, 3)
        row.calls['AD07-configure'] = 200
        row.calls['AD07-foreign-ref'] = 404
      })
    }, profile(cn, foreign))
    assert.deepEqual(snapshot(intl), initial)
    const afterCN = snapshot(cn)
    assert.equal(afterCN.applied, 2)
    assert.equal(afterCN.receipts, 2)
    const setup = (p, env) => Object.assign(p, { transfers: registrationFor(intl, domestic).transfers, market_policy: policy })
    await withWorkspace(intl, async (_, base) => {
      const role = (...args) => checkRole(intl, base, i, fixture.password, ...args)
      await role('finance', { enter:true, auditRead:true })
      await role('operator', { enter:true, read:true, configure:true },
        async (page, change, row, start) => edgeCases(change, row, start, intl, fixture, setup))
      await session(intl, base, fixture.password, 'supervisor', async page => {
        const data = await view(page, base, 'markets?market=test-a')
        assert.ok(data.items.some(x => x.flow === 'buy' && x.blocked === 'cap' && !x.can_enable))
        assert.ok(data.items.every(x => x.code === 'test-a'))
        for (const [lang, width] of [['en', 375], ['ja', 1024], ['zh_CN', 1440]]) {
          await policyScreen(page, base, lang, width, 'settings-' + lang, width === 1440)
        }
      })
    }, true, setup, 'staff')
    const after = snapshot(intl)
    assert.deepEqual(snapshot(cn), afterCN)
    assert.deepEqual(after['test-b'], initial['test-b'])
    assert.equal(after.applied, 5)
    assert.equal(after.applied, after.receipts)
    assert.equal(after['test-a'].revision, 6)
    for (const fault of ['admin.regional_acl', 'admin_route_permissions.regional_routes']) {
      await withWorkspace(intl, async (_, base) => {
        await session(intl, base, fixture.password, 'supervisor', async page => {
          assert.equal(await page.locator('[data-setting]').count(), 0)
          assert.equal(await view(page, base, 'markets?market=test-a', 403), 'ACTION_DENIED')
          assert.equal(await page.locator('[data-policy-scope] option[value^="settings/"]').count(), 0)
          const missing = await adminCall(page, base, pathOf(after['test-a'].ref), 'PUT', command(3), 403,
            { 'X-Admin-Market': 'test-a', 'X-Admin-Scope': await scopeOf(page, base), 'Idempotency-Key': requestId() })
          assert.equal(missing, 'ACTION_DENIED')
          report.missing.push({ fault, denied: 403, menu: false })
        })
      }, true, (p, env) => { setup(p, env); env.PC_QA_MISSING_POLICY = fault }, 'staff')
    }
    await withWorkspace(intl, async (_, base) => {
      await session(intl, base, fixture.password, 'operator', async page => {
        const data = await view(page, base, 'markets?market=test-a')
        assert.ok(data.items.length && data.items.every(x => !x.editable))
        const result = await adminCall(page, base, pathOf(after['test-a'].ref), 'PUT', command(3), 503,
          { 'X-Admin-Market': 'test-a', 'X-Admin-Scope': await scopeOf(page, base), 'Idempotency-Key': requestId() })
        assert.equal(result, 503)
        report.writeOff = result
      })
    }, true, (p, env) => { setup(p, env); p.market_policy = { ...policy, configure: false } }, 'staff')
    const final = snapshot(intl)
    assert.deepEqual(final['test-a'], after['test-a'])
    assert.deepEqual(final['test-b'], initial['test-b'])
    assert.equal(final.applied, after.applied)
    report.conservation = { unaffectedInternational: true, unaffectedDomestic: true, otherMarketUntouched: true,
      cn: { before: initialCN['test-cn'].revision, after: afterCN['test-cn'].revision, audits: afterCN.applied,
        receipts: afterCN.receipts, refused: afterCN.denied },
      intl: { before: initial['test-a'].revision, after: final['test-a'].revision, audits: final.applied,
        receipts: final.receipts, refused: final.denied } }
    await takeOffline(intl)
    report.rollback = await legacy(cn, fixture)
    assert.deepEqual(report.closed, report.rollback)
    assert.equal(report.matrix.length, 6)
    fs.writeFileSync(path.join(dir, 'matrix.json'), JSON.stringify(report, null, 2) + '\n', { flag: 'wx' })
    console.log('passed', report.conservation)
  } catch (e) {
    console.log('stopped', e.name, e.message.slice(0, 180).replace(/[a-f0-9]{40,}/g, '[redacted]'),
      e.stack.split('\n').filter(x => /at .*?(?:staff|matrix|workspace)\.mjs/.test(x)).slice(0, 4))
    throw new Error('MATRIX_QA')
  }
})
