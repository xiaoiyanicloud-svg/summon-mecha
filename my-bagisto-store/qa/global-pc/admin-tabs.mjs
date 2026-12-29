import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import path from 'node:path'
import fs from 'node:fs'
import { withLab, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php, withHttp } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { legacy } from './regional.mjs'
import { browserSession } from './browser.mjs'
import { signIn } from './admin-tools.mjs'
import { staffLogin } from './workspace.mjs'
import { adminCall, approval, enroll, identity, staffData, exposure } from './staff.mjs'
import { deliver, environment, provisionStaff, revoke, submit, withStaffPair } from './staff-pair.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'tabs-'))
console.log('evidence', path.basename(dir))
const subjects = identity()
const secrets = []
const report = { switches: [], checks: [] }
const notes = t => staffData(t, 'order-check')
const shot = (page, name) => page.screenshot({ path: path.join(dir, name + '.jpg'), type: 'jpeg', quality: 85 })
const next = (page, base) => adminCall(page, base, 'contexts', 'GET', null, 200)
const submitComment = async (page, base) => {
  assert.equal(await page.locator('[name=customer_notified]:checked').count(), 0)
  const [res] = await Promise.all([
    page.waitForResponse(r => r.url() === base + '/sales/orders/comment/701' && r.request().method() === 'POST'),
    page.locator('form[action$="orders/comment/701"] button[type=submit]').click()
  ])
  assert.equal(res.status(), 302)
  await page.waitForURL(base + '/sales/orders/view/701', { waitUntil: 'networkidle' })
}

async function hidden(page, base) {
  const denied = [
    ['GET','sales/orders/view/701'], ['POST','sales/orders/comment/701'], ['GET','sales/orders/search?query=QA-SAME-701'],
    ['GET','sales/orders?pagination[page]=1&pagination[per_page]=10'], ['GET','customers/view/101'],
    ['GET','customers/search?query=case01'], ['POST','customers/mass-update'],
    ['GET','customers/support/conversations'], ['GET','get-notifications'], ['POST','read-all-notifications'],
    ['GET','configuration/search?query=case01'], ['GET','catalog/products/501/1'],
    ['POST','catalog/products/mass-update'], ['POST','catalog/skills/import'], ['GET','search/skills?query=QA'],
    ['GET','reporting/sales/stats'], ['GET','reporting/sales/export'], ['GET','reporting/products/view/stats'],
    ['GET','reporting/customers/export'], ['GET','catalog/ecosystem/registrations/exports/' + '0'.repeat(64)],
    ['GET','regional/v1/grants/' + randomUUID()], ['GET','regional/v1/audits/exports/701/file']
  ]
  const results = await page.evaluate(async ({ denied, base }) => {
    const list = []
    for (const [method, suffix] of denied) {
      const res = await fetch(base + '/' + suffix, { method, cache:'no-store', redirect:'manual',
        headers:{ Accept:'application/json', 'X-Requested-With':'XMLHttpRequest',
          'X-CSRF-TOKEN':document.querySelector('[name=_token]').value, 'Content-Type':'application/json' },
        body:method === 'GET' ? undefined : JSON.stringify({comment:'QA-INTL', indices:[501], status:1}) })
      list.push([res.status, (await res.text()).length, res.headers.get('cache-control')?.includes('no-store')])
    }
    return list
  }, { denied, base })
  for (const result of results) assert.deepEqual(result, [404,0,true])
  report.checks = denied.map(([method, url], index) => [method, url.split('?')[0].replace(/[a-f0-9-]{36,}/, ':ref'), ...results[index]])
}

