import assert from 'node:assert/strict'
import { isDeepStrictEqual } from 'node:util'
import fs from 'node:fs'
import { join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

function contract(t) {
  assert.deepEqual(t.failures, [], '存在未通过的浏览器断言')
  const rows = { guest: t.guest, permissions: t.permissions, edited: t.edited }
  for (const role of ['ordinary', 'all']) {
    const a = t.actors[role]
    assert.ok(!a.error && a.metrics.errors.length === 0)
    // 旧 Pest 事务回滚不归还自增 ID，改用同一个路由模板比较。
    rows[role + '.links'] = a.menu.map(p => p.replace(/\/[0-9]+(?=\/|$)/g, '/:id'))
    rows[role + '.session'] = [a.cookies, a.noCsrf, a.logout, a.refused]
    // 首屏异步统计顺序会随浏览器调度改变。保留每一路径、方法、HTTP 状态和次数。
    rows[role + '.requests'] = a.network.map(r => r.join(' ')).sort()
    for (const [route, check] of Object.entries(a.checks)) {
      if (typeof check === 'number') rows[role + '.' + route] = check
      else {
        const { status, type, download, keys } = check
        rows[role + '.' + route] = [status, type, download, keys, check.bytes > 0]
      }
    }
  }
  return rows
}

export function compareAdmin(baseline, candidate) {
  const before = contract(baseline), after = contract(candidate)
  return [...new Set([...Object.keys(before), ...Object.keys(after)])].filter(k => !isDeepStrictEqual(before[k], after[k]))
}

if (resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const read = dir => JSON.parse(fs.readFileSync(join(dir, 'admin.json'), 'utf8'))
  const delta = compareAdmin(read(process.argv[2]), read(process.argv[3]))
  console.log(JSON.stringify({ delta }))
  if (delta.length) process.exitCode = 1
}
