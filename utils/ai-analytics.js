import { aiAnalyticsApi } from './api'
import { APP_VERSION } from './config'

/**
 * 小召埋点客户端队列。
 *
 * 设计底线（踩过坑，别再退回去）：
 *  1. **一条脏事件不能堵死整条队列**。服务端对未登记事件是逐条丢弃、整批仍然 200；
 *     但客户端这边也必须自己兜住 4xx —— 校验类错误重发多少次都是同一个结果，
 *     唯一效果是把后面所有合法事件一起永久卡住。
 *  2. **只对「值得重试」的失败重试**：断网、超时、5xx、429 限流。其余 4xx 直接丢批。
 *  3. **单条事件最多重试 MAX_ATTEMPTS 次**，超了就丢弃，避免坏网络下无限重发。
 *  4. **属性总数含系统字段**不得超过 MAX_PROPERTIES，与后端 config 的
 *     `max_properties` 一致；以前是先截 20 条再补 app_version/platform，
 *     实际能到 22 条，一旦真传满就会整批 422。
 */

const QUEUE_KEY = 'ai_analytics_queue'
const MAX_QUEUE = 100
const BATCH_SIZE = 20
const MAX_PROPERTIES = 20
const MAX_ATTEMPTS = 3
const RETRY_DELAY = 8000

let flushTimer = null
let flushing = false

function randomId(prefix) {
  const random = Math.random().toString(36).slice(2, 12)
  return `${prefix}_${Date.now().toString(36)}_${random}`
}

function readQueue() {
  try {
    const queue = uni.getStorageSync(QUEUE_KEY)
    return Array.isArray(queue) ? queue : []
  } catch (e) {
    return []
  }
}

function writeQueue(queue) {
  try {
    uni.setStorageSync(QUEUE_KEY, queue.slice(-MAX_QUEUE))
  } catch (e) { /* 埋点失败不能影响主流程 */ }
}

function platform() {
  try {
    const info = uni.getSystemInfoSync()
    return String(info.uniPlatform || info.platform || 'unknown')
  } catch (e) {
    return 'unknown'
  }
}

/**
 * 系统字段优先占位，业务属性按剩余额度补，总数不超过 MAX_PROPERTIES。
 * 只接受字符串/数字/布尔/null —— 对象和数组一律丢，避免把提示词之类正文带上去。
 */
function buildProperties(properties) {
  const safe = {
    app_version: APP_VERSION,
    platform: platform(),
  }

  Object.keys(properties || {}).forEach((key) => {
    if (Object.keys(safe).length >= MAX_PROPERTIES) return

    const value = properties[key]
    if (typeof value === 'string') safe[key] = value.slice(0, 200)
    else if (typeof value === 'number' || typeof value === 'boolean' || value === null) safe[key] = value
  })

  return safe
}

function scheduleFlush(delay = 2000) {
  if (flushTimer) clearTimeout(flushTimer)
  flushTimer = setTimeout(() => {
    flushTimer = null
    flushAiEvents()
  }, delay)
}

/**
 * 4xx（408/429 除外）是「这批内容本身就过不了校验」，重试无意义。
 * 没有 statusCode 的是网络层失败（断网/超时），可重试。
 */
function isPermanentFailure(error) {
  const status = Number(error && error.statusCode)
  if (!status) return false
  if (status === 408 || status === 429) return false
  return status >= 400 && status < 500
}

function dropEvents(ids) {
  writeQueue(readQueue().filter(event => !ids.has(event.event_id)))
}

/** 可重试失败：本批计数 +1，超过 MAX_ATTEMPTS 的直接淘汰，避免无限重发。 */
function bumpAttempts(ids) {
  const next = []

  readQueue().forEach((event) => {
    if (!ids.has(event.event_id)) {
      next.push(event)
      return
    }

    const attempts = (Number(event.attempts) || 0) + 1
    if (attempts < MAX_ATTEMPTS) next.push({ ...event, attempts })
  })

  writeQueue(next)
}

export function trackAiEvent(eventName, properties = {}) {
  const event = {
    event_id: randomId('evt'),
    event_name: eventName,
    occurred_at: new Date().toISOString(),
    properties: buildProperties(properties),
    attempts: 0,
  }

  // 同一批次里重复事件（例如同一页面重复 page_view）按 event_id 自然区分，
  // 这里只做队列上限裁剪，不在这里去重。
  const queue = readQueue()
  queue.push(event)
  writeQueue(queue)

  if (queue.length >= BATCH_SIZE) flushAiEvents()
  else scheduleFlush()
}

export async function flushAiEvents() {
  if (flushing) return
  flushing = true

  try {
    // 每轮只处理一个批次；成功就继续下一批，遇到永久失败就丢批继续，
    // 遇到可重试失败就退避等待。绝不会因为同一批反复失败而死循环。
    for (let guard = 0; guard < MAX_QUEUE; guard += 1) {
      const queue = readQueue()
      if (!queue.length) break

      const batch = queue.slice(0, BATCH_SIZE)
      const ids = new Set(batch.map(event => event.event_id))

      try {
        await aiAnalyticsApi.ingest(batch)
      } catch (e) {
        if (isPermanentFailure(e)) {
          // 服务端明确拒绝：丢掉这一批，继续发后面的，别让坏数据卡住队列。
          dropEvents(ids)
          continue
        }

        bumpAttempts(ids)
        if (readQueue().length) scheduleFlush(RETRY_DELAY)
        break
      }

      dropEvents(ids)
    }
  } finally {
    flushing = false
  }
}
