import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import path from 'node:path'
import fs from 'node:fs'
import { withLab } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { browserSession } from './browser.mjs'
import { staffLogin } from './workspace.mjs'
import { adminCall, approval, enroll, identity, staffData } from './staff.mjs'
import { deliver, environment, provisionStaff, withStaffPair } from './staff-pair.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'exports-'))
console.log('evidence', path.basename(dir))
const report = { workers: [], denied: {} }
const subjects = identity()
const endpoint = 'audits/exports'
const today = new Date().toISOString().slice(0, 10)
const criteria = { from: today, to: today }
const screen = (page, filename) => page.screenshot({ path: path.join(dir, filename + '.jpg'), type: 'jpeg', quality: 85 })

async function headersFor(page, base, market = 'test-a') {
  const scope = await page.evaluate(async url => (await fetch(url, { cache:'no-store' })).headers.get('X-Admin-Scope'),
    base + '/regional/v1/contexts')
  assert.ok(/^[a-f0-9]{64}$/.test(scope))
  return { 'X-Admin-Scope': scope, 'X-Admin-Market': market }
}

async function file(page, base, ref, headers, status = 403) {
  const res = await page.evaluate(async ({ url, headers }) => {
    const response = await fetch(url, { headers, cache:'no-store', redirect:'manual' })
    const body = await response.text()
    return { status: response.status, cache: response.headers.get('cache-control'),
      csv: !!response.headers.get('content-type')?.startsWith('text/csv'), leaked: body.includes('occurred_at,request_id') }
  }, { url: base + '/regional/v1/' + endpoint + '/' + ref + '/file', headers })
  assert.equal(res.status, status, 'file ' + status)
  assert.ok(res.cache.includes('no-store') && res.csv === (status === 200) && res.leaked === res.csv)
  return res.status
}

async function readCSV(download) {
  assert.equal(download.suggestedFilename(), 'regional-audit.csv')
  const bytes = []
  for await (const data of await download.createReadStream()) bytes.push(data)
  const csv = Buffer.concat(bytes).toString('utf8')
  assert.doesNotMatch(csv, /subject|digest|issued_by|@|test-cn|test-b|session_hash|password|ticket|admin_id/i)
  const [header, ...items] = csv.trimEnd().split('\n')
  assert.equal(header, 'ref,region,market,action,target,result,reason,version,occurred_at,request_id')
  assert.ok(items.length > 0 && items.every(row => row.split(',').length === 10 && row.includes(',INTL,test-a,')))
  await download.delete()
  return items.length
}

