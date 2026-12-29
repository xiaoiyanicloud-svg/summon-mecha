import test from 'node:test'
import assert from 'node:assert/strict'
import vm from 'node:vm'
import { readFile } from 'node:fs/promises'

async function mount(path, injected) {
  const source = await readFile(new URL('../../pages/' + path + '.vue', import.meta.url), 'utf8')
  const script = source.match(/<script>([\s\S]*?)<\/script>/)[1]
  const ctx = vm.createContext({
    NavBar: {}, StateView: {}, SmIcon: {}, FEATURES: {}, TOKEN_KEY: 'token',
    setTimeout: cb => cb(), ...injected,
  })
  vm.runInContext(script.replace(/^[ \t]*import\b[\s\S]*?from\s+['"][^'"]+['"];?/gm, '')
    .replace('export default', 'globalThis.component ='), ctx)
  const page = ctx.component.data()
  for (const [key, fn] of Object.entries(ctx.component.methods)) page[key] = fn.bind(page)
  for (const [key, fn] of Object.entries(ctx.component.computed || {})) Object.defineProperty(page, key, {get: fn.bind(page)})
  return page
}

test('断网重试复用提交号，变价后暂停并要求重确认，双击只有一次提交', async () => {
  const storage = new Map(), sent = [], notices = []
  let serial = 0, tabs = 0
  const page = await mount('order/checkout', {
    sceneAccountScope: () => 'customer:1',
    sceneCommandKey: () => 'order-test-key-' + ++serial,
    tobOrderApi: {
      create: async payload => {
        sent.push(payload)
        if (sent.length === 1) throw new Error('timeout')
        if (sent.length === 2) throw { code: 'PRICE_CHANGED', statusCode: 409, message: '变价',
          data: { product_id: 7, unit_price: 88 } }
        return {success: true, order_id: 11}
      },
    },
    uni: {
      showLoading() {}, hideLoading() {}, showToast() {}, showModal: value => notices.push(value),
      getStorageSync: slot => storage.get(slot), setStorageSync: (slot, id) => storage.set(slot, id),
      removeStorageSync: slot => storage.delete(slot), switchTab: () => { tabs++ },
    },
  })
  page.product = { id: 7, type: 'buy', price: '1' }
  page.form = { name: '测试', phone: '13800000000', city: '上海', address: '测试地址' }
  page.syncAddressToMine = () => {}
  await Promise.all([page.submitOrder(), page.submitOrder()])
  assert.equal(sent.length, 1)
  await page.submitOrder()
  assert.equal(sent[1].submission_key, sent[0].submission_key)
  assert.equal(page.productTotal, 88)
  assert.equal(notices.length, 1)
  assert.equal(tabs, 0)
  await page.submitOrder()
  assert.notEqual(sent[2].submission_key, sent[1].submission_key)
  assert.equal(sent[2].price, 88)
  assert.equal(storage.size, 0)
  assert.equal(tabs, 1)
})

test('多行售后不默认第一件，登录和游客列表中同一订单去重，传递行号和数量', async () => {
  const orders = async () => ({data: [{id: 9, status: 'completed', items: [
    {id: 101, name: '商品甲', qty_ordered: 1}, {id: 102, name: '商品乙', qty_ordered: 3},
  ]}]})
  let payload
  const page = await mount('mine/after-sales', {
    skillApi: { applyAfterSale: async data => { payload = data; return {message: 'ok'} } },
    orderApi: { getOrders: orders, getGuestOrders: orders }, uni: { showToast() {} },
  })
  page.refresh = async () => {}
  await page.openOrderApply(9)
  assert.equal(page.eligibleOrders.length, 2)
  assert.equal(page.orderModal.order_id, '')
  page.onPickOrder({detail: {value: 1}})
  assert.match(page.pickedOrderLabel, /商品乙/)
  Object.assign(page.orderModal, {qty: 2, detail: '测试部分售后'})
  await page.submitOrderAfterSale()
  assert.equal(payload.order_id, 9)
  assert.equal(payload.order_item_id, 102)
  assert.equal(payload.qty, 2)
})

test('线下付款直接提示对公，复核中禁止重复支付', async () => {
  const modals = []
  const page = await mount('order/order-detail', {uni: {showModal: v => modals.push(v.content)}})
  page.order = {id: 1, orderNo: '001', paymentMode: 'offline', actualAmount: '88'}
  await page.payOrder()
  assert.match(modals[0], /对公账户/)
  page.order.paymentReviewing = true
  await page.payOrder()
  assert.match(modals[1], /切勿重复付款/)
})
