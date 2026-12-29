import assert from 'node:assert/strict'
import { createServer } from 'node:http'
import { once } from 'node:events'
import { randomBytes } from 'node:crypto'
import { browserSession } from './browser.mjs'

// HTTP 回环的最小对照。不访问框架、业务库或任何真实身份。
// 记录是否发出专用 Cookie、匿名响应是否影响另一个客户端，禁止输出凭据。
const name = '__Host-synthetic-admin'
const value = randomBytes(24).toString('hex')
const server = createServer((req, res) => {
  const sent = req.headers.cookie?.split('; ').includes(name + '=' + value) === true
  const issue = x => res.setHeader('Set-Cookie', name + '=' + x + '; Path=/; Secure; HttpOnly; SameSite=Lax')
  res.setHeader('Cache-Control', 'private, no-store')
  if (req.url === '/init') {
    issue(value)
    res.setHeader('Content-Type', 'text/html')
    return res.end('<!doctype html><title>QA</title>')
  }
  if (!sent && req.url === '/replace') issue('anonymous')
  res.statusCode = sent ? 200 : 403
  res.end()
})
server.listen(0, '127.0.0.1')
await once(server, 'listening')
try {
  const origin = 'http://127.0.0.1:' + server.address().port
  const rows = []
  const metrics = await browserSession({ allowed: [origin], width: 800, height: 600 }, async (page, _, context) => {
    const read = () => page.evaluate(async () => (await fetch('/check')).status)
    for (const request of ['/replace', '/preserve']) {
      await page.goto(origin + '/init')
      const before = await read()
      const api = await context.request.get(origin + request, { maxRedirects: 0 })
      const after = await read()
      assert.equal(before, 200)
      assert.ok([200, 403].includes(api.status()))
      assert.equal(after, request === '/replace' && api.status() === 403 ? 403 : 200)
      rows.push({ request, before, api: api.status(), responseCookie: !!api.headers()['set-cookie'], after })
    }
  })
  assert.deepEqual(metrics.errors, [])
  console.log(JSON.stringify({ chrome: metrics.browser, rows }))
} finally {
  server.closeAllConnections()
  await new Promise(ok => server.close(ok))
}
