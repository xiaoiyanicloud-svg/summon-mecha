import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { once } from 'node:events'
import { setTimeout as delay } from 'node:timers/promises'
import { here } from './lab.mjs'
import { php, withHttp } from './backend.mjs'
import { marketRegistration } from './entry.mjs'
import { regionalRuntime } from './regional.mjs'

// 同一库存用旧手机 API 的实际写事务等待 PC 侧行锁，不以缓存键相同替代数据库观察。
export async function stockLock(t, customer) {
  assert.equal(t.region, 'cn')
  const count = () => php(t, 'app', 'fixtures.php').values
  const before = count()
  const record = marketRegistration(t)
  const { args, options } = regionalRuntime(t, {
    ...record.pin, role: 'worker', user: t.accounts.stock.name
  }, 'worker', 'stock')
  return withHttp(t, async origin => {
    const post = (route, body, headers = {}) => fetch(origin + '/api/' + route, {
      method: 'POST', redirect: 'error', signal: AbortSignal.timeout(30000),
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Guest-Key': customer.guest, ...headers },
      body: JSON.stringify(body)
    })
    const login = await post('customer/login', { email: 'case01@example.invalid', password: customer.password })
    assert.equal(login.status, 200)
    const auth = (await login.json()).data?.token
    assert.ok(auth)
    const marker = path.join(t.resources.root, 'monitor', 'lock-acquired')
    assert.ok(!fs.existsSync(marker))
    const pc = spawn('php', [...args, path.join(here, 'resources.php'), 'inventory'], options)
    const done = once(pc, 'close')
    let raw = ''
    pc.stdout.on('data', data => { raw += data })
    pc.stderr.resume()
    pc.stdin.end(JSON.stringify({ product: customer.product }))
    try {
      for (let i = 0; i < 200 && pc.exitCode === null && !fs.existsSync(marker); i++) await delay(50)
      if (!fs.existsSync(marker)) throw new Error('PC lock unavailable ' + raw.slice(0, 250))
      const start = performance.now()
      const response = await post('tob-order', {
        product_id: customer.product, type: 'buy', qty: 1, name: '合成甲', phone: '10000000001',
        city: '合成城市', address: '隔离样本地址', submission_key: 'qa-lock-01-baseline'
      }, { Authorization: 'Bearer ' + auth })
      await response.arrayBuffer()
      const ms = Math.round(performance.now() - start)
      const [exit] = await done
      if (exit !== 0) throw new Error('Order status ' + response.status + ', PC ' + raw.slice(0, 360))
      const evidence = JSON.parse(raw)
      assert.ok(evidence.ok && evidence.waiters >= 1 && evidence.qty === 8)
      assert.equal(response.status, 200)
      const after = count()
      assert.equal(after.orders, before.orders + 1)
      assert.equal(after.reserved, before.reserved + 1)
      assert.equal(after.order_submissions, before.order_submissions + 1)
      assert.equal(after.payment_transaction, before.payment_transaction)
      return { waiters: evidence.waiters, oldApi: response.status, ms, orders: after.orders - before.orders,
        reserved: after.reserved - before.reserved, paymentDelta: 0, pcExit: exit }
    } finally {
      if (pc.exitCode === null && !pc.signalCode) pc.kill()
      await done
    }
  })
}
