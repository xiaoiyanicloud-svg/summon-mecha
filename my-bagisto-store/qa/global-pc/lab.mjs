import { randomBytes, randomInt } from 'node:crypto'
import { spawn, spawnSync } from 'node:child_process'
import {
  existsSync, lstatSync, mkdirSync, mkdtempSync, readFileSync, realpathSync,
  rmSync, unlinkSync, writeFileSync
} from 'node:fs'
import { createServer } from 'node:net'
import { tmpdir } from 'node:os'
import { basename, dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { setTimeout as delay } from 'node:timers/promises'

import { reserveDependencies, returnDependencies } from './vendor-slot.mjs'

export const here = dirname(fileURLToPath(import.meta.url))
export const database = 'summon_mecha_step10_test'
const hex = n => randomBytes(n).toString('hex')
const host = '127.0.0.1'
const allowedRegions = ['cn', 'intl']

function requireFact(ok, code) {
  if (!ok) throw new Error(code)
}

export function cleanEnv() {
  const result = {}
  for (const k of ['PATH', 'SystemRoot', 'WINDIR', 'COMSPEC', 'PATHEXT', 'TEMP', 'TMP', 'TMPDIR', 'SystemDrive', 'LANG']) {
    if (process.env[k]) result[k] = process.env[k]
  }
  return result
}

export function reservePort() {
  return new Promise((ok, fail) => {
    const s = createServer()
    s.on('error', fail)
    s.listen(0, host, () => {
      const port = s.address().port
      s.close(() => ok(port))
    })
  })
}

export function assertPair(pair) {
  requireFact(pair.length === 2 && pair.every((t, i) => t.region === allowedRegions[i]), 'REGIONS')
  const [a, b] = pair
  requireFact(a.batch === b.batch && a.root === b.root, 'BATCH')
  for (const field of ['port', 'uuid', 'serverId', 'dir', 'storage', 'app']) {
    requireFact(a[field] && b[field] && a[field] !== b[field], 'DUPLICATE_' + field)
  }
  if (a.pid || b.pid) requireFact(a.pid && b.pid && a.pid !== b.pid, 'DUPLICATE_pid')
}

function paths(target) {
  const { dir, storage } = target
  return [
    '--no-defaults', '--basedir=' + dirname(dirname(target.bin)), '--datadir=' + storage,
    '--tmpdir=' + join(dir, 'tmp'), '--secure-file-priv=NULL', '--local-infile=0',
    '--log-error=' + join(dir, 'mysql.log'), '--pid-file=' + join(dir, 'service.pid'),
    '--bind-address=' + host, '--skip-name-resolve', '--server-id=' + target.serverId,
    '--port=' + target.port, '--socket=' + join(dir, 'qa.sock'),
    '--innodb-buffer-pool-size=64M', '--max-connections=48', '--character-set-server=utf8mb4',
    '--collation-server=utf8mb4_unicode_ci', '--skip-log-bin', '--loose-mysqlx=OFF'
  ]
}

function run(bin, args, cwd) {
  return spawnSync(bin, args, { cwd, env: cleanEnv(), timeout: 90000, windowsHide: true, encoding: 'utf8' })
}

function init(t) {
  requireFact(!existsSync(t.dir) && !existsSync(t.storage), 'NONEMPTY')
  mkdirSync(t.dir, { mode: 0o700 })
  for (const part of ['tmp', 'app/bootstrap/cache']) mkdirSync(join(t.dir, part), { recursive: true })
  // 仅初始化全新目录。此步骤 mysqld 不接受网络连接。
  const proc = run(t.bin, [...paths(t), '--initialize-insecure'], t.dir)
  requireFact(proc.status === 0, 'INITIALIZE_' + t.region + '_' + (proc.error?.code || proc.status))
  t.uuid = readFileSync(join(t.storage, 'auto.cnf'), 'utf8').match(/server-uuid=([0-9a-f-]{36})/)?.[1]
  requireFact(t.uuid && realpathSync(t.storage) === t.storage && !existsSync(join(t.storage, database)), 'INIT_PATH')
}

function bootstrap(t) {
  const tick = String.fromCharCode(96)
  const grantScope = tick + database.replaceAll('_', '\\_') + tick + '.*'
  const sql = [
    "ALTER USER 'root'@'localhost' IDENTIFIED BY '" + hex(32) + "';",
    'CREATE DATABASE ' + database + ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
    'CREATE TABLE ' + database + '.qa_pc_identity (batch_id CHAR(32) PRIMARY KEY, region_code VARCHAR(4) NOT NULL, instance_uuid CHAR(36) NOT NULL) ENGINE=InnoDB;',
    "INSERT INTO " + database + ".qa_pc_identity VALUES ('" + t.batch + "','" + t.region + "',@@server_uuid);"
  ]
  for (const [role, privileges] of [
    ['region', 'SELECT'],
    ['stock', 'SELECT'],
    ['events', 'SELECT'],
    ['staff', 'SELECT'],
    ['feed', 'SELECT'],
    ['catalog', 'SELECT'],
    ['pc_http', 'SELECT'],
    ['py01_hook', 'SELECT'],
    ['deploy', 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, TRIGGER'],
    ['app', 'SELECT, INSERT, UPDATE, DELETE'],
    ['schema', 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES'],
    ['stop', 'SHUTDOWN']
  ]) {
    const name = 'qa_' + t.region + '_' + role + '_' + t.batch.slice(0, 8)
    const password = hex(32)
    t.accounts[role] = { name, password }
    const account = "'" + name + "'@'127.0.0.1'"
    sql.push('CREATE USER ' + account + " IDENTIFIED BY '" + password + "';")
    const tables = role === 'stock' ? { product_inventories: 'UPDATE' } : role === 'events' ? {
      business_outbox: 'INSERT, UPDATE', business_event_receipts: 'INSERT', operation_log: 'INSERT',
      jobs: 'INSERT, UPDATE, DELETE', failed_jobs: 'INSERT'
    } : role === 'feed' ? {
      business_event_receipts: 'INSERT', business_outbox: 'UPDATE', catalog_sync_cursors: 'INSERT, UPDATE'
    } : role === 'catalog' ? {
      catalog_sync_cursors: 'INSERT, UPDATE', catalog_inbox: 'INSERT, UPDATE', business_event_receipts: 'INSERT',
      master_releases: 'INSERT', local_catalog_links: 'UPDATE', catalog_asset_receipts: 'UPDATE'
    } : role === 'staff' ? {
      business_markets: 'UPDATE', market_features: 'INSERT, UPDATE',
      admin_audit_exports: 'INSERT, UPDATE',
      market_resource_pauses: 'INSERT',
      ...(t.region === 'intl' ? { offer_price_reviews: 'UPDATE', offer_prices: 'INSERT' } : {}),
      site_listings: 'INSERT, UPDATE', market_offers: 'INSERT, UPDATE', listing_decisions: 'INSERT',
      [t.region === 'cn' ? 'merchant_partner_links' : 'regional_partners']: 'INSERT, UPDATE',
      partner_capabilities: 'INSERT, UPDATE', partner_decisions: 'INSERT', partner_obligations: 'UPDATE',
      admin_region_grants: 'UPDATE', admin_identity_links: 'UPDATE', admin_switch_tickets: 'INSERT, UPDATE',
      admin_switch_sessions: 'INSERT, UPDATE', admin_region_audits: 'INSERT', business_idempotency_keys: 'INSERT, UPDATE'
    } : role === 'pc_http' ? {
      business_idempotency_keys: 'INSERT, UPDATE', pc_identity_challenges: 'INSERT, UPDATE',
      pc_customer_links: 'INSERT, UPDATE', customers: 'INSERT, UPDATE',
      advisor_sessions: 'INSERT, UPDATE', advisor_turn_keys: 'INSERT, UPDATE',
      advisor_decisions: 'INSERT', advisor_interactions: 'INSERT',
      business_outbox: 'INSERT, UPDATE', operation_log: 'INSERT'
    } : role === 'py01_hook' ? {
      payment_event_receipts: 'INSERT, UPDATE', regional_money_entries: 'INSERT',
      payment_attempts: 'UPDATE', reconciliation_cases: 'INSERT, UPDATE',
      orders: 'UPDATE', business_outbox: 'INSERT, UPDATE', operation_log: 'INSERT'
    } : {}
    // 业务表尚未创建。只在本批离线启动阶段登记，接流前撤销临时建表权并复核最终授权。
    for (const [name, rights] of Object.entries(tables)) {
      const table = tick + database + tick + '.' + tick + name + tick
      sql.push('GRANT CREATE, ' + rights + ' ON ' + table + ' TO ' + account + ';')
      sql.push('REVOKE CREATE ON ' + table + ' FROM ' + account + ';')
    }
    sql.push('GRANT ' + privileges + ' ON ' + (role === 'stop' ? '*.*' : grantScope) + ' TO ' + account + ';')
  }
  const file = join(t.dir, 'bootstrap.sql')
  writeFileSync(file, sql.join('\n') + '\n', { flag: 'wx', mode: 0o600 })
  return file
}

export function phpEnv(t, role = 'app') {
  requireFact(['app', 'schema', 'region', 'deploy', 'stock', 'events', 'staff', 'feed', 'catalog', 'pc_http', 'py01_hook'].includes(role), 'ROLE')
  const { name, password } = t.accounts[role]
  const { region, port, uuid, pid, root, batch, serverId } = t
  return {
    ...cleanEnv(), APP_ENV: 'testing', PC_QA_REGION: region, DB_CONNECTION: 'mysql',
    APP_CONFIG_CACHE: join(t.app, 'bootstrap', 'cache', 'config.php'),
    DB_HOST: host, DB_DATABASE: database, DB_PORT: String(port), DB_USERNAME: name, DB_PASSWORD: password,
    PC_QA_TARGET: JSON.stringify({ region, port, uuid, pid, root, batch, serverId, role })
  }
}

export function probe(t, env = phpEnv(t), script = 'preflight.php', args = []) {
  const child = spawnSync('php', ['-d', 'display_errors=0', '-d', 'log_errors=0', join(here, script), ...args],
    { cwd: t.app, env, windowsHide: true, encoding: 'utf8', timeout: 30000 })
  let output
  try { output = JSON.parse(child.stdout) } catch { throw new Error('PROBE_FORMAT_' + (child.error?.code || child.status)) }
  requireFact(child.status === (output.ok ? 0 : 2), 'PROBE_EXIT')
  return output
}

async function start(t) {
  const file = bootstrap(t)
  const child = t.child = spawn(t.bin, [...paths(t), '--init-file=' + file],
    { cwd: t.dir, env: cleanEnv(), windowsHide: true, stdio: 'ignore' })
  let failure
  child.on('error', e => { failure = e.code })
  t.pid = child.pid
  const pidFile = join(t.dir, 'service.pid')
  for (let i = 0; i < 30; i++) {
    await delay(120)
    requireFact(!failure && child.exitCode === null, 'SERVER_START_' + (failure || child.exitCode))
    if (!existsSync(pidFile) || readFileSync(pidFile, 'utf8').trim() !== String(t.pid)) continue
    const result = probe(t)
    if (result.ok) {
      unlinkSync(file)
      t.verified = true
      return result.identity
    }
    requireFact(['MYSQL_2002', 'MYSQL_2003'].includes(result.code), 'SERVER_' + result.code)
  }
  throw new Error('SERVER_TIMEOUT')
}

async function stop(t) {
  const child = t.child
  if (!child || child.exitCode !== null || !child.pid) return
  let matches = false
  if (t.verified) {
    try { matches = probe(t).ok } catch { /* 失去身份凭据时只使用子进程句柄。 */ }
  }
  if (matches) {
    // 管理凭据只在控制进程内，单独的 SHUTDOWN 用户无业务权限。
    const file = join(t.dir, 'halt.cnf')
    const { name, password } = t.accounts.stop
    writeFileSync(file, '[client]\nuser=' + name + '\npassword=' + password + '\n',
      { flag: 'wx', mode: 0o600 })
    const admin = join(dirname(t.bin), process.platform === 'win32' ? 'mysqladmin.exe' : 'mysqladmin')
    const proc = run(admin, ['--defaults-file=' + file, '--protocol=TCP', '--host=' + host,
      '--port=' + t.port, '--connect-timeout=3', 'shutdown'], t.dir)
    unlinkSync(file)
    t.cleanStop = proc.status === 0
  }
  // 只结束由本次启动器创建、仍持有句柄的子进程。
  if (child.exitCode === null && !t.cleanStop) child.kill()
  for (let i = 0; i < 80 && child.exitCode === null && !child.signalCode; i++) await delay(100)
  requireFact(child.exitCode !== null || child.signalCode, 'SERVER_ALIVE')
}

export async function takeOffline(t) {
  requireFact(t.region === 'intl' && t.verified && probe(t).ok && t.child?.pid === t.pid, 'OFFLINE_TARGET')
  await stop(t)
  requireFact(t.cleanStop && t.child.exitCode !== null && !existsSync(join(t.dir, 'service.pid')), 'OFFLINE')
}

export async function withLab(work) {
  requireFact(process.env.PC_QA_MYSQLD, 'MYSQLD_REQUIRED')
  const bin = realpathSync(resolve(process.env.PC_QA_MYSQLD))
  requireFact(/^mysqld(\.exe)?$/i.test(basename(bin)), 'MYSQLD')
  const temp = realpathSync(tmpdir())
  const root = realpathSync(mkdtempSync(join(temp, 'summon-pc-')))
  const batch = hex(16)
  writeFileSync(join(root, '.batch'), batch, { flag: 'wx', mode: 0o600 })
  const pair = []
  let workFailure
  try {
    for (const region of allowedRegions) {
      const dir = join(root, region)
      const target = { batch, region, bin, root, dir, storage: join(dir, 'data'), app: join(dir, 'app'),
        port: await reservePort(), serverId: randomInt(10000, 2147483647), accounts: {} }
      pair.push(target)
      init(target)
    }
    assertPair(pair)
    const identities = []
    for (const t of pair) identities.push(await start(t))
    assertPair(pair)
    requireFact(identities[0].fingerprint !== identities[1].fingerprint, 'INSTANCE_ALIAS')
    for (const t of pair) requireFact(probe(t, phpEnv(t, 'schema')).ok, 'SCHEMA_ID')
    for (const t of pair) requireFact(probe(t, phpEnv(t, 'region')).ok, 'REGION_ID')
    for (const t of pair) requireFact(probe(t, phpEnv(t, 'deploy')).ok, 'DEPLOY_ID')
    for (const t of pair) {
      const verified = probe(t, phpEnv(t, 'stock'))
      requireFact(verified.ok, 'STOCK_ID_' + verified.code)
      const consumer = probe(t, phpEnv(t, 'events'))
      requireFact(consumer.ok, 'EVENTS_ID_' + consumer.code)
      for (const role of ['feed','catalog']) {
        const result = probe(t, phpEnv(t, role))
        requireFact(result.ok, 'CATALOG_ID_' + role + '_' + result.code)
      }
      const staff = probe(t, phpEnv(t, 'staff'))
      requireFact(staff.ok, 'STAFF_ID_' + staff.code)
    }
    reserveDependencies(pair)
    return await work(pair)
  } catch (error) {
    workFailure = error
    throw error
  } finally {
    try {
      await clearLab(pair, root, temp, batch)
    } catch (cleanupFailure) {
      if (workFailure) throw new AggregateError([workFailure, cleanupFailure], 'QA work and cleanup failed', { cause: workFailure })
      throw cleanupFailure
    }
  }
}

async function clearLab(pair, root, temp, batch) {
  const status = await Promise.allSettled(pair.map(stop))
  for (const t of pair) {
    const file = join(t.dir, 'bootstrap.sql')
    if (existsSync(file)) unlinkSync(file)
  }
  requireFact(status.every(s => s.status === 'fulfilled'), 'STOP_FAILED')
  requireFact(realpathSync(root) === root && dirname(root) === temp && basename(root).startsWith('summon-pc-')
    && !lstatSync(root).isSymbolicLink() && readFileSync(join(root, '.batch'), 'utf8') === batch, 'CLEANUP_SCOPE')
  let dependencyFailure
  try { returnDependencies(pair) } catch (error) { dependencyFailure = error }
  // 在树根限制总重试次数，避免 Windows 单个占用文件在每一层递归中放大重试。
  for (let attempt = 0; ; attempt++) {
    try {
      // 服务都已收回。同步遍历防止 Windows 目录并发删除挤占后续浏览器及数据库的系统资源。
      rmSync(root, { recursive: true, maxRetries: 0 })
      break
    } catch (err) {
      if (attempt === 4 || !['EBUSY', 'EPERM', 'ENOTEMPTY', 'EACCES'].includes(err.code)) throw err
      await delay(500 * (attempt + 1))
      requireFact(realpathSync(root) === root && dirname(root) === temp && !lstatSync(root).isSymbolicLink(), 'CLEANUP_SCOPE')
    }
  }
  requireFact(pair.every(t => !t.verified || t.cleanStop), 'UNCLEAN_SHUTDOWN')
  if (dependencyFailure) throw dependencyFailure
}
