import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { writeFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { pathToFileURL } from 'node:url'
import { withLab, probe } from './lab.mjs'
import { childOptions } from './child.mjs'

const source = process.argv[2]
assert.ok(source, '提供已核实的 W 工作树根路径')
const { withWebsite } = await import(pathToFileURL(resolve(source, '_tools/global-pc-lab.mjs')))
const results = []
let site
await withLab(async pair => {
  await withWebsite(async ({ start, base, hits, root }) => {
    assert.ok(pair.every(t => !root.startsWith(t.root) && !t.root.startsWith(root) && +new URL(base).port !== t.port))
    await start()
    const health = await fetch(base + '/api/health', { redirect: 'error', signal: AbortSignal.timeout(4000) })
    assert.equal(health.status, 200)
    assert.deepEqual(hits, ['/probe'])
    site = { independent: true, health: health.status, hits }
  }, source)
  for (const target of pair) {
    const { args, options } = childOptions(target)
    const writes = probe(target).writes
    const entry = join(target.app, 'child-probe.php')
    writeFileSync(entry, '<?php if (!isset($identity)) exit(3); echo json_encode(["ok" => true, "identity" => $identity]);', { flag: 'wx' })
    const run = (replace, change = {}) => {
      const p = spawnSync('php', [...args, ...replace, entry],
        { ...options, env: { ...options.env, ...change }, timeout: 20000 })
      assert.ok(p.stdout, 'PHP isolation probe exited without a receipt: ' + (p.error?.code ?? p.status))
      const json = JSON.parse(p.stdout)
      assert.equal(p.status, json.ok ? 0 : 2)
      return json
    }
    const refused = []
    for (const [key, code] of Object.entries({
      PAYMENT_GATEWAY: 'OUTBOUND_CONFIG', WECHAT_PAY_ENABLED: 'OUTBOUND_CONFIG',
      MAIL_MAILER: 'OUTBOUND_CONFIG', SKILL_DELIVERY_CHANNEL: 'OUTBOUND_CONFIG',
      SKILL_DELIVERY_RETRY_EXECUTE: 'OUTBOUND_CONFIG', LLM_API_KEY: 'FOREIGN_CONFIG',
      LOGISTICS_URL: 'FOREIGN_CONFIG', NOTIFY_WEBHOOK_URL: 'FOREIGN_CONFIG',
      OFFSITE_DIR: 'FOREIGN_CONFIG', DEVICE_TOKEN: 'FOREIGN_CONFIG', REDIS_URL: 'FOREIGN_CONFIG'
    })) {
      assert.deepEqual(run([], { [key]: 'synthetic-test' }), { ok: false, code })
      refused.push(key)
    }
    assert.deepEqual(run(['-d', 'allow_url_fopen=1']), { ok: false, code: 'PHP_TRANSPORT' })
    const ok = run([])
    assert.equal(ok.identity.region, target.region)
    assert.deepEqual(probe(target).writes, writes)
    results.push({ ...ok.identity, refused: [...refused, 'allow_url_fopen'], writeDelta: 0 })
  }
})
console.log(JSON.stringify({ site, results, stopped: true }))
