import test from 'node:test'
import assert from 'node:assert/strict'
import vm from 'node:vm'
import { readFile } from 'node:fs/promises'

async function mount(path, injected) {
  const source = await readFile(new URL('../../pages/' + path + '.vue', import.meta.url), 'utf8')
  const script = source.match(/<script>([\s\S]*?)<\/script>/)[1]
  const ctx = vm.createContext({
    NavBar: {}, StateView: {}, SmIcon: {}, AuthModal: {}, FEATURES: {}, TOKEN_KEY: 'token', CUSTOMER_KEY: 'customer',
    BASE_URL: 'http://127.0.0.1:8000',
    normalizeCatalogImageUrl: (u) => u || '', isRealProductImage: (u) => !!u,
    setTimeout: cb => cb(), clearTimeout: () => {}, ...injected,
  })
  vm.runInContext(script.replace(/^[ \t]*import\b[\s\S]*?from\s+['"][^'"]+['"];?/gm, '')
    .replace('export default', 'globalThis.component ='), ctx)
  const page = ctx.component.data()
  for (const [key, fn] of Object.entries(ctx.component.methods)) page[key] = fn.bind(page)
  for (const [key, fn] of Object.entries(ctx.component.computed || {})) Object.defineProperty(page, key, {get: fn.bind(page)})
  return page
}

async function loadPaymentHelper(injected) {
  const source = await readFile(new URL('../../utils/payment.js', import.meta.url), 'utf8')
  const stripped = source
    .replace(/^[ \t]*import\b[\s\S]*?from\s+['"][^'"]+['"];?/gm, '')
    .replace(/export\s+async\s+function\s+/g, 'globalThis.')
    .replace(/export\s+function\s+/g, 'globalThis.')
    .replace(/globalThis\.initiateOrderPayment/g, 'globalThis.initiateOrderPayment = async function')
    .replace(/globalThis\.hasConfiguredCorporateAccount/g, 'globalThis.hasConfiguredCorporateAccount = function')
  const ctx = vm.createContext({
    FEATURES: { enableMockPay: false },
    wxLoginCode: async () => '',
    ...injected,
  })
  vm.runInContext(stripped, ctx)
  return ctx
}

test('断网重试复用提交号，变价后暂停并要求重确认，双击只有一次提交，成功后跳转结果页', async () => {
  const storage = new Map([['token', 'tok-1']]), sent = [], notices = [], redirects = []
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
        return {success: true, order_id: 11, increment_id: 'SO11', grand_total: 88}
      },
    },
    uni: {
      showLoading() {}, hideLoading() {}, showToast() {}, showModal: value => notices.push(value),
      getStorageSync: slot => storage.get(slot), setStorageSync: (slot, id) => storage.set(slot, id),
      removeStorageSync: slot => storage.delete(slot),
      redirectTo: opt => redirects.push(opt.url),
      switchTab: () => { tabs++ },
    },
  })
  page.product = { id: 7, type: 'buy', price: '1', name: '测试机器人' }
  page.form = { name: '测试', phone: '13800000000', city: '上海', address: '测试地址' }
  page.syncAddressToMine = () => {}
  await Promise.all([page.submitOrder(), page.submitOrder()])
  assert.equal(sent.length, 1)
  await page.submitOrder()
  assert.equal(sent[1].submission_key, sent[0].submission_key)
  assert.equal(page.productTotal, 88)
  assert.equal(notices.length, 1)
  assert.equal(redirects.length, 0)
  await page.submitOrder()
  assert.notEqual(sent[2].submission_key, sent[1].submission_key)
  assert.equal(sent[2].price, 88)
  assert.equal(redirects[0], '/pages/order/result?id=11')
  assert.equal(storage.get('lastOrderResult').order_id, 11)
  assert.equal(storage.get('orderStatus'), 'pending')
  assert.equal(tabs, 0)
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

