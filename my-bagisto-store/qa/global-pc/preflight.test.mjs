import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { existsSync, unlinkSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { assertPair, cleanEnv, here, phpEnv, probe, withLab } from './lab.mjs'

const report = { refused: [], verified: [] }
const direct = spawnSync('php', [join(here, 'preflight.php')], { env: cleanEnv(), encoding: 'utf8', windowsHide: true })
assert.equal(direct.status, 2)
assert.deepEqual(JSON.parse(direct.stdout), { ok: false, code: 'APP_ENV' })
report.refused.push('unmanaged')
let root
await withLab(async pair => {
  const [cn, intl] = pair
  root = cn.root
  const before = pair.map(t => probe(t).writes)
  for (const field of ['uuid', 'port', 'dir', 'storage', 'app', 'pid', 'serverId']) {
    assert.throws(() => assertPair([cn, { ...intl, [field]: cn[field] }]), new RegExp('DUPLICATE_' + field))
    report.refused.push('duplicate_' + field)
  }
  for (const t of pair) {
    const env = phpEnv(t)
    const fail = (name, code, changes = {}) => {
      const result = probe(t, { ...env, ...changes })
      assert.deepEqual(result, { ok: false, code })
      report.refused.push(t.region + '/' + name)
    }
    fail('production', 'APP_ENV', { APP_ENV: 'production' })
    fail('driver', 'DATABASE', { DB_CONNECTION: 'sqlite' })
    fail('legacy_scene', 'DATABASE', { DB_DATABASE: 'summon_mecha_scenes_test' })
    fail('root_db', 'DATABASE', { DB_DATABASE: 'root' })
    fail('admin', 'ACCOUNT', { DB_USERNAME: 'root' })
    fail('unknown', 'REGION', { PC_QA_REGION: '' })
    fail('foreign', 'REGION', { PC_QA_REGION: t === cn ? 'intl' : 'cn' })
    fail('host', 'ENDPOINT', { DB_HOST: 'example.invalid' })
    fail('port', 'ENDPOINT', { DB_PORT: '3306' })
    fail('url', 'OVERRIDE', { DB_URL: 'mysql://example.invalid' })
    fail('socket', 'OVERRIDE', { DB_SOCKET: 'local' })
    fail('cache_path', 'CONFIG_CACHE', { APP_CONFIG_CACHE: join(t.root, 'old.php') })
    writeFileSync(env.APP_CONFIG_CACHE, '<?php throw new Exception("Must not execute");', { flag: 'wx' })
    try { fail('cache_file', 'CONFIG_CACHE') } finally { unlinkSync(env.APP_CONFIG_CACHE) }
    const oldEnv = join(t.app, '.env.testing')
    writeFileSync(oldEnv, 'DB_DATABASE=untrusted', { flag: 'wx' })
    try { fail('env_file', 'ENV_FILE') } finally { unlinkSync(oldEnv) }
    const expected = JSON.parse(env.PC_QA_TARGET)
    for (const [key, code, value] of [['uuid', 'DISK_ID', '00000000-0000-0000-0000-000000000000'], ['pid', 'PROCESS_ID', 0]]) {
      fail(key, code, { PC_QA_TARGET: JSON.stringify({ ...expected, [key]: value }) })
    }
    for (const [fault, code] of [['marker', 'MARKER'], ['instance', 'INSTANCE'], ['grants', 'PRIVILEGE'], ['storage', 'PATH_MISSING']]) {
      const result = probe(t, phpEnv(t, fault === 'grants' ? 'schema' : 'app'), 'fault.php', [fault])
      assert.deepEqual(result, { ok: false, code })
      report.refused.push(t.region + '/' + fault)
    }
  }
  for (const t of pair) {
    for (const role of ['app', 'schema']) {
      const result = probe(t, phpEnv(t, role))
      assert.ok(result.ok)
      assert.equal(result.identity.region, t.region)
      assert.equal(result.identity.role, role)
      report.verified.push(result.identity)
    }
  }
  const after = pair.map(t => probe(t).writes)
  assert.deepEqual(after, before)
  report.monitored = Object.keys(before[0])
  report.writeDelta = { cn: 0, intl: 0 }
})
assert.equal(existsSync(root), false)
console.log(JSON.stringify({ ...report, stopped: true, scratchRemoved: true }, null, 2))
