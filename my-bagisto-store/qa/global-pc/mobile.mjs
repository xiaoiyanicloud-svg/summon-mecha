import { randomBytes } from 'node:crypto'
import { php, withHttp } from './backend.mjs'

// 仅保存类型、可空性、已脱敏头和枚举。禁止记录 Cookie 值、令牌、访客键和用户输入。
function shape(value, depth = 0) {
  if (value === null) return 'null'
  if (typeof value !== 'object') return typeof value
  if (depth > 10) throw new Error('response nesting')
  if (Array.isArray(value)) return [...new Set(value.map(item => JSON.stringify(shape(item, depth + 1))))].map(item => JSON.parse(item))
  return Object.fromEntries(Object.keys(value).sort().map(key => [key, shape(value[key], depth + 1)]))
}

export async function mobile(t, extra) {
  const results = [], failures = [], states = {}
  const guest = randomBytes(16).toString('hex'), other = randomBytes(16).toString('hex')
  const password = 'Qa9!' + randomBytes(12).toString('hex')
  const { product, guestOrder } = php(t, 'app', 'fixtures.php', ['fixtures'], { password, guest }).values
  const capture = name => (states[name] = php(t, 'app', 'fixtures.php', ['counts']).values)
  function expect(ok, label) {
    if (!ok) failures.push(label)
  }
  const guestHeaders = { 'X-Guest-Key': guest }
  const order = {
    product_id: product, type: 'buy', qty: 1, name: '合成甲', phone: '10000000001',
    city: '合成城市', address: '隔离样本地址', submission_key: 'qa-intent-baseline-01'
  }
  await withHttp(t, async origin => {
    async function request(id, path, expected, body, headers = {}) {
      const method = body === undefined ? 'GET' : 'POST'
      const response = await fetch(origin + '/api/' + path, {
        method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...headers },
        body: body === undefined ? undefined : JSON.stringify(body), redirect: 'manual', signal: AbortSignal.timeout(15000)
      })
      const text = await response.text()
      let json = {}, fields
      const type = response.headers.get('content-type') || ''
      if (type.includes('application/json')) {
        try { json = JSON.parse(text); fields = shape(json) } catch { failures.push(id + '_json') }
      } else if (type.includes('text/event-stream')) {
        fields = text.split(/\r?\n\r?\n/).filter(Boolean).map(frame => ({
          event: /^event: ([a-z_]+)/m.exec(frame)?.[1], data: shape(JSON.parse(/^data: (.+)$/m.exec(frame)?.[1]))
        }))
      }
      const code = json?.code || json?.error?.code
      const entry = {
        id, method, path, requestHeaders: Object.keys(headers), status: response.status, type,
        cookies: response.headers.getSetCookie().map(line => line.split(';').map(x => x.trim()).filter((x, i) =>
          !i || /^(path=|domain=|samesite=|secure$|httponly$)/i.test(x)).map((x, i) => i ? x : x.split('=')[0])),
        code: /^[A-Z0-9_]{2,64}$/.test(String(code || '')) ? code : undefined, fields
      }
      results.push(entry)
      expect([expected].flat().includes(response.status) && !!fields, id + '_' + response.status)
      if (response.status >= 500 && ![expected].flat().includes(response.status)) console.log('unexpected', id, response.status, code || 'server')
      return json
    }
    const get = (id, path, status = 200, headers = guestHeaders) => request(id, path, status, undefined, headers)
    const post = (id, path, status, data, headers = guestHeaders) => request(id, path, status, data, headers)
    const initial = capture('initial')
    await get('category', 'categories')
    await get('catalog', 'tob-catalog')
    await get('products', 'products')
    await get('detail', 'products/' + product)
    await get('emptySearch', 'products?name=qa-unavailable-case')
    await get('skillCatalog', 'skill-catalog/categories')
    await get('parts', 'accessory-catalog/filters')
    const emptyParts = await get('missingParts', 'accessory-catalog/search', 503)
    expect((emptyParts.code || emptyParts.error?.code) === 'ACCESSORY_UNAVAILABLE', 'empty_accessory_directory')
    await get('scenes', 'scenes')
    const guard = await post('sceneGuard', 'scene-requests', 401, {})
    expect(guard.code === 'SCENE_ACCESS_REQUIRED', 'scene_identity')
    const closed = await post('sceneDisabled', 'scene-requests', 503, {}, { 'X-Scene-Access': randomBytes(32).toString('hex') })
    expect(closed.code === 'SCENE_WRITES_DISABLED', 'scene_switch')
    await post('noQuote', 'tob-order', 409, { type: 'plan' })
    await post('customPreview', 'tob-order/preview', 422, { type: 'custom' })
    const preview = await post('guestPreview', 'tob-order/preview', 200, order)
    expect(preview.data?.grand_total === 125, 'preview_amount')
    await post('badPreview', 'tob-order/preview', 422, { ...order, qty: 0 })
    await post('guestSubmit', 'tob-order', 401, order)
    const { submission_key, ...plain } = order
    await post('guestPlain', 'tob-order', 401, plain)
    await post('guestSkill', 'tob-order', 401, { ...plain, type: 'skill' })
    await get('paymentConfig', 'payment/config')
    await post('guestPayment', 'payment/orders/' + guestOrder, 401, {})
    const history = 'guest-orders?id=' + guestOrder
    for (const [id, headers, count] of [
      ['knownGuest', guestHeaders, 1], ['missingGuest', {}, 0],
      ['foreignGuest', { 'X-Guest-Key': other }, 0], ['wrongScene', { 'X-Scene-Access': guest }, 0]
    ]) {
      const entry = await get(id, history, 200, headers)
      expect((entry.total ?? entry.data?.total) === count, id + '_scope')
    }
    const guestAfter = capture('guest')
    expect(JSON.stringify(initial) === JSON.stringify(guestAfter), 'guest_side_effects')
    const application = { coop_type: 'manufacturer', org_name: '合成主体', contact_name: '测试甲',
      contact_phone: '10000000001', coop_direction: '合成咨询', meta: { robot_models: 'QA-BASE-501' } }
    await post('coopReject', 'cooperations', 422, { ...application, contact_phone: 'invalid' })
    await post('coopAccept', 'cooperations', 201, application)
    await get('coopOwner', 'cooperations')
    await post('aiEmpty', 'summon-ai', 422, {})
    await post('aiOffline', 'summon-ai', 200, { q: '合成测试机型' })
    await post('streamOffline', 'summon-stream', 200, { q: '合成测试机型' })
    await post('syncGuest', 'ai/conversations/sync', 401, {})
    await post('wechatOff', 'customer/wechat-login', 503, { code: 'synthetic-login' })
    const credentials = { email: 'case01@example.invalid', password }
    await post('loginWrong', 'customer/login', 403, { ...credentials, password: 'wrong-qa-value' })
    const first = await post('login', 'customer/login', 200, credentials)
    const second = await post('loginSecond', 'customer/login', 200, credentials)
    const token = first.data?.token, backup = second.data?.token
    expect(token && backup && token !== backup, 'separate_tokens')

    if (token && backup) {
      const customer = { ...guestHeaders, Authorization: 'Bearer ' + token }
      const sibling = { ...guestHeaders, Authorization: 'Bearer ' + backup }
      await get('profile', 'customer/profile', 200, customer)
      await get('devices', 'devices', 200, customer)
      await get('skills', 'skills/mine', 200, customer)
      await get('ordersBefore', 'customer/orders', 200, customer)
      await post('customerPreview', 'tob-order/preview', 200, order, customer)
      await post('priceMismatch', 'tob-order', 409, { ...order, price: 1 }, customer)
      const created = await post('customerOrder', 'tob-order', 200, order, customer)
      const replay = await post('orderReplay', 'tob-order', 200, order, customer)
      expect(created.order_id > 0 && created.order_id === replay.order_id, 'one_receipt')
      await post('orderConflict', 'tob-order', 409, { ...order, qty: 2 }, customer)
      await get('ordersAfter', 'customer/orders', 200, customer)
      if (created.order_id) {
        await get('detailAfter', 'customer/orders/' + created.order_id, 200, customer)
        const hidden = await get('guestCannotReadNew', 'guest-orders?id=' + created.order_id)
        expect((hidden.total ?? hidden.data?.total) === 0, 'customer_order_scope')
        const payment = await post('payStart', 'payment/orders/' + created.order_id, 200, {}, customer)
        expect(payment.data?.params?.mock === true, 'mock_only')
        const values = payment.data
        if (values?.params?.mock === true && values?.out_trade_no) {
          const callback = { out_trade_no: values.out_trade_no, mock_paid: 1, amount: 125 }
          await post('callback', 'callback/payment', 200, callback, {})
          await post('callbackReplay', 'callback/payment', 200, callback, {})
        }
      }
      const after = capture('paid')
      expect(after.orders === initial.orders + 1 && after.order_submissions === 1, 'order_count')
      expect(after.payment_transaction === 1, 'payment_count')
      expect(after.stock === initial.stock && after.reserved === initial.reserved + 1
        && after.stock - after.reserved === initial.stock - initial.reserved - 1, 'stock_once')
      const remaining = await post('afterReservation', 'tob-order/preview', 200, order, customer)
      after.previewStock = remaining.data?.lines[0]?.available_stock
      expect(after.deploy_task === 0 && after.skill_entitlements === 0 && after.device_binding === 0, 'no_device_effects')
      expect(after.cooperation_applications === 1, 'cooperation_count')
      await post('logout', 'customer/logout', 200, {}, customer)
      await get('expired', 'customer/profile', 401, customer)
      await get('siblingRemains', 'customer/profile', 200, sibling)
      await post('secondLogout', 'customer/logout', 200, {}, sibling)
    }
    await post('otherCancel', 'guest-orders/' + guestOrder + '/cancel', 200, {}, { 'X-Guest-Key': other })
    expect(capture('beforeCancel').statuses[0] === 'pending', 'cancel_owner')
    await post('guestCancel', 'guest-orders/' + guestOrder + '/cancel', 200, {})
    expect(capture('closed').statuses[0] === 'canceled', 'guest_cancel')
    if (extra) await extra({ origin, credentials, product, guest, guestOrder })
  })
  console.log('HTTP', results.length, 'states', states.paid, 'failures', failures)
  return { results, states, failures }
}