async function pick(page, context, base, dest, code, status, dirty = false) {
  const button = page.locator('[data-transfer-market="' + code + '"]')
  let prompt = false
  if (dirty) page.once('dialog', async dialog => {
    assert.equal(dialog.type(), 'confirm')
    prompt = true
    await dialog.accept()
  })
  const target = dest.origin + '/admin'
  const action = target + '/regional/v1/switch/accept'
  const result = new Promise(resolve => {
    const listen = response => {
      if (response.url() === action) {
        context.off('response', listen)
        resolve(response)
      }
    }
    context.on('response', listen)
  })
  const [tab, issued] = await Promise.all([
    context.waitForEvent('page'), page.waitForResponse(r => r.url() === base + '/regional/v1/switch'),
    button.click()
  ])
  assert.equal(prompt, dirty)
  assert.equal(issued.status(), 200, 'transfer ' + issued.status())
  const { data } = await issued.json()
  secrets.push(data.fields.ticket, data.fields.state)
  let timeout
  const res = await Promise.race([result, new Promise((resolve, reject) => {
    timeout = setTimeout(() => reject(new Error('No destination form request')), 14000)
  })]).finally(() => clearTimeout(timeout))
  assert.equal(res.status(), status, 'target ' + res.status())
  const fields = new URLSearchParams(res.request().postData())
  assert.deepEqual([...fields.keys()], ['ticket','state','return_key'])
  assert.equal(fields.get('return_key'), 'dashboard')
  const headers = await res.request().allHeaders()
  assert.equal(headers.origin, new URL(base).origin)
  assert.ok(!headers.referer || headers.referer === headers.origin + '/')
  const record = { source: new URL(base).port, destination: new URL(target).port, market: code, status,
    transport: 'POST', fields: [...fields.keys()], newTab: true, unsaved: dirty }
  report.switches.push(record)
  if (status === 303) {
    const path = '/admin/dashboard?market=' + code
    assert.equal(res.headers().location, dest.origin + path)
    await tab.waitForURL(dest.origin + path, { waitUntil:'networkidle' })
    await tab.locator('[data-workspace][data-ready="1"] [data-current]').waitFor()
    assert.equal(await tab.evaluate(() => window.opener === null), true)
    const persisted = await tab.evaluate(() => [location.href, JSON.stringify(localStorage), JSON.stringify(sessionStorage)].join(' '))
    assert.ok(secrets.every(k => !persisted.includes(k)) && !persisted.includes('QA-CN-DRAFT'))
    assert.equal(await tab.locator('[data-transfer-market]').count(), 0)
    record.path = path
  }
  return tab
}

async function domestic(page, base, fixture, name, enabled, memo) {
  await signIn(page, base, name, fixture.password)
  const res = await page.goto(base + '/sales/orders/view/701', { waitUntil:'networkidle' })
  assert.equal(res.status(), 200, 'order view ' + res.status())
  const input = page.locator('[name=comment]:visible')
  await input.fill(memo)
  const control = page.locator('[data-admin-regions]')
  assert.equal(await control.count(), Number(enabled))
  if (enabled) await control.locator('summary').click()
  return input
}