await withLab(async ([cn, intl]) => {
  try {
    await preparePair([cn, intl], source, manifest, ['intl'])
    const { password } = prepareLegacy(cn)
    provisionStaff(cn, password, subjects, true)
    const staff = provisionStaff(intl, password, subjects, true)
    const extra = enroll(intl, staff.users, subjects, 'supervisor',
      ['regional.enter', 'market.read', 'regional.audit', 'regional.audit.export'])
    approval(intl, { ...extra, market_key: 'test-b' })
    const pair = await environment(cn, intl)
    const { domestic: d, international: i } = pair
    const base = i.origin + '/admin'
    i.profile.transfers.audit_exports = true
    const drain = () => deliver(i, d, false, true)
    const snapshot = () => staffData(intl, 'exports')
    const session = async (name, run) => {
      const meta = await browserSession({ allowed: [i.origin], auditDownload: name === 'supervisor', width: 1440, height: 970 }, async page => {
        await staffLogin(page, base, name, password)
        await run(page, await headersFor(page, base))
      })
      assert.deepEqual(meta.errors, [])
      report.chrome = meta.browser
    }
    await withStaffPair(pair, async () => {
      await session('shared', async (page, headers) => {
        assert.equal(await page.locator('[data-export-start]').count(), 0)
        report.denied.ordinary = await adminCall(page, base, endpoint, 'POST', criteria, 403,
          { ...headers, 'Idempotency-Key': randomUUID() })
      })
      await session('supervisor', async (page, headers) => {
        const poll = (ref, status = 200, change = {}) => adminCall(page, base, endpoint + '/' + ref, 'GET', null,
          status, { ...headers, ...change })
        const post = (key, status = 200, data = criteria, change = {}) => adminCall(page, base, endpoint, 'POST', data, status,
          { ...headers, 'Idempotency-Key': key, ...change })
        const tool = page.locator('[data-policy-controls]')
        await tool.locator('[data-open-policies]').click()
        await tool.locator('[data-policy-scope]').selectOption('audit/INTL/test-a')
        await tool.locator('[data-policy-items] fieldset').first().waitFor()
        const [start] = await Promise.all([
          page.waitForResponse(r => r.url().endsWith('/' + endpoint) && r.request().method() === 'POST'),
          tool.locator('[data-export-start]').click()
        ])
        assert.equal(start.status(), 200, 'start export ' + start.status())
        const { data: first } = await start.json()
        assert.equal(first.status, 'queued')
        assert.equal((await poll(first.ref)).status, 'queued')
        report.denied.early = await file(page, base, first.ref, headers, 409)
        await screen(page, 'queued')
        console.log('queued')
        const workers = await Promise.all([drain(), drain()])
        assert.equal(workers.reduce((total, w) => total + w.ready, 0), 1)
        report.workers.push(...workers)
        const answer = await poll(first.ref)
        assert.equal(answer.status, 'ready')
        await tool.locator('[data-export-download]').waitFor()
        const visible = await tool.locator('[data-policy-items]').innerText()
        assert.ok(visible.includes('登记授权') && visible.includes('无此操作权限'))
        assert.doesNotMatch(visible, /regional\.grants\.enroll|ACTION_DENIED/)
        await screen(page, 'ready')
        const [download] = await Promise.all([
          page.waitForEvent('download'), tool.locator('[data-export-download]').click()
        ])
        report.rows = await readCSV(download)
        assert.equal(answer.rows, report.rows)
        const sealed = path.join(intl.resources.root, 'exports', 'audit', first.ref + '.enc')
        const cipher = fs.readFileSync(sealed)
        assert.ok(cipher.length > 100 && !cipher.includes('test-a') && !cipher.includes('request_id'))
        assert.ok(!fs.existsSync(path.join(cn.resources.root, 'exports', 'audit', first.ref + '.enc')))
        report.private = true
        console.log('download', report.rows)
        await session('supervisor', async (other, otherHeaders) => {
          report.denied.otherSession = await file(other, base, first.ref, otherHeaders)
        })
        report.denied.otherMarket = await file(page, base, first.ref, { ...headers, 'X-Admin-Market':'test-b' })
        report.denied.changed = await file(page, base, first.ref, { ...headers, 'X-Admin-Scope':'0'.repeat(64) })
        report.denied.unknown = await file(page, base, randomUUID(), headers)
        report.denied.region = await post(randomUUID(), 403, criteria, { 'X-Admin-Market':'test-cn' })
        report.denied.invalid = await post(randomUUID(), 422, { ...criteria, target_region:'CN' })
        const key = randomUUID()
        const second = await post(key)
        assert.equal(second.status, 'queued')
        assert.deepEqual(await post(key), { ...second, replayed:true })
        report.denied.key = await post(key, 409, { ...criteria, action:'regional.grants.enroll' })
        assert.equal(snapshot().tasks.length, 2)
        staffData(intl, 'expire', { subject: subjects.supervisor, region: 'INTL', market: 'test-a' })
        const stopped = await drain()
        report.workers.push(stopped)
        assert.equal(stopped.revoked, 1)
        report.denied.poll = await poll(second.ref, 403)
        report.denied.stale = await file(page, base, first.ref, headers)
        report.denied.replay = await post(key, 403)
        assert.equal(fs.readdirSync(path.dirname(sealed)).length, 1)
        const [rejected] = await Promise.all([
          page.waitForResponse(r => r.url().endsWith('/file')),
          tool.locator('[data-export-download]').click()
        ])
        assert.equal(rejected.status(), 403)
        await tool.locator('[data-export-download]').waitFor({ state: 'hidden' })
        assert.equal(await tool.locator('[data-policy-items] fieldset').count(), 0)
        await screen(page, 'revoked')
        await tool.locator('[data-dismiss-policy]').click()
        const updated = await headersFor(page, base, 'test-b')
        assert.notEqual(updated['X-Admin-Scope'], headers['X-Admin-Scope'])
        report.denied.sameIdentity = await file(page, base, first.ref, updated)
        const lost = await post(randomUUID(), 200, criteria, updated)
        assert.equal(lost.status, 'queued')
        await page.locator('[data-logout] button').click()
        await page.waitForURL(base + '/login')
        const again = await drain()
        report.workers.push(again)
        assert.equal(again.ready, 0)
        report.denied.logout = await file(page, base, first.ref, updated)
        assert.equal(fs.existsSync(sealed), false)
      })
    })
    report.intl = snapshot()
    report.cn = staffData(cn, 'exports')
    assert.equal(report.cn.tasks.length, 0)
    assert.equal(report.intl.receipts, 3)
    assert.equal(+report.intl.checks.downloaded, 1)
    assert.equal(+report.intl.checks.ready, 1)
    assert.equal(+report.intl.checks.revoked, 1)
    assert.ok(report.intl.tasks.every(job => job.purged && job.status === 'expired'))
    console.log('passed', report.intl.checks)
    fs.writeFileSync(path.join(dir, 'exports.json'), JSON.stringify(report, null, 2) + '\n', { flag: 'wx' })
  } catch (e) {
    console.log('stopped', e.name, e.message.slice(0,180).replace(/[a-f0-9]{36,}/g, '[hidden]'),
      e.stack.split('\n').filter(x => /at .*?(?:exports|staff|workspace)\.mjs/.test(x)).slice(0,5))
    throw new Error('EXPORT_QA')
  }
})
