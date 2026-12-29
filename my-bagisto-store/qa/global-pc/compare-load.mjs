import assert from 'node:assert/strict'
import fs from 'node:fs'
import { join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { isDeepStrictEqual } from 'node:util'
import { summarize } from './load.mjs'

export function readProfile(dir) {
  const read = name => JSON.parse(fs.readFileSync(join(dir, name + '.json')))
  const summary = read('profile')
  const raw = [], advisor = []
  let elapsed = 0, advisorTime = 0
  const { rounds, cycles, intervalMs } = summary.pacing
  assert.ok(rounds >= 3 && cycles >= 1 && intervalMs > 0)
  for (let i = 1; i <= rounds; i++) {
    const row = read('window-' + i)
    assert.equal(row.lag.length, cycles)
    assert.equal(row.target, cycles * intervalMs)
    assert.deepEqual(summarize(row.samples, row.durationMs), row.summary)
    assert.ok(row.samples.length === cycles * 6)
    elapsed += row.durationMs
    raw.push(...row.samples)
    if (row.advisor) {
      assert.deepEqual(summarize(row.advisor.samples, row.advisor.durationMs), row.advisor.summary)
      advisor.push(...row.advisor.samples)
      advisorTime += row.advisor.durationMs
    }
  }
  const overall = { ...summarize(raw, elapsed), ...summarize(advisor, advisorTime) }
  assert.deepEqual(overall, summary.summary)
  return summary
}

export function compareProfiles(baseline, candidate) {
  for (const key of ['server', 'host', 'pacing', 'dataset']) {
    assert.ok(isDeepStrictEqual(baseline[key], candidate[key]), '环境、负载或样本不一致 ' + key)
  }
  assert.deepEqual(baseline.failures, [])
  assert.deepEqual(candidate.failures, [])
  assert.deepEqual(Object.keys(baseline.summary).sort(), Object.keys(candidate.summary).sort())
  const result = {}
  for (const [key, before] of Object.entries(baseline.summary)) {
    const after = candidate.summary[key]
    assert.equal(before.n, after.n)
    const change = before.n >= 100 && before.p95 > 0 ? 100 * (after.p95 - before.p95) / before.p95 : null
    result[key] = { before: before.p95, after: after.p95, failureDelta: after.failed - before.failed,
      changePct: change === null ? null : Math.round(change * 1000) / 1000,
      provisionalAlert: after.failed > before.failed || (change !== null && change > 5) }
  }
  return result
}

if (resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const before = readProfile(process.argv[2])
  if (!process.argv[3]) console.log('verified', Object.keys(before.summary).length)
  else {
    const result = compareProfiles(before, readProfile(process.argv[3]))
    console.log(JSON.stringify(result))
    if (Object.values(result).some(r => r.provisionalAlert)) process.exitCode = 1
  }
}
