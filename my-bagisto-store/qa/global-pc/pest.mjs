import { spawnSync } from 'node:child_process'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { join } from 'node:path'
import { here, probe } from './lab.mjs'
import { runtime } from './backend.mjs'

export function pest(t, paths) {
  const { args, options } = runtime(t, 'app')
  const files = paths.map(p => 'packages/Webkul/' + p)
  assert.ok(probe(t, options.env).ok && fs.realpathSync(t.app) === join(t.root, t.region, 'app'))
  options.env.PC_QA_HARNESS = here
  const app = join(t.app, 'bootstrap', 'app.php')
  const original = fs.readFileSync(app)
  const backup = join(t.app, 'bootstrap', 'qa-original.php')
  const empty = join(t.app, 'bootstrap', 'qa-empty-env')
  fs.writeFileSync(backup, original, { flag: 'wx' })
  fs.writeFileSync(empty, '', { flag: 'wx' })
  let result
  try {
    fs.copyFileSync(join(here, 'pest-bootstrap.php'), app)
    result = spawnSync('php', [...args, 'vendor/bin/pest', '--colors=never', '--no-coverage', '--display-warnings', ...files], {
      ...options, timeout: 200000, maxBuffer: 4e6
    })
  } finally {
    fs.writeFileSync(app, original)
    assert.ok(fs.readFileSync(app).equals(original))
    fs.unlinkSync(backup)
    fs.unlinkSync(empty)
  }
  const text = String(result.stdout || '') + '\n' + String(result.stderr || '')
  const clean = text.replace(/\x1B\[[0-9;]*[mK]/g, '')
  const summary = clean.split(/\r?\n/).map(s => s.trim()).filter(s =>
    /^(?:PASS|FAIL|WARN|FAILED|Tests:|Duration:|Errors?:|Fatal error|PHP Fatal error|PHP Warning:)/.test(s))
    .map(s => s.replace(/( in | on line ).*$/g, '').slice(0, 145))
  const report = { files, status: result.status, summary }
  if (result.status !== 0) {
    report.failures = clean.split(/\r?\n/).map(s => s.trim()).filter(s => /^[×⨯] it /.test(s))
      .map(s => s.slice(2).replace(/\s+\d+\.\d+s\s*$/, '').trim())
    report.locations = [...new Set([...clean.matchAll(/([a-z0-9]+Test\.php:\d+)/gi)].map(m => m[1]))]
    report.signals = [...new Set([...clean.matchAll(/(?:\w+Exception|Expected response status code \[\d+\] but received \d+|Failed asserting that|Unable to find|assertSeeText|assertJsonPath|Route \[[\w.-]+\] not defined|\\u[0-9a-f]{4})/gi)].map(m => m[0].startsWith('\\u') ? 'escaped-unicode' : m[0]))]
  }
  console.log('pest', result.status, summary.filter(l => l.startsWith('Tests:')), report.locations || [], report.signals || [])
  if (result.status !== 0 || /WARN /.test(clean)) {
    // 仅打印用例名、异常类型及测试断言位置，不输出请求体。
    console.log('test diagnostics', clean.split(/\r?\n/).filter(s =>
      /Exception$|Test\.php:\d+|expected response status|^ *(?:PHP Fatal|Error|Call to undefined|SQLSTATE)|qa[_a-z]+disabled|PEST_TRANSPORT|GuzzleHttp requires|StrayRequest|LogicException|failed to open stream|Warning:|^ *[×⨯]/i.test(s)
    ).map(s => s.split('(Connection:')[0].replace(/^.*(?:\\|\/)([a-z]+Test\.php:\d+)/i, '$1').slice(0, 130)).slice(0, 12))
  }
  return report
}

export const shopSuite = [
  'API/ProductTest.php', 'API/SkillOwnershipGuardTest.php', 'API/AiConversationSyncTest.php',
  'Payment/CheckoutAndWechatClosedLoopTest.php', 'Payment/PaymentCallbackIdempotencyTest.php'
].map(p => 'Shop/tests/Feature/' + p)