test('未登录禁止提交订单，在当前页弹出 AuthModal 且不调用建单接口', async () => {
  const storage = new Map()
  let createCalls = 0
  let modalCalls = 0
  const page = await mount('order/checkout', {
    tobOrderApi: { create: async () => { createCalls++; return { success: true, order_id: 1 } } },
    uni: {
      showLoading() {}, hideLoading() {}, showToast() {}, showModal() { modalCalls++ },
      getStorageSync: slot => storage.get(slot), setStorageSync: (k, v) => storage.set(k, v),
      removeStorageSync: k => storage.delete(k), switchTab() {},
    },
  })
  page.product = { id: 7, type: 'buy', price: '100', name: 'G1 机器人' }
  page.form = { name: '测试', phone: '13800000000', city: '深圳', address: '南山区' }
  page.checkoutUrlForReturn = '/pages/order/checkout?productId=7&type=buy'
  await page.submitOrder()
  assert.equal(createCalls, 0)
  assert.equal(modalCalls, 0)
  assert.equal(page.showAuthModal, true)
})

test('商品详情页未登录下单原地弹出 AuthModal，登录后直跳结算页；关键遮罩 z-index 严格受控', async () => {
  const navCalls = []
  const robotSource = await readFile(new URL('../../pages/robot/index.vue', import.meta.url), 'utf8')
  const authSource = await readFile(new URL('../../components/AuthModal.vue', import.meta.url), 'utf8')
  const fanganSource = await readFile(new URL('../../pages/robot/fangan.vue', import.meta.url), 'utf8')
  const jinengSource = await readFile(new URL('../../pages/home/jineng.vue', import.meta.url), 'utf8')
  const checkoutSource = await readFile(new URL('../../pages/order/checkout.vue', import.meta.url), 'utf8')

  const authStyle = (authSource.match(/<style[\s\S]*?<\/style>/g) || []).join('\n')
  const authZ = Number((authStyle.match(/\.auth-mask[\s\S]*?z-index:\s*(\d+)/) || [])[1])
  assert.ok(authZ > 650 && authZ < 999, `AuthModal z-index(${authZ}) 必须高于详情/规格弹层(650)且低于 toast/modal(999)`)
  for (const [name, src] of [['robot/index', robotSource], ['robot/fangan', fanganSource], ['home/jineng', jinengSource], ['order/checkout', checkoutSource]]) {
    const css = (src.match(/<style[\s\S]*?<\/style>/g) || []).join('\n')
    for (const m of css.matchAll(/z-index:\s*(\d+)/g)) {
      assert.ok(Number(m[1]) < authZ, `${name} 中存在 z-index: ${m[1]} >= AuthModal(${authZ})，会遮挡登录框或系统提示`)
    }
  }

  const robotScript = robotSource.match(/<script>([\s\S]*?)<\/script>/)[1]
  const ctx = vm.createContext({
    Jineng: {}, Peijian: {}, SearchInput: {}, StateView: {}, SmIcon: {}, AuthModal: {},
    BASE_URL: 'http://127.0.0.1:8000', TOKEN_KEY: 'token',
    isLoggedIn: () => false,
    normalizeProductPricing: () => ({ price: '100', originalPrice: '' }),
    pickBaseImage: () => '', pickGalleryImages: () => [], catalogFallbackImage: () => '',
    sceneProducts: [], categoryMap: {}, loadBackendScenes: async () => [],
    uni: {
      navigateTo: opt => navCalls.push(opt.url),
      switchTab() {}, showToast() {}, showModal() { throw new Error('不应再弹被遮挡的 uni.showModal') },
      getStorageSync: () => '', setStorageSync() {}, removeStorageSync() {}, getImageInfo() {},
    },
  })
  vm.runInContext(robotScript.replace(/^[ \t]*import\b[\s\S]*?from\s+['"][^'"]+['"];?/gm, '').replace('export default', 'globalThis.component ='), ctx)
  const page = ctx.component.data()
  for (const [key, fn] of Object.entries(ctx.component.methods)) page[key] = fn.bind(page)
  page.refreshWishlist = () => {}
  page.goCheckout({ id: 511, bagistoId: 511, name: 'H2 机器人', price: '8999' }, 'rent', { qty: 1, rentDays: 1, rentPeriod: '1天' })
  assert.equal(page.showAuthModal, true)
  assert.equal(navCalls.length, 0)
  assert.match(page.pendingAuthCheckoutUrl, /^\/pages\/order\/checkout\?productId=511/)
  page.onAuthSuccess()
  assert.equal(page.showAuthModal, false)
  assert.equal(navCalls.length, 1)
  assert.match(navCalls[0], /^\/pages\/order\/checkout\?productId=511/)
})

