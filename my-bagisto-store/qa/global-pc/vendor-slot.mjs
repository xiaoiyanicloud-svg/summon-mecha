import assert from 'node:assert/strict'
import { createHash, randomBytes } from 'node:crypto'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

// 可选的单机批次间周转。两个区域各占一个实体副本，绝不链接工作树或另一区。
const temp = fs.realpathSync(tmpdir())
const zones = ['cn', 'intl']
function directory(root) {
  assert.equal(fs.realpathSync(root), root)
  const st = fs.lstatSync(root)
  assert.ok(st.isDirectory() && !st.isSymbolicLink())
  return root
}

function localFile(file) {
  const st = fs.lstatSync(file)
  assert.ok(st.isFile() && !st.isSymbolicLink() && st.nlink === 1)
  return fs.readFileSync(file)
}

export function fingerprint(root, source = false) {
  const digest = createHash('sha256')
  const walk = (base, key) => {
    for (const name of fs.readdirSync(base).sort()) {
      if (source && /^\.env($|\.)/.test(name)) continue
      assert.ok(!/^\.env($|\.)/.test(name))
      const full = path.join(base, name)
      const st = fs.lstatSync(full)
      assert.ok(!st.isSymbolicLink())
      const relative = key + '/' + name
      if (st.isDirectory()) {
        digest.update('dir\0' + relative + '\0')
        walk(full, relative)
      } else {
        assert.ok(st.isFile() && (source || st.nlink === 1))
        digest.update('file\0' + relative + '\0' + st.size + '\0').update(fs.readFileSync(full))
      }
    }
  }
  walk(directory(root), '')
  return digest.digest('hex')
}

function area(key) {
  assert.match(key, /^[0-9a-f]{32}$/)
  const root = path.join(temp, 'sm-qa-vendor-' + key)
  assert.equal(path.dirname(root), temp)
  return root
}

function check(key, batch) {
  const root = directory(area(key))
  const owner = JSON.parse(localFile(path.join(root, '.owner')))
  assert.equal(owner.key, key)
  assert.match(owner.digest, /^[a-f0-9]{64}$/)
  if (batch) {
    assert.match(batch, /^[0-9a-f]{32}$/)
    assert.equal(localFile(path.join(root, '.lease')).toString(), batch)
  }
  return { root, digest:owner.digest }
}

function slot(t) {
  const { root, digest } = check(t.vendorKey, t.batch)
  assert.ok(zones.includes(t.region))
  assert.equal(path.dirname(directory(t.root)), temp)
  assert.match(path.basename(t.root), /^summon-pc-[a-zA-Z0-9_-]+$/)
  assert.equal(localFile(path.join(t.root, '.batch')).toString(), t.batch)
  const zone = directory(path.join(t.root, t.region))
  assert.equal(directory(t.app), path.join(zone, 'app'))
  return { digest, held:path.join(root, t.region), destination:path.join(t.app, 'vendor') }
}

export function reserveDependencies(pair) {
  const key = process.env.PC_QA_VENDOR_SLOT
  if (!key) return
  assert.deepEqual(pair.map(t => t.region), zones)
  const { root } = check(key)
  fs.writeFileSync(path.join(root, '.lease'), pair[0].batch, { flag:'wx', mode:0o600 })
  for (const t of pair) t.vendorKey = key
}

export function useDependencies(t, source) {
  if (!t.vendorKey) return false
  const { held, destination, digest } = slot(t)
  // 源依赖变化或残留额外文件一律拒绝。首次仍从原 vendor 复制，不回写它。
  assert.equal(fingerprint(source,true),digest,'VENDOR_SOURCE_CHANGED')
  assert.ok(!fs.existsSync(destination))
  if (!fs.existsSync(held)) return false
  assert.equal(fingerprint(held),digest,'VENDOR_COPY_CHANGED')
  fs.renameSync(held, destination)
  return true
}

export function checkDependencies(t) {
  if (!t.vendorKey) return
  const { destination, digest } = slot(t)
  assert.equal(fingerprint(destination),digest,'VENDOR_COPY_CHANGED')
}

export function returnDependencies(pair) {
  if (!pair[0]?.vendorKey) return
  const { root } = check(pair[0].vendorKey, pair[0].batch)
  try {
    for (const t of pair) {
      assert.equal(t.vendorKey,pair[0].vendorKey)
      const { held, destination, digest } = slot(t)
      if (!fs.existsSync(destination)) continue
      assert.ok(!fs.existsSync(held))
      assert.equal(fingerprint(destination),digest,'VENDOR_AFTER_RUN_CHANGED')
      fs.renameSync(destination, held)
    }
  } finally {
    fs.unlinkSync(path.join(root,'.lease'))
  }
}

function create(source) {
  const key = randomBytes(16).toString('hex')
  const digest = fingerprint(path.join(fs.realpathSync(source),'vendor'),true)
  const root = area(key)
  fs.mkdirSync(root,{mode:0o700})
  fs.writeFileSync(path.join(directory(root),'.owner'),JSON.stringify({key,digest}),{flag:'wx',mode:0o600})
  console.log(key)
}

function dispose(key) {
  const { root, digest } = check(key)
  const lease = path.join(root,'.lease')
  fs.writeFileSync(lease,'disposal',{flag:'wx',mode:0o600})
  try {
    const allowed = ['.owner','.lease',...zones]
    assert.ok(fs.readdirSync(root).every(name => allowed.includes(name)))
    for (const zone of zones) {
      const folder = path.join(root,zone)
      if (!fs.existsSync(folder)) continue
      assert.equal(path.dirname(directory(folder)),directory(root))
      assert.equal(fingerprint(folder),digest,'VENDOR_UNEXPECTED_FILE')
      fs.rmSync(folder,{recursive:true,maxRetries:0})
    }
  } finally {
    fs.unlinkSync(lease)
  }
  fs.unlinkSync(path.join(root,'.owner'))
  fs.rmdirSync(root)
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const [action, value] = process.argv.slice(2)
  if (action === 'create') create(value)
  else if (action === 'dispose') dispose(value)
  else throw new Error('VENDOR_SLOT_COMMAND')
}
