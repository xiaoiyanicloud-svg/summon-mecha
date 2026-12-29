import { randomBytes } from 'node:crypto'
import { join } from 'node:path'
import { here, phpEnv } from './lab.mjs'

// 只给此批 PHP 子进程使用。保留 PDO 的受控本机连接，不给任何模型、收款或外发凭证。
const forbidden = [
  'curl_exec', 'curl_multi_exec', 'curl_multi_socket_action', 'fsockopen', 'pfsockopen',
  'stream_socket_client', 'stream_socket_sendto', 'socket_create', 'socket_connect', 'socket_sendto',
  'ftp_connect', 'ftp_ssl_connect', 'mail', 'exec', 'system', 'shell_exec', 'proc_open',
  'popen', 'passthru', 'pcntl_exec'
]

export function childOptions(target, role = 'app') {
  target.appKey ??= 'base64:' + randomBytes(32).toString('base64')
  const env = {
    ...phpEnv(target, role), APP_KEY: target.appKey, APP_DEBUG: 'false',
    APP_URL: 'http://' + target.region + '.example.invalid',
    MAIL_MAILER: 'array', BROADCAST_DRIVER: 'null', PAYMENT_GATEWAY: 'mock',
    WECHAT_PAY_ENABLED: 'false', CORPORATE_PAY_ENABLED: 'false',
    COZE_BASE_URL: 'http://unavailable.invalid', QUEUE_CONNECTION: 'database',
    FILESYSTEM_DISK: 'public', CACHE_STORE: 'file', SESSION_DRIVER: 'file',
    LOG_CHANNEL: 'single', SKILL_DELIVERY_CHANNEL: 'app', SKILL_DELIVERY_RETRY_EXECUTE: 'false',
    SKILL_DELIVERY_RETRY_SCAN: 'false'
  }
  const args = [
    '-d', 'allow_url_fopen=0', '-d', 'allow_url_include=0', '-d', 'enable_dl=0',
    '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'ffi.enable=0',
    '-d', 'disable_functions=' + forbidden.join(','),
    '-d', 'auto_prepend_file=' + join(here, 'guard.php'), '-d', 'auto_append_file='
  ]
  return { args, options: { env, cwd: target.app, windowsHide: true, encoding: 'utf8' } }
}
