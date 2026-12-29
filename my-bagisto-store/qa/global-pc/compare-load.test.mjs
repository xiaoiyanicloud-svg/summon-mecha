import test from 'node:test'
import assert from 'node:assert/strict'
import { distribution } from './load.mjs'
import { compareProfiles } from './compare-load.mjs'

const base = {
  host: { lab: 'only' }, server: 'loopback', pacing: { cycles: 34, rounds: 3 }, dataset: { accounts: 2 },
  failures: [], summary: { preview: { n: 102, p95: 200, failed: 0 } }
}

test('nearest rank keeps extreme and duplicate samples', () => {
  assert.deepEqual(distribution(Array.from({ length: 100 }, (_, i) => 100 - i)),
    { n: 100, p50: 50, p95: 95, p99: 99, max: 100 })
  assert.equal(distribution([0, 0, 9]).p95, 9)
  assert.throws(() => distribution([]))
  assert.throws(() => distribution([1, NaN]))
})

test('rejects dissimilar hardware, window, dataset, endpoint or sample count', () => {
  for (const key of ['server', 'host', 'pacing', 'dataset', 'summary']) {
    assert.throws(() => compareProfiles(base, { ...base, [key]: {} }))
  }
  const subset = structuredClone(base)
  subset.summary.preview.n--
  assert.throws(() => compareProfiles(base, subset))
  assert.throws(() => compareProfiles(base, { ...base, failures: ['replay'] }))
})

test('5% is a provisional alarm boundary, a new error is independent of latency', () => {
  const version = structuredClone(base)
  version.summary.preview.p95 = 210
  assert.equal(compareProfiles(base, version).preview.provisionalAlert, false)
  version.summary.preview.p95 = 210.01
  assert.equal(compareProfiles(base, version).preview.provisionalAlert, true)
  version.summary.preview.p95 = 190
  version.summary.preview.failed++
  assert.equal(compareProfiles(base, version).preview.provisionalAlert, true)
})

test('a short run or zero denominator cannot substantiate a release comparison', () => {
  for (const patch of [{ p95: 0 }, { n: 24 }]) {
    const short = structuredClone(base)
    Object.assign(short.summary.preview, patch)
    assert.equal(compareProfiles(short, short).preview.changePct, null)
  }
})
