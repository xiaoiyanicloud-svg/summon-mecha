import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { cleanEnv, probe } from './lab.mjs'

// 仅适用一次性实验副本。核对旧提交整个应用清单，旧版没有的文件保存在同批隔离区。
const ref = '6cd1754724e56af448fe1ff84e3c387c2480d4c2'
const scope = ['app', 'bootstrap', 'config', 'database', 'lang', 'packages', 'public',
  'resources', 'routes', 'tests', 'composer.json', 'composer.lock', 'artisan', 'phpunit.xml']
const gitId = b => createHash('sha1').update('blob ' + b.length + '\0').update(b).digest('hex')

export function previous(t, source) {
  assert.ok(probe(t).ok)
  assert.equal(fs.realpathSync(t.dir), path.join(t.root, t.region))
  assert.equal(fs.realpathSync(t.app), path.join(t.dir, 'app'))
  assert.equal(fs.readFileSync(path.join(t.root, '.batch'), 'utf8'), t.batch)
  const git = (...args) => execFileSync('git', args, {
    cwd: fs.realpathSync(source), env: cleanEnv(), maxBuffer: 32e6, windowsHide: true, timeout: 30000
  })
  const tree = git('ls-tree', '-r', '-z', ref, '--', ...scope).toString().split('\0').filter(Boolean)
  const expected = new Map()
  for (const item of tree) {
    const [, id, name] = item.match(/^100(?:644|755) blob ([0-9a-f]{40})\t(.+)$/) ?? []
    assert.ok(name && !path.isAbsolute(name))
    if (/^(?:public\/storage|bootstrap\/cache)(\/|$)/.test(name)) continue
    assert.doesNotMatch(name, /(?:^|\/)(?:\.\.|\.env(?:\.|$))|[\\:]|\.(?:sqlite|sql|pem|key|pfx|p12)$/i)
    expected.set(name, id)
  }
  assert.ok(expected.has('composer.lock') && expected.has('bootstrap/app.php') && expected.has('artisan'))
  const live = []
  function scan(name) {
    if (name === 'public/storage' || name === 'bootstrap/cache') return
    const abs = path.join(t.app, name)
    if (!fs.existsSync(abs)) return
    const stat = fs.lstatSync(abs)
    assert.ok(!stat.isSymbolicLink() && fs.realpathSync(abs).startsWith(t.app + path.sep))
    if (stat.isDirectory()) {
      for (const child of fs.readdirSync(abs)) scan(name + '/' + child)
    } else {
      assert.ok(stat.isFile() && stat.nlink === 1)
      live.push(name)
    }
  }
  const held = path.join(t.dir, 'hold-new')
  fs.mkdirSync(held)
  function shelve(name) {
    const src = path.join(t.app, name)
    const dest = path.join(held, name)
    assert.ok(fs.realpathSync(src).startsWith(t.app + path.sep) && fs.lstatSync(src).isFile())
    fs.mkdirSync(path.dirname(dest), { recursive: true })
    assert.ok(fs.realpathSync(path.dirname(dest)).startsWith(held + path.sep) && !fs.existsSync(dest))
    fs.renameSync(src, dest)
  }
  for (const dir of scope) scan(dir)
  const added = live.filter(x => !expected.has(x))
  for (const name of added) shelve(name)
  const cache = fs.readdirSync(path.join(t.app, 'bootstrap/cache'))
  for (const name of cache) {
    assert.match(name, /^(?:packages|services)\.php$/)
    shelve('bootstrap/cache/' + name)
  }
  const replaced = []
  let checkoutEol = 0
  for (const [name, id] of expected) {
    const dst = path.join(t.app, name)
    assert.ok(dst.startsWith(t.app + path.sep))
    if (fs.existsSync(dst)) {
      const content = fs.readFileSync(dst)
      if (gitId(content) === id) continue
      if (!content.includes(0) && gitId(Buffer.from(content.toString('latin1').replaceAll('\r\n', '\n'), 'latin1')) === id) {
        checkoutEol++
        continue
      }
      assert.ok(!['composer.json', 'composer.lock'].includes(name), 'install the previous dependency set first')
      shelve(name)
    }
    const original = git('cat-file', 'blob', id)
    fs.mkdirSync(path.dirname(dst), { recursive: true })
    assert.ok(fs.realpathSync(path.dirname(dst)).startsWith(t.app + path.sep))
    fs.writeFileSync(dst, original, { flag: 'wx' })
    assert.equal(gitId(fs.readFileSync(dst)), id)
    replaced.push(name)
  }
  live.length = 0
  for (const dir of scope) scan(dir)
  assert.deepEqual(live.sort(), [...expected.keys()].sort())
  assert.ok(probe(t).ok)
  return { ref, files: expected.size, checkoutEol, replaced, added, regeneratedManifests: cache,
    dependencyLock: expected.get('composer.lock') }
}
