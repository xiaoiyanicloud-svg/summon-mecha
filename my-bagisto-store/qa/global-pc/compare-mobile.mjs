import assert from 'node:assert/strict'
import { isDeepStrictEqual } from 'node:util'
import fs from 'node:fs'
import { join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

export function compareMobile(before, after) {
  assert.ok(before.results.length > 0 && before.failures.length === 0 && after.failures.length === 0)
  const byId = sample => {
    const map = new Map(sample.results.map(row => [row.id, row]))
    assert.ok(map.size === sample.results.length && !map.has(undefined), '重复或缺少样本标识')
    return map
  }
  const old = byId(before), current = byId(after)
  const delta = []
  const compare = (key, a, b) => {
    if (!isDeepStrictEqual(a, b)) delta.push(key)
  }
  compare('sequence', [...old.keys()], [...current.keys()])
  for (const [id, row] of old) {
    const candidate = current.get(id)
    if (!candidate) {
      delta.push(id)
      continue
    }
    for (const field of new Set([...Object.keys(row), ...Object.keys(candidate)])) {
      compare(id + '.' + field, row[field], candidate[field])
    }
  }
  compare('states', before.states, after.states)
  return delta
}

if (resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [original, candidate] = process.argv.slice(2)
  const read = folder => JSON.parse(fs.readFileSync(join(folder, 'http.json'), 'utf8'))
  const before = read(original), after = read(candidate)
  const delta = compareMobile(before, after)
  console.log(JSON.stringify({ expected: before.results.length, observed: after.results.length, delta }))
  if (delta.length) process.exitCode = 1
}
