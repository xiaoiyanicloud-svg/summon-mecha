import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { cleanEnv } from './lab.mjs'

const [origin, output] = process.argv.slice(2)
const source = fs.realpathSync(origin)
const directory = fs.mkdtempSync(path.join(fs.realpathSync(output), 'website-'))
const site = path.join(directory, 'source')
const options = { cwd: source, env: cleanEnv(), windowsHide: true, encoding: 'utf8', maxBuffer: 4e6 }
const git = (...args) => execFileSync('git', ['--no-optional-locks', ...args], options)
const tracked = git('ls-files', '-z').split('\0').filter(Boolean)
const images = git('ls-files', '--others', '--exclude-standard', '-z', '--', 'assets/img/pc-catalog/')
  .split('\0').filter(Boolean)

assert.ok(tracked.includes('server/index.js') && tracked.includes('_tools/package-static.mjs'))
assert.ok(images.every(name => /^assets\/img\/pc-catalog\/[a-z0-9-]+\.(?:avif|jpe?g|png|webp)$/.test(name)))
const files = [...new Set([...tracked, ...images])].sort()
const sha = bytes => createHash('sha256').update(bytes).digest('hex')
const manifest = {}
const safe = name => !/^(?:\.git|dist|node_modules|server\/data)(?:\/|$)|(?:^|\/)\.(?:\.|env(?!\.example$))(?:[^/]*)(?:\/|$)|\.(?:pem|key|p12|pfx|sqlite|sql|jsonl)$/i.test(name)
for (const name of files) {
  assert.ok(safe(name), 'Unexpected source path ' + name)
  const input = path.join(source, name)
  const destination = path.join(site, name)
  assert.ok(destination.startsWith(site + path.sep) && fs.realpathSync(input).startsWith(source + path.sep)
    && fs.lstatSync(input).isFile(), name)
  fs.mkdirSync(path.dirname(destination), { recursive: true })
  const bytes = fs.readFileSync(input)
  fs.writeFileSync(destination, bytes, { flag: 'wx' })
  manifest[name] = sha(bytes)
}
const info = { revision: git('rev-parse', 'HEAD').trim(), branch: git('branch', '--show-current').trim(),
  source, site, files, untrackedImages: images, sha256: manifest }
fs.writeFileSync(path.join(directory, 'source.json'), JSON.stringify(info, null, 2) + '\n', { flag: 'wx' })
console.log(JSON.stringify({ site, revision: info.revision, count: files.length, untrackedImages: images.length }))