await withLab(async ([cn,intl]) => {
  try {
    await preparePair([cn,intl], source, manifest, ['intl'])
    php(cn, 'schema', 'market-fixture.php', ['numbers'])
    const fixture = prepareLegacy(cn)
    report.baseline = await legacy(cn, fixture)
    provisionStaff(cn, fixture.password, subjects, true)
    const staff = provisionStaff(intl, fixture.password, subjects, true)
    const extra = enroll(intl, staff.users, subjects, 'supervisor', ['regional.enter','market.read'])
    approval(intl, { ...extra, market_key:'test-b' })
    for (const t of [cn,intl]) {
      php(t, 'schema', 'market-fixture.php', ['populate'], {password:fixture.password})
      assert.equal(notes(t).same, 1)
    }
    report.orderIdentity = staffData(cn,'order-identity-fixture')
    await withHttp(cn,async root => {
      const check = await browserSession({allowed:[root],width:1280,height:900},async page => {
        const url = root + '/' + fixture.prefix
        await signIn(page,url,'shared',fixture.password)
        const old = await page.goto(url + '/sales/orders/view/701',{waitUntil:'networkidle'})
        report.unregisteredPayment = { method:'manual_qa', switchEnabled:false, status:old.status() }
        console.log('old payment name after association',old.status())
      })
      assert.deepEqual(check.errors,[])
    })
    // 仅指定的合成国内订单使用旧详情模板能解析的、P00 已使用的本地付款方式。不执行支付。
    report.viewFixture = staffData(cn, 'order-view-fixture')
    const pair = await environment(cn, intl)
    const { domestic:d, international:i, origin } = pair
    const base = origin + '/' + fixture.prefix
    const intlBase = i.origin + '/admin'
    for (const zone of [d,i]) Object.assign(zone.profile.transfers, { interactive:true, audit_exports:true })
    report.before = [notes(cn), notes(intl)]
    const chrome = async run => {
      const meta = await browserSession({allowed:[origin, d.origin, i.origin], width:1440, height:940}, async (page,_,ctx) => {
        const urls = []
        ctx.on('request', r => urls.push(r.url()))
        await run(page,ctx)
        assert.ok(urls.every(url => !/[?&](ticket|state)=|QA-CN-DRAFT/.test(url) && secrets.every(k => !url.includes(k))))
      })
      report.chrome = meta.browser
      assert.deepEqual(meta.errors, [])
    }
    console.log('prepared')
    await withStaffPair(pair, async () => {
      await chrome(async (page, ctx) => {
        const memo = 'QA-CN-DRAFT'
        const input = await domestic(page, base, fixture, 'shared', true, memo)
        const button = page.locator('[data-transfer-market="test-a"]')
        await button.waitFor()
        await shot(page, 'source')
        let cancelled = 0
        page.once('dialog', async dialog => { cancelled++; await dialog.dismiss() })
        await button.click()
        assert.equal(cancelled, 1)
        assert.equal(ctx.pages().length, 1)
        assert.equal(staffData(cn, 'report').issued, 0)
        assert.equal(await input.inputValue(), memo)
        report.cancel = { issued:0, tabs:1, retained:true }
        i.offline = true
        const failed = await pick(page,ctx,base,i,'test-a',503,true)
        i.offline = false
        await failed.close()
        assert.equal((await next(page,base)).current, 'CN')
        assert.equal(await input.inputValue(), memo)
        await page.locator('[data-admin-regions] summary').click()
        await submitComment(page,base)
        assert.equal(notes(cn).comments[0].comment,memo)
        assert.deepEqual(notes(intl),report.before[1])
        console.log('cancel and outage')
      })
      await chrome(async (page,ctx) => {
        const input = await domestic(page, base, fixture, 'supervisor', true, 'QA-CN-ORIGINAL')
        const target = await pick(page,ctx,base,i,'test-a',303,true)
        await shot(target,'target')
        assert.equal(await input.inputValue(), 'QA-CN-ORIGINAL')
        assert.equal((await next(target,intlBase)).current,'INTL')
        await hidden(target,intlBase)
        await page.bringToFront()
        await page.locator('[data-admin-regions] summary').click()
        await submitComment(page,base)
        assert.equal(notes(cn).comments[1].comment,'QA-CN-ORIGINAL')
        assert.deepEqual(notes(intl),report.before[1])
        await shot(page,'written')
        report.after = [notes(cn),notes(intl)]
        assert.ok(report.after[0].comments.every(c => !c.customer_notified))
        console.log('dual targets', report.checks.length)
        await target.bringToFront()
        const today = new Date().toISOString().slice(0,10)
        const endpoint = 'audits/exports'
        const scope = await target.evaluate(async url => (await fetch(url)).headers.get('X-Admin-Scope'), intlBase + '/regional/v1/contexts')
        const start = () => adminCall(target,intlBase,endpoint,'POST',{from:today,to:today},200,
          { 'X-Admin-Scope':scope,'X-Admin-Market':'test-a','Idempotency-Key':randomUUID() })
        const first = await start()
        const work = () => deliver(i,d,false,true)
        const ready = await work()
        assert.equal(ready.ready,1)
        const pending = await start()
        assert.equal(pending.status,'queued')
        const version = (await next(page,base)).grant_version
        const event = {event_id:randomUUID(), subject:subjects.supervisor, auth_version:version, reason:'permission_changed'}
        assert.deepEqual(await submit(d,i,revoke,event),{replayed:false})
        assert.deepEqual(await submit(d,i,revoke,event),{replayed:true})
        const denied = await work()
        assert.equal(denied.revoked,1)
        for (const suffix of [first.ref + '/file', pending.ref]) {
          assert.equal(await adminCall(target,intlBase,endpoint + '/' + suffix,'GET',null,403,
            { 'X-Admin-Scope':scope,'X-Admin-Market':'test-a' }), 'ACTION_DENIED')
        }
        const count = staffData(intl,'leases',{secrets}).withdrawals
        assert.equal(count,1)
        report.linked = {ready,denied,withdrawals:count,applied:1,replays:1,download:403,status:403}
        await target.goto(intlBase + '/dashboard?market=test-a', { waitUntil:'networkidle' })
        assert.equal(target.url(), intlBase + '/login')
        assert.equal((await next(page,base)).current,'CN')
        console.log('worker and link')
      })
      await chrome(async (page,ctx) => {
        await staffLogin(page,intlBase,'supervisor',fixture.password)
        const original = await ctx.newPage()
        await original.goto(page.url(),{waitUntil:'networkidle'})
        const filter = page.locator('[name=enabled]')
        await filter.selectOption('off')
        const choose = page.locator('[data-navigate=market]')
        page.once('dialog',d => d.dismiss())
        await choose.selectOption('test-b')
        assert.equal(await choose.inputValue(),'test-a')
        assert.equal(await filter.inputValue(),'off')
        page.once('dialog',d => d.accept())
        await choose.selectOption('test-b')
        await page.waitForURL(/dashboard\?market=test-b&lang=/,{waitUntil:'networkidle'})
        assert.equal(await filter.inputValue(),'all')
        assert.equal(await original.locator('[data-navigate=market]').inputValue(),'test-a')
        assert.equal(await original.locator('[name=enabled]').inputValue(),'all')
        assert.equal(await page.locator('[data-transfer-zone]').count(),0)
        assert.equal(await page.locator('[data-export-start]').count(),0)
        report.markets = {first:'test-a',second:'test-b',retainedOnCancel:true,transferredDraft:false}
        const target = await pick(original,ctx,intlBase,d,'test-cn',303)
        await shot(target,'reverse')
        await target.locator('[data-logout] button').click()
        await target.waitForURL(d.origin + '/admin/login')
        assert.equal((await next(original,intlBase)).current,'INTL')
        await original.locator('[data-logout] button').click()
        await original.waitForURL(intlBase + '/login')
        assert.equal(await adminCall(page,intlBase,'contexts','GET',null,403),'ACTION_DENIED')
        report.logout = {sourceKept:true,oldSibling:403}
      })
    })
    report.files = exposure(cn,secrets) + exposure(intl,secrets)
    report.secretCount = secrets.length
    report.original = notes(cn)
    assert.deepEqual(notes(intl),report.before[1])
    await takeOffline(intl)
    const old = async (active, memo) => withHttp(cn, async site => {
      const url = site + '/' + fixture.prefix
      const meta = await browserSession({allowed:[site],width:1440,height:940}, async page => {
        const input = await domestic(page,url,fixture,'supervisor',active,memo)
        assert.equal(await input.inputValue(),memo)
        if (active) await page.locator('[data-admin-regions] summary').click()
        await submitComment(page,url)
        const results = await page.evaluate(async base => {
          const out = []
          for (const path of ['/sales/orders/search?query=QA-SAME-701','/get-notifications','/customers/search?query=case01',
            '/reporting/sales','/reporting/customers','/reporting/products']) {
            const res = await fetch(base + path,{cache:'no-store',redirect:'manual'})
            const text = await res.text()
            // 允许顶栏显示已授权目标市场名，旧数据、统计和搜索中仍不得出现国际标记。
            let content = text
            if (res.headers.get('content-type')?.includes('text/html')) {
              const doc = new DOMParser().parseFromString(text,'text/html')
              doc.querySelectorAll('[data-admin-regions]').forEach(el => el.remove())
              doc.querySelectorAll('script').forEach(el => {
                if (el.textContent.includes('data-region-transfer')) el.remove()
              })
              content = doc.documentElement.outerHTML
            }
            const leaked = /QA-SAME-702|QA-INTL|intl-02@example|test-b"/.test(text) || /test-a"/.test(content)
            const correct = path.includes('orders/search') ? text.includes('QA-SAME-701')
              : path.includes('customers/search') ? text.includes('case01@example.invalid') : true
            out.push([path.split('?')[0],res.status,leaked,correct])
          }
          return out
        },url)
        assert.ok(results.every(([,s,leak,ok]) => s === 200 && !leak && ok),JSON.stringify(results))
        report[active?'offline':'closed'] = results
        await shot(page,active?'offline':'rolled-back')
      })
      assert.deepEqual(meta.errors,[])
    },active ? d.profile : null)
    await old(true,'QA-CN-OFFLINE')
    await old(false,'QA-CN-ROLLBACK')
    assert.deepEqual(report.offline,report.closed)
    report.final = notes(cn)
    assert.deepEqual(report.final.comments.map(x => x.comment),['QA-CN-DRAFT','QA-CN-ORIGINAL','QA-CN-OFFLINE','QA-CN-ROLLBACK'])
    report.rollback = await legacy(cn,fixture)
    assert.deepEqual(report.baseline,report.rollback)
    const log = path.join(cn.app,'storage/logs/laravel.log')
    const errors = fs.existsSync(log) ? fs.readFileSync(log,'utf8').split('\n').filter(line => line.includes('testing.ERROR:')) : []
    report.errors = { unregisteredPayment:errors.filter(line => line.includes('getAdditionalDetails')).length,
      unexpected:errors.filter(line => !line.includes('getAdditionalDetails')).length }
    assert.equal(report.errors.unexpected,0,'unexplained server errors')
    assert.equal(report.errors.unregisteredPayment,report.unregisteredPayment.status === 500 ? 1 : 0)
    fs.writeFileSync(path.join(dir,'tabs.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.switches.map(x=>x.status),report.linked)
  } catch(e) {
    const folder = path.join(cn.app,'storage/logs')
    if (fs.existsSync(folder)) {
      for (const file of fs.readdirSync(folder).filter(n => /^[a-z0-9.-]+\.log$/i.test(n))) {
        const lines = fs.readFileSync(path.join(folder,file),'utf8').split('\n').filter(l => l.includes('testing.ERROR'))
        for (const line of lines.slice(-4)) {
          const location = line.match(/[\w-]+(?:\.blade)?\.php(?::\d+)?/g) || []
          const types = line.match(/SQLSTATE\[\w+\]|(?:[a-zA-Z]+::)?getAdditionalDetails|(?:Unknown column|Trying to access|Undefined|Attempt to read|Call to|Missing|Not found)/g)
          console.log('old view diagnostic',location.slice(0,3),types?.slice(0,3))
        }
      }
    }
    console.log('stopped',e.name,e.message.slice(0,260).replace(/[a-f0-9]{36,}/g,'[hidden]'),
      e.stack.split('\n').filter(x=>/at .*?(?:tabs|staff|workspace)\.mjs/.test(x)).slice(0,5))
    throw new Error('TABS_QA')
  }
})
