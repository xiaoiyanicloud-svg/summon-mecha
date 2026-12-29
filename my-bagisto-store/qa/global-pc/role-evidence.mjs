import assert from 'node:assert/strict'
import fs from 'node:fs'
import { basename, join, resolve } from 'node:path'
import { here, withLab } from './lab.mjs'
import { copyBackend, php } from './backend.mjs'
import { pest } from './pest.mjs'

const [source, parent] = process.argv.slice(2).map(x => resolve(x))
const dir = fs.mkdtempSync(join(parent, 'role-'))
console.log('evidence', basename(dir))
await withLab(async ([cn]) => {
  copyBackend(cn, source)
  const schema = php(cn, 'schema', 'migrate.php')
  const suite = 'Admin/tests/Feature/Settings/LegacyRoleEvidenceTest.php'
  fs.copyFileSync(join(here, 'role-evidence.php'), join(cn.app, 'packages/Webkul', suite), fs.constants.COPYFILE_EXCL)
  const result = pest(cn, [suite])
  const after = php(cn, 'app', 'admin.php')
  fs.writeFileSync(join(dir, 'role.json'), JSON.stringify({ version: schema.version,
    tests: result, actorsAfterRollback: after.actors }, null, 2) + '\n', { flag: 'wx' })
  assert.ok(result.status === 0 && result.summary.some(s => /^Tests:\s+4 passed/.test(s)))
  assert.equal(after.actors, 0)
})
