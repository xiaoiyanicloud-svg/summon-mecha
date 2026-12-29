import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import { withLab, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { testLegacy, prepareLegacy } from './profile.mjs'
import { browserSession } from './browser.mjs'
import { staffLogin, withWorkspace } from './workspace.mjs'
import { adminCall, identity, staffData } from './staff.mjs'
import { deliver, environment, provisionStaff } from './staff-pair.mjs'
import { legacy } from './regional.mjs'

const [source, parent, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(parent), 'staff-load-'))
const save = (key, value) => fs.writeFileSync(path.join(dir, key + '.json'), JSON.stringify(value, null,
  key.startsWith('window') ? 0 : 2) + '\n', { flag:'wx' })
console.log('evidence', path.basename(dir))

// 国内沿用 P00 固定样本、并发、节拍和实际 Worker。额外负载使用独立国际服务与私有文件。
await withLab(async ([cn, intl]) => {
  await preparePair([cn,intl], source, manifest, ['intl'])
  const fixture = prepareLegacy(cn)
  const before = await legacy(cn, fixture)
  provisionStaff(intl, fixture.password, identity(), true)
  const { domestic:d, international:i } = await environment(cn,intl)
  i.profile.transfers.audit_exports = true
  const status = { before, auditFiles:0, replays:0, jobs:0 }
  await withWorkspace(intl, async (site, base) => {
    const meta = await browserSession({ allowed:[site],width:1280,height:900 },async page => {
      await staffLogin(page,base,'supervisor',fixture.password)
      const scope = await page.evaluate(async url => (await fetch(url)).headers.get('X-Admin-Scope'),
        base + '/regional/v1/contexts')
      const headers = { 'X-Admin-Scope':scope,'X-Admin-Market':'test-a' }
      const run = async (round, cycles, intervalMs) => {
        const elapsed = [], start = performance.now()
        const number = [2,4,8][round-1]
        const spacing = cycles * intervalMs / number
        for (let j = 0;j < number;j++) {
          const due = start + j*spacing + intervalMs / 2
          if (due > performance.now()) await delay(due - performance.now())
          const begin = performance.now()
          const id = randomUUID()
          const date = new Date().toISOString().slice(0,10)
          const push = () => adminCall(page,base,'audits/exports','POST',{from:date,to:date},200,
            {...headers,'Idempotency-Key':id})
          const first = await push()
          assert.equal(first.replayed,false)
          const second = await push()
          assert.deepEqual(second,{...first,replayed:true})
          status.replays++
          const worker = await deliver(i,d,false,true)
          assert.equal(worker.ready,1)
          status.jobs++
          const path = 'audits/exports/'+first.ref
          const result = await adminCall(page,base,path,'GET',null,200,headers)
          assert.equal(result.status,'ready')
          const downloaded = await page.evaluate(async ({url,headers}) => {
            const r = await fetch(url,{headers,cache:'no-store'})
            const s = await r.text()
            return r.status === 200 && r.headers.get('content-type')?.startsWith('text/csv') &&
              s.includes(',INTL,test-a,') && !s.includes('test-cn') && !s.includes('test-b')
          }, {url:base+'/regional/v1/'+path+'/file',headers})
          assert.ok(downloaded)
          status.auditFiles++
          elapsed.push({ms:Math.round(performance.now()-begin),rows:result.rows})
        }
        return { workers:number, elapsed }
      }
      const result = await testLegacy(cn,save,fixture,run)
      assert.deepEqual(result.failures,[])
      console.log('legacy',result.summary)
    })
    assert.deepEqual(meta.errors,[])
    status.browser = meta.browser
  }, true, i.configure, 'staff', i.own)
  const data = staffData(intl,'exports')
  assert.equal(data.receipts,14)
  assert.equal(+data.checks.ready,14)
  assert.equal(+data.checks.downloaded,14)
  status.audit = data.checks
  await takeOffline(intl)
  status.rollback = await legacy(cn, fixture)
  assert.deepEqual(status.before,status.rollback)
  save('staff',status)
  console.log('passed',status)
})
