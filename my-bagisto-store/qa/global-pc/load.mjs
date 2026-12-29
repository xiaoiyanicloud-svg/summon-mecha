import assert from 'node:assert/strict'
import { availableParallelism, cpus, totalmem, platform, release } from 'node:os'
import { setTimeout as delay } from 'node:timers/promises'

export const environment = () => ({
  os: platform(), release: release(), node: process.version, arch: process.arch,
  coresVisible: cpus().length, parallelism: availableParallelism(), memoryMiB: Math.round(totalmem() / 1048576)
})

const round = n => Math.round(n * 1000) / 1000

export function distribution(samples) {
  assert.ok(samples.length > 0 && samples.every(n => Number.isFinite(n) && n >= 0))
  const ordered = [...samples].sort((a, b) => a - b)
  const at = p => ordered[Math.ceil(p * ordered.length) - 1]
  return { n: ordered.length, p50: at(0.5), p95: at(0.95), p99: at(0.99), max: ordered.at(-1) }
}

export function workload(base) {
  assert.match(base, /^http:\/\/127\.0\.0\.1:\d+$/)
  return async (name, route, validate, init = {}) => {
    assert.ok(route.startsWith('/') && new URL(route, base).origin === base)
    const start = performance.now()
    let response, text, error, cause
    try {
      response = await fetch(base + route, { ...init, redirect: 'manual', signal: AbortSignal.timeout(15000) })
      text = await response.text()
    } catch (e) {
      error = e.name
      // 只记录稳定错误码。禁止写入 URL、凭据、请求体和异常原文，不重发任何失败请求。
      const code = e.cause?.code
      if (typeof code === 'string' && /^[A-Z][A-Z0-9_]{1,46}$/.test(code)) cause = code
    }
    const ms = round(performance.now() - start)
    let valid = false
    try { valid = !error && response.status === 200 && !!validate(text, response) } catch { error = 'validation' }
    return { name, ms, status: response?.status || 0, valid, ...(error ? { error } : {}), ...(cause ? { cause } : {}) }
  }
}

export function summarize(samples, windowMs) {
  const results = {}
  for (const name of new Set(samples.map(s => s.name))) {
    const group = samples.filter(s => s.name === name)
    const failed = group.filter(s => !s.valid).length
    results[name] = { ...distribution(group.map(s => s.ms)), failed,
      errorRate: failed / group.length, perSecond: round(1000 * group.length / windowMs) }
  }
  return results
}

// 固定节拍，每次并行两个请求。遇到延迟不丢样本，另计排队时间和超出观测窗口的时间。
export async function runWindow(calls, cycles, intervalMs) {
  assert.ok(cycles > 0 && intervalMs > 0 && calls.length % 2 === 0)
  const samples = [], lag = []
  const start = performance.now()
  for (let i = 0; i < cycles; i++) {
    const scheduled = start + intervalMs * i
    if (scheduled > performance.now()) await delay(scheduled - performance.now())
    lag.push(round(Math.max(0, performance.now() - scheduled)))
    for (let k = 0; k < calls.length; k += 2) {
      samples.push(...await Promise.all([calls[k](), calls[k + 1]()]))
    }
  }
  const target = cycles * intervalMs
  const drained = performance.now() - start
  if (drained < target) await delay(target - drained)
  const durationMs = round(performance.now() - start)
  return { target, durationMs, lag, overrunMs: round(Math.max(0, drained - target)),
    samples, summary: summarize(samples, durationMs) }
}
