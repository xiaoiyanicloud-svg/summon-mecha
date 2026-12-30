import assert from 'node:assert/strict'
import { compareMobile } from './compare-mobile.mjs'

// 由隔离环境驱动传入原 HTTP 对照、两个真实并发请求的回执与事务前后账目。
export function assertCoSell({ baseline, switchesOff, noPcOrders, races, cancelled, failures, review }) {
  assert.deepEqual(compareMobile(baseline, switchesOff), [])
  assert.deepEqual(compareMobile(baseline, noPcOrders), [])
  for (const tag of ['warehouse-mobile-first', 'warehouse-pc-first', 'merchant-mobile-first', 'merchant-pc-first']) {
    const run = races[tag]
    assert.equal(run.before.available, 1)
    assert.equal(run.responses.length, 2)
    assert.deepEqual(run.responses.map(x => x.origin).sort(), ['mobile', 'pc'])
    assert.equal(run.responses.filter(x => x.created).length, 1)
    assert.equal(run.after.available, 0)
    assert.equal(run.after.orders - run.before.orders, 1)
    assert.equal(run.after.receipts - run.before.receipts, 1)
    assert.equal(run.after.negative, 0)
  }
  for (const origin of ['pc', 'mobile', 'merchant', 'admin']) {
    const sample = cancelled[origin]
    assert.equal(sample.once.status, 'canceled')
    assert.equal(sample.once.reserved, sample.initial.reserved)
    assert.equal(sample.once.available, sample.initial.available)
    assert.deepEqual(sample.once, sample.replay)
  }
  for (const tag of ['changed-price', 'second-part-missing', 'different-sku', 'invalid-transaction']) {
    const sample = failures[tag]
    assert.equal(sample.created, false)
    assert.deepEqual(sample.before, sample.after)
  }
  assert.equal(review.status, 'pending_review')
  assert.equal(review.released, 0)
  assert.equal(review.notices, 1)
}
