import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, probe } from './lab.mjs'
import { copyBackend, php } from './backend.mjs'
import { prepareLegacy } from './profile.mjs'
import { deploy, legacy, overlay, registration, regionCli, withRegion } from './regional.mjs'

import { fileURLToPath } from 'node:url'

function check(response, status) {
  assert.equal(response.status, status, 'G03')
  assert.match(response.headers['cache-control'], /no-store/)
  const ready = status === 200
  if (status === 404) assert.equal(response.text, '')
  else assert.deepEqual(JSON.parse(response.text), {
    ready, schema_rev: ready ? 'pc-1' : null, release: ready ? 'qa-release' : null,
    checks: [{ name: 'runtime', ok: ready }]
  })
  return status
}

export async function verifyIdentity(t, record, installed = true) {
  const r = {}
  const { pin } = record[t.region]
  const sample = (step, expected = step) => {
    assert.equal(regionCli(t, pin, 'region-scope.php', [step]).refused, expected)
    return step
  }
  const seed = mode => php(t, 'deploy', 'region-fixture.php', [mode])
  const closed = () => withRegion(t, record[t.region], async ({ inspect }) => check(await inspect(), 404), false)
  r.disabled = await closed()
  await withRegion(t, record[t.region], async ({ inspect }) => {
    if (!installed) {
      r.missing = check(await inspect(), 503)
      assert.equal(deploy(t, pin).applied, true)
    }
    r.scope = regionCli(t, pin, 'region-scope.php', ['scope'])
    r.verified = check(await inspect(), 200)
    const start = probe(t).writes
    r.filtered = []
    for (const [name, arg, method] of [
      ['bearer', { Authorization: 'Bearer synthetic' }], ['guest', { 'X-Guest-Key': 'synthetic' }],
      ['cookie', { Cookie: 'synthetic=1' }], ['forwarded', { 'X-Forwarded-Host': pin.ops_host }],
      ['browser', { Origin: 'https://example.invalid' }], ['wrongHost', { Host: 'unknown.example.invalid' }],
      ['opposite', { Authorization: 'RegionProbe ' + record[t.region === 'cn' ? 'intl' : 'cn'].token }],
      ['write', {}, 'POST'], ['override', { 'X-Region': 'CN' }]
    ]) {
      check(await inspect(arg, method), 404)
      r.filtered.push(name)
    }
    r.filtered.push(...['url', 'read', 'prefix', 'conflict', 'query'].map(step => sample(step)))
    for (const [key, bad] of Object.entries({
      host: '127.0.0.2', port: 1, user: 'unknown', database: 'invalid', account_host: '127.0.0.2',
      uuid: '00000000-0000-0000-0000-000000000000', release: 'qa-old', environment: 'invalid',
      config_digest: 'a'.repeat(64), key_sha256: 'b'.repeat(64)
    })) {
      assert.equal(regionCli(t, { ...pin, [key]: bad }, 'region-scope.php', [key]).refused, key)
      r.filtered.push(key)
    }
    assert.equal(regionCli(t, { ...pin, user: t.accounts.app.name },
      'region-scope.php', ['broad'], 'app').refused, 'broad')
    r.filtered.push('broad')
    assert.deepEqual(probe(t).writes, start)
    r.rejectedWriteDelta = 0
    r.markers = {}
    for (const mode of ['copied', 'wrongRegion', 'wrongEnv', 'old', 'pending', 'ok', 'duplicate']) {
      seed(mode)
      const before = probe(t).writes
      r.markers[mode] = check(await inspect(), mode === 'ok' ? 200 : 503)
      assert.deepEqual(probe(t).writes, before)
    }
  })
  r.rolledBack = await closed()
  seed('ok')
  return r
}

if (path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const dir = fs.mkdtempSync(path.join(fs.realpathSync(process.argv[3]), 'identity-'))
  console.log('evidence', path.basename(dir))
  const save = (key, value) => fs.writeFileSync(path.join(dir, key + '.json'),
    JSON.stringify(value, null, 2) + '\n', { flag: 'wx' })

  await withLab(async ([cn, intl]) => {
    const record = { cn: registration(cn), intl: registration(intl) }
    const report = {}
    for (const t of [cn, intl]) {
      const r = report[t.region] = {}
      console.log('prepare', t.region)
      copyBackend(t, process.argv[2])
      overlay(t)
      r.schema = php(t, 'schema', 'migrate.php').migrations
      console.log('schema', t.region, r.schema)
      const audit = path.join(t.app, 'storage/framework/qa-legacy-queries')
      const fixture = t === cn && prepareLegacy(t)
      if (fixture) {
        fs.writeFileSync(audit, '', { flag: 'wx' })
        r.closed = await legacy(t, fixture)
      }
      Object.assign(r, await verifyIdentity(t, record, false))
      if (fixture) {
        r.replay = await legacy(t, fixture)
        assert.deepEqual(r.replay, r.closed)
        const trace = fs.readFileSync(audit, 'utf8')
        assert.match(trace, /^\.+$/)
        r.legacyQueries = trace.length
        r.newOrForeign = 0
      }
      save(t.region, r)
      console.log(t.region, r.verified, r.filtered.length, r.markers, r.legacyQueries)
    }
    assert.notEqual(report.cn.scope.identity.fingerprint, report.intl.scope.identity.fingerprint)
  })
}
