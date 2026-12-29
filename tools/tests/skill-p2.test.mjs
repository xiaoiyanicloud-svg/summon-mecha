import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import vm from 'node:vm'

const script = fs.readFileSync(new URL('../../pages/mine/skills.vue', import.meta.url), 'utf8')
  .split('<script>')[1].split('</script>')[0].replace(/^import .*$/gm, '').replace('export default', 'globalThis.page =')

function fixture(rows) {
  const requests = []
  const context = {
    NavBar: {}, StateView: {}, SmIcon: {},
    skillApi: {
      mine: async () => ({ data: rows }),
      acceptSkill: async (id, data) => { requests.push({ id, ...data }) }
    },
    deviceApi: { list: async () => ({ data: [] }) },
    uni: { showToast() {} }
  }
  vm.runInNewContext(script, context)
  const page = { ...context.page.data(), ...context.page.methods, loadAssets(id) { requests.push(id) } }
  return { page, requests }
}

test('待核销授权已有设备也不加载交付物，不显示已安装或打开验收', async () => {
  const { page, requests } = fixture([{ id: 1, status: 'active', device_id: 5, usable: false, payment_pending: true }])
  await page.refresh()
  assert.equal(page.statusLabel(page.skills[0]), '待核销')
  assert.equal(page.skills[0].canReport, false)
  assert.equal(requests.length, 0)
})

test('整改重验必须逐项给出证据，携带原记录条数，拒收后关闭提交', async () => {
  const row = { id: 10, usable: true, acceptance: { status: 'rectify', criteria: ['安装', '演示'], reports: [{}] } }
  const { page, requests } = fixture([row])
  await page.refresh()
  const s = page.skills[0]
  assert.equal(s.canReport, true)
  page.setResult(s, 0, { detail: { value: '0' } })
  s.answers[0].evidence = 'A1'
  await page.submitAcceptance(s)
  assert.equal(requests.length, 0)
  page.setResult(s, 1, { detail: { value: '2' } })
  s.answers[1].evidence = 'A2'
  row.acceptance.status = 'reject'
  await page.submitAcceptance(s)
  assert.deepEqual(JSON.parse(JSON.stringify(requests)), [
    { id: 10, revision: 1, items: [{result: 'pass', evidence: 'A1'}, {result: 'reject', evidence: 'A2'}] }
  ])
  assert.equal(page.skills[0].canReport, false)
})
