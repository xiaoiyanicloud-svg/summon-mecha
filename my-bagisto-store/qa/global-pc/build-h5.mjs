import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { createHash } from 'node:crypto'
import { execFileSync, spawnSync } from 'node:child_process'

const root = fs.realpathSync(process.argv[2])
const env = {}
for (const key of ['PATH', 'SystemRoot', 'WINDIR', 'COMSPEC', 'PATHEXT', 'TEMP', 'TMP', 'TMPDIR', 'SystemDrive']) {
  if (process.env[key]) env[key] = process.env[key]
}
const paths = ['pages', 'components', 'utils', 'static', 'App.vue', 'main.js', 'pages.json', 'manifest.json',
  'project.config.json', 'uni.scss', 'uni.promisify.adaptor.js', 'index.html']
const files = execFileSync('git', ['ls-files', '-z', '--', ...paths], { cwd: root, encoding: 'utf8', windowsHide: true, env })
  .split('\0').filter(Boolean)
assert.ok(paths.filter(f => f.includes('.')).every(f => files.includes(f)))
const build = fs.mkdtempSync(path.join(process.cwd(), 'qa-h5-'))
const hash = createHash('sha256')
for (const name of files.sort()) {
  const src = path.join(root, name)
  assert.ok(fs.lstatSync(src).isFile() && fs.realpathSync(src).startsWith(root + path.sep))
  const dst = path.join(build, 'src', name)
  assert.ok(dst.startsWith(build + path.sep))
  fs.mkdirSync(path.dirname(dst), { recursive: true })
  const bytes = fs.readFileSync(src)
  hash.update(name).update('\0').update(bytes)
  fs.writeFileSync(dst, bytes, { flag: 'wx' })
}
// 原页面和入口保持不变，CLI 的根 HTML 只用于载入 src/main.js。
fs.writeFileSync(path.join(build, 'index.html'), fs.readFileSync(path.join(build, 'src/index.html'), 'utf8')
  .replace('src="/main.js"', 'src="/src/main.js"'))
fs.writeFileSync(path.join(build, 'vite.config.js'), "const uni = require('@dcloudio/vite-plugin-uni').default\nmodule.exports={plugins:[uni()]}\n")
fs.copyFileSync(path.join(process.cwd(), 'package.json'), path.join(build, 'package.json'))
console.log(JSON.stringify({ build: path.basename(build), files: files.length, source: hash.digest('hex') }))
const p = spawnSync(process.execPath, [path.resolve('node_modules/@dcloudio/vite-plugin-uni/bin/uni.js'), 'build', '-p', 'h5'],
  { cwd: build, env: { ...env, UNI_INPUT_DIR: path.join(build, 'src'), UNI_CLI_CONTEXT: build,
    UNI_OUTPUT_DIR: path.join(build, 'dist'), UNI_CLI_PATH: process.cwd(), UNI_PLATFORM: 'h5',
    UNI_SKIP_VERIFY_VERSION: 'true', NODE_ENV: 'production', CI: 'true' }, windowsHide: true, stdio: 'inherit' })
assert.equal(p.status, 0)
assert.ok(fs.existsSync(path.join(build, 'dist/index.html')))
