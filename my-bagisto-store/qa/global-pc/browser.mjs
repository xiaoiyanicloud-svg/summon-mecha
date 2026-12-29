import assert from 'node:assert/strict'
import { once } from 'node:events'
import fs from 'node:fs'
import http from 'node:http'
import path from 'node:path'
import { createRequire } from 'node:module'
import { cleanEnv } from './lab.mjs'

const local = '127.0.0.1'
const require = createRequire(import.meta.url)
export async function browserSession({ allowed, proxyApi, width, height, profile, auditDownload = false }, run) {
  const { chromium } = require(process.env.PC_QA_PLAYWRIGHT || 'playwright')
  const isLocal = url => /^http:\/\/127\.0\.0\.1:[1-9]\d{0,4}$/.test(url)
  assert.ok(allowed.every(isLocal) && (!proxyApi || isLocal(proxyApi)))
  // 仅在单一回环站点、全新非持久上下文验证合成审计 CSV。其他测试继续禁止下载。
  assert.ok(auditDownload === false || (auditDownload === true && !proxyApi && !profile && allowed.length === 1))
  const blocker = http.createServer((req, res) => { res.writeHead(403); res.end() })
  blocker.on('connect', (req, socket) => socket.destroy())
  blocker.listen(0, local)
  await once(blocker, 'listening')
  let browser, context
  const active = new Set()
  let closing = false
  const metrics = { blocked: 0, errors: [], api: [] }
  try {
    const options = {
      headless: true, executablePath: process.env.PC_QA_CHROME, env: cleanEnv(),
      args: [
        '--disable-background-networking', '--no-first-run', '--disable-sync',
        '--disable-component-update', '--disable-default-apps', '--disable-extensions',
        '--disable-client-side-phishing-detection', '--disable-domain-reliability',
        '--proxy-server=http://127.0.0.1:' + blocker.address().port, '--proxy-bypass-list=<-loopback>;127.0.0.1',
        '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1'
      ]
    }
    const settings = { serviceWorkers: 'block', viewport: { width, height }, locale: 'zh-CN', acceptDownloads: auditDownload }
    if (profile) {
      assert.equal(fs.readdirSync(profile).length, 0)
      context = await chromium.launchPersistentContext(profile, { ...options, ...settings })
    } else {
      browser = await chromium.launch(options)
      context = await browser.newContext(settings)
    }
    metrics.browser = (context.browser() || browser)?.version()
    context.setDefaultTimeout(8500)
    async function intercept(route) {
      const request = route.request()
      const url = new URL(request.url())
      if (allowed.includes(url.origin)) return route.continue()
      if (proxyApi && url.origin === 'http://127.0.0.1:8000' && url.pathname.startsWith('/api/')) {
        // H5 仍请求源码默认地址。只在浏览器测试上下文中转入当批随机端口，绝不连接原 8000。
        const response = await route.fetch({ url: proxyApi + url.pathname + url.search, maxRedirects: 0, timeout: 15000 })
        metrics.api.push([request.method(), url.pathname.replace(/\d+/g, ':id'), response.status()])
        try {
          return await route.fulfill({ response, headers: {
            ...response.headers(), 'access-control-allow-origin': allowed[0],
            'access-control-allow-headers': 'Content-Type,Authorization,X-Guest-Key,X-Scene-Access,Idempotency-Key'
          } })
        } finally { await response.dispose() }
      }
      metrics.blocked++
      return route.abort('blockedbyclient')
    }
    await context.route('**/*', async route => {
      if (closing) return route.abort('blockedbyclient').catch(() => {})
      const request = intercept(route)
      active.add(request)
      try {
        await request
      } catch (error) {
        // 网络库的异常原文可能包含合成会话凭据。失败计入报告，仅保留异常类型。
        metrics.errors.push('route:' + error.name)
        await route.abort('failed').catch(() => {})
      } finally {
        active.delete(request)
      }
    })
    await context.routeWebSocket('**/*', ws => ws.close())
    const page = context.pages()[0] || await context.newPage()
    page.on('pageerror', error => metrics.errors.push(error.name))
    await run(page, metrics, context)
    return metrics
  } finally {
    closing = true
    await Promise.allSettled([...active])
    await context?.close()
    await browser?.close()
    blocker.closeAllConnections()
    await new Promise(ok => blocker.close(ok))
  }
}

export async function withH5(build, work) {
  const root = fs.realpathSync(build)
  assert.ok(path.basename(root) === 'dist' && path.basename(path.dirname(root)).startsWith('qa-h5-'))
  const types = { '.html': 'text/html', '.js': 'application/javascript', '.css': 'text/css', '.png': 'image/png',
    '.jpg': 'image/jpeg', '.svg': 'image/svg+xml', '.ttf': 'font/ttf', '.woff2': 'font/woff2', '.webp': 'image/webp' }
  const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1')
    const file = url.pathname === '/' ? 'index.html' : decodeURIComponent(url.pathname.slice(1))
    const target = path.resolve(root, file)
    const type = types[path.extname(file)]
    if (req.method !== 'GET' || !type || !target.startsWith(root + path.sep) || !fs.existsSync(target)
        || !fs.realpathSync(target).startsWith(root + path.sep) || !fs.lstatSync(target).isFile()) {
      res.writeHead(404); res.end(); return
    }
    res.writeHead(200, { 'Content-Type': type, 'Cache-Control': 'no-store' })
    fs.createReadStream(target).pipe(res)
  })
  server.listen(0, local)
  await once(server, 'listening')
  try { return await work('http://127.0.0.1:' + server.address().port) } finally {
    server.closeAllConnections()
    await new Promise(ok => server.close(ok))
  }
}
