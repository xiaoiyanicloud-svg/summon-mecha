import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, takeOffline, probe } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { php, withHttp } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { deploy, legacy, registration } from './regional.mjs'
import { browserSession } from './browser.mjs'
import { staffProfile, signIn } from './admin-tools.mjs'
import { previous } from './previous.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output), 'admin-grid-'))
console.log('evidence', path.basename(dir))
const record = {}
const save = (id, data) => fs.writeFileSync(path.join(dir, id + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })

async function inspect(cn, fixture, label, profile) {
  const users = {}
  await withHttp(cn, async origin => {
    for (const actor of ['ordinary', 'all']) {
      const base = origin + '/' + fixture.prefix
      const item = users[actor] = {}
      let step = 'login'
      const stats = await browserSession({ allowed: [origin], width: 1440, height: 960 }, async (page, metrics) => {
        const snap = name => page.screenshot({ path: path.join(dir, [label, actor, name].join('-') + '.jpg'),
          type: 'jpeg', quality: 84, animations: 'disabled' })
        const ready = () => page.waitForLoadState('networkidle')
        const grids = item.grids = []
        const calls = []
        page.on('request', request => {
          const url = new URL(request.url())
          if (url.pathname.includes('/regional/')) calls.push(url.pathname)
        })
        const pending = []
        const readGrid = async response => {
          const url = new URL(response.url())
          if (url.pathname !== '/' + fixture.prefix + '/customers' || !response.headers()['content-type']?.includes('json')) return
          try {
            const { columns, meta, records } = await response.json()
            grids.push({ status: response.status(), columns: columns.map(c => c.index),
              page: meta.current_page, total: meta.total, rows: records.length })
          } catch { metrics.errors.push('grid response') }
        }
        page.on('response', response => pending.push(readGrid(response)))
        const afterGrid = async (trigger, pageNumber, count) => {
          const [matched] = await Promise.all([
            page.waitForResponse(async response => {
              if (new URL(response.url()).pathname !== '/' + fixture.prefix + '/customers'
                || !response.headers()['content-type']?.includes('json')) return false
              const { meta } = await response.json()
              return meta?.current_page === pageNumber && meta?.total === count
            }),
            trigger()
          ])
          assert.equal(matched.status(), 200)
          await Promise.all(pending)
        }
        try {
          await signIn(page, base, actor, fixture.password)
          step = 'theme'
          assert.equal(await page.locator('[data-admin-regions]').count(), 0)
          const links = page.locator('.sm-wb-hero-actions a:visible')
          item.shortcuts = await links.evaluateAll(elements => elements.map(a => [a.textContent.trim(), a.pathname]))
          await snap('home')
          const theme = page.locator('header .icon-dark,header .icon-light').first()
          await theme.click()
          await page.locator('header .icon-light').first().waitFor()
          await theme.click()
          await page.locator('header .icon-dark').first().waitFor()
          if (item.shortcuts.length) {
            step = 'shortcut'
            await links.first().click()
            await ready()
            item.shortcut = new URL(page.url()).pathname
            assert.equal(item.shortcut, item.shortcuts[0][1])
            await page.goBack({ waitUntil: 'networkidle' })
            assert.equal(page.url(), base + '/dashboard')
          }
          if (actor === 'all') {
            step = 'grid'
            await page.goto(base + '/customers', { waitUntil: 'networkidle' })
            await Promise.all(pending)
            assert.equal(grids.at(-1)?.total, 14)
            const state = async () => page.evaluate(() => {
              const list = JSON.parse(localStorage.getItem('datagrids') || '[]')
              const current = list.find(entry => new URL(entry.src).pathname.endsWith('/customers'))
              const selection = current?.applied
              return { page: selection?.pagination.page, filter: selection?.filters.columns.find(c => c.index === 'all')?.value }
            })
            step = 'search'
            const input = page.locator('input[name=search]:visible').last()
            await input.fill('grid')
            await afterGrid(() => input.press('Enter'), 1, 13)
            await page.waitForFunction(() => localStorage.getItem('datagrids')?.includes('"grid"'))
            await ready()
            assert.equal(grids.at(-1).total, 13)
            step = 'page'
            const next = page.locator('div:has(> span.icon-sort-left) + div > span.icon-sort-right:visible')
            await afterGrid(() => next.click(), 2, 13)
            await page.waitForFunction(() => localStorage.getItem('datagrids')?.includes('"page":2'))
            await ready()
            item.beforeBack = await state()
            assert.deepEqual(item.beforeBack, { page: 2, filter: ['grid'] })
            assert.equal(grids.at(-1).rows, 3)
            await snap('grid')
            step = 'back'
            await page.goto(base + '/dashboard', { waitUntil: 'networkidle' })
            await page.goBack({ waitUntil: 'networkidle' })
            assert.equal(page.url(), base + '/customers')
            await Promise.all(pending)
            item.afterBack = await state()
            assert.deepEqual(item.afterBack, item.beforeBack)
            assert.equal(grids.at(-1).page, 2)
            assert.equal(grids.at(-1).rows, 3)
            assert.deepEqual(grids.at(-1).columns, grids[0].columns)
            assert.ok(grids[0].columns.includes('email'))
            await snap('back')
          }
          item.newRequests = calls
          assert.deepEqual(calls, [])
        } catch (error) {
          console.log('step', label, actor, step, item, metrics.errors)
          await snap('failed').catch(() => {})
          throw error
        }
      })
      assert.deepEqual(stats.errors, [])
      item.browser = stats.browser
    }
  }, profile)
  assert.ok(users.all.shortcuts.length)
  return users
}

await withLab(async ([cn, intl]) => {
  const before = probe(intl).writes
  await preparePair([cn], source, manifest)
  const fixture = prepareLegacy(cn)
  record.baseline = await legacy(cn, fixture)
  const { pin } = registration(cn)
  deploy(cn, pin)
  deploy(cn, { ...pin, modules: ['admin.access'] })
  php(cn, 'schema', 'entry-fixture.php')
  assert.deepEqual(probe(intl).writes, before)
  await takeOffline(intl)
  assert.equal(php(cn, 'schema', 'grid-fixture.php').customers, 14)
  record.candidate = await inspect(cn, fixture, 'candidate', staffProfile(cn))
  save('candidate', record.candidate)
  console.log('candidate', record.candidate.all.afterBack)
  record.withdrawn = await legacy(cn, fixture)
  assert.deepEqual(record.withdrawn, record.baseline)
  record.code = previous(cn, source)
  record.original = await inspect(cn, fixture, 'original', null)
  save('original', record.original)
  assert.deepEqual(record.candidate, record.original)
  record.rollback = await legacy(cn, fixture)
  assert.deepEqual(record.rollback, record.baseline)
  save('compare', record)
  console.log('T03.1', record.code.ref, record.code.files, record.original.all.grids.length)
})
