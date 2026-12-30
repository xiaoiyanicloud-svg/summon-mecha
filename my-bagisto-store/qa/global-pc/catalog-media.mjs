import assert from 'node:assert/strict'
import path from 'node:path'
import { pathToFileURL } from 'node:url'

const [site] = process.argv.slice(2)
const { withWebsite } = await import(pathToFileURL(path.resolve(site, '_tools/global-pc-lab.mjs')))
await withWebsite(async lab => {
  lab.verify()
  await lab.start()
  const report = []
  const check = async (method, url, status) => {
    const res = await fetch(lab.base + '/media/main' + url, { method, redirect:'manual' })
    const body = await res.text()
    assert.equal(res.status,status,method+' '+url)
    assert.doesNotMatch(body,/skill_asset|catalog-object|asset_ref|customer|token|sha256/i)
    assert.doesNotMatch(res.headers.get('content-type') ?? '',/image|octet-stream|application\/zip/)
    report.push([method,url,status])
  }
  const exercise = async () => {
    await check('GET','/private/catalog-object-test',403)
    await check('HEAD','/skill-assets/finished-package',403)
    await check('GET','/files/catalog-in-test',403)
    await check('GET','/media/%2e%2e%2fprivate%2fpackage',400)
    await check('POST','/media/file',405)
    await check('GET','/media/missing.png',302)
  }
  await exercise()
  await lab.restart()
  await exercise()
  assert.deepEqual(lab.hits.filter(x=>x!=='/probe'),['/media/missing.png','/media/missing.png'])
  console.log(JSON.stringify({requests:report,hits:lab.hits}))
},site)
