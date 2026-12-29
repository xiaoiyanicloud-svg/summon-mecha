import fs from 'node:fs'
import { basename, join, resolve } from 'node:path'
import { withLab } from './lab.mjs'
import { copyBackend, php } from './backend.mjs'
import { mobile } from './mobile.mjs'
import { h5 } from './h5.mjs'
import { pest, shopSuite } from './pest.mjs'

if (process.argv.length !== 5) throw new Error('提供 B 源码根、当批 H5 dist 和证据父目录')
const [source, build, output] = process.argv.slice(2).map(f => resolve(f))
const evidence = fs.mkdtempSync(join(output, 'mobile-'))
console.log('evidence', basename(evidence))
const save = (name, data) => fs.writeFileSync(join(evidence, name + '.json'), JSON.stringify(data, null, 2) + '\n', { flag: 'wx' })

await withLab(async ([cn]) => {
  const tracked = copyBackend(cn, source)
  const migration = php(cn, 'schema', 'migrate.php')
  console.log('baseline', migration.migrations, migration.durationMs, tracked)
  save('old-schema', migration)
  const result = await mobile(cn, async args => {
    try {
      const report = await h5(build, evidence, args)
      console.log('h5', JSON.stringify(report))
      save('h5', report)
      if (report.errors.length || report.api.some(([, path, status]) =>
        status >= 500 && !(path === '/api/accessory-catalog/search' && status === 503))) process.exitCode = 1
    } catch (e) {
      console.log('browser failure', e.message.split('\n')[0], e.stack.match(/h5\.mjs:\d+/)?.[0])
      process.exitCode = 1
    }
  })
  save('http', result)
  if (result.failures.length) process.exitCode = 1
  const tests = pest(cn, shopSuite)
  save('pest', tests)
  if (tests.status !== 0 || !tests.summary.some(s => s.startsWith('Tests:'))) process.exitCode = 1
})