test('跨商品 submission_key 严格隔离，切换商品不会复用上一商品提交号', async () => {
  const storage = new Map([['token', 'tok-1']]), sent = []
  let serial = 0
  const page = await mount('order/checkout', {
    sceneAccountScope: () => 'customer:1',
    sceneCommandKey: () => 'order-iso-' + ++serial,
    tobOrderApi: {
      create: async payload => {
        sent.push(payload)
        throw new Error('network timeout')
      },
    },
    uni: {
      showLoading() {}, hideLoading() {}, showToast() {}, showModal() {},
      getStorageSync: slot => storage.get(slot), setStorageSync: (k, v) => storage.set(k, v),
      removeStorageSync: k => storage.delete(k), switchTab() {}, redirectTo() {},
    },
  })
  page.form = { name: '测试', phone: '13800000000', city: '上海', address: '测试地址' }
  page.product = { id: 7, type: 'buy', price: '100', skuId: 1, planId: null }
  await page.submitOrder()
  page.product = { id: 8, type: 'buy', price: '200', skuId: 2, planId: null }
  await page.submitOrder()
  assert.equal(sent.length, 2)
  assert.notEqual(sent[0].submission_key, sent[1].submission_key)
})

test('服务端权威核价 tobOrderApi.preview 同步优惠与实付金额', async () => {
  const page = await mount('order/checkout', {
    tobOrderApi: {
      preview: async () => ({
        success: true,
        data: {
          sub_total: 1000,
          discount_amount: 150,
          grand_total: 850,
          deposit_yuan: '500.00',
          coupon_valid: true,
          coupon_message: '优惠码可用',
          wechat_pay_enabled: true,
          corporate_pay_enabled: true,
          lines: [{ unit_price: 1000 }],
        },
      }),
    },
    uni: { getStorageSync: () => '', setStorageSync() {}, removeStorageSync() {}, showToast() {} },
  })
  page.product = { id: 9, type: 'skill', price: '1000', name: '迎宾技能' }
  page.couponCode = 'SAVE150'
  await page.fetchPreview()
  assert.equal(page.displaySubTotal, 1000)
  assert.equal(page.displayDiscountAmount, 150)
  assert.equal(page.payableTotal, 850)
  assert.equal(page.displayDepositYuan, 500)
  assert.equal(page.couponAppliedValid, true)
  assert.match(page.paymentCapabilityText, /微信支付/)
})

test('utils/payment.js 真实微信支付 JSAPI 调起 requestPayment，mock 在生产下诚实降级对公', async () => {
  let reqPayArgs = null
  let mockCallbackCalled = false
  const helper = await loadPaymentHelper({
    paymentApi: {
      create: async (orderId) => {
        if (orderId === 101) {
          return {
            data: {
              out_trade_no: 'WX101',
              params: {
                timeStamp: '1700000000',
                nonceStr: 'abc',
                package: 'prepay_id=wx123',
                signType: 'RSA',
                paySign: 'sig-base64',
              },
            },
          }
        }
        return { data: { out_trade_no: 'MK102', amount: 88, params: { mock: true } } }
      },
      mockCallback: async () => { mockCallbackCalled = true },
    },
    uni: {
      requestPayment: (opts) => {
        reqPayArgs = opts
        opts.success()
      },
    },
  })

  const paid = await helper.initiateOrderPayment(101, { features: { enableMockPay: false } })
  assert.equal(paid.status, 'paid')
  assert.equal(reqPayArgs.provider, 'wxpay')
  assert.equal(reqPayArgs.package, 'prepay_id=wx123')

  const offline = await helper.initiateOrderPayment(102, { features: { enableMockPay: false } })
  assert.equal(offline.status, 'offline')
  assert.equal(mockCallbackCalled, false)
})
