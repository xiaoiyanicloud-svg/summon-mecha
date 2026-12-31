import assert from 'node:assert/strict'
import path from 'node:path'
import fs from 'node:fs'
import {run,legacy,qa,siteTest,emit,save,safeError} from './run.mjs'
import {server,webBridge} from './http.mjs'
import {visible,flags,flows,langs,prefix,service} from './visible-catalog.mjs'
import {matrix,open,shot} from './entry-checks.mjs'

async function toggle(ws,page,base){
  const file=path.join(ws.data,'pc-gateway.json')
  assert.ok(fs.lstatSync(file).isFile())
  const backup=fs.readFileSync(file)
  const map=JSON.parse(backup)
  assert.equal(map.origin,base)
  assert.ok(map.targets.every(t=>t.origin===ws.mockURL))
  const results=[]
  async function expect(lang,flowsOn){
    const url=prefix(lang)+'/'
    await open(page,base,url)
    const enabled=await page.locator('a[data-pc-flow]').evaluateAll(links=>links.map(a=>a.dataset.pcFlow))
    assert.deepEqual([...enabled].sort(),[...flowsOn].sort())
    const inactive=await page.locator('button.dir-btn--service[data-flow="support"]').count()
    assert.equal(inactive,flowsOn.length===6?0:1)
    const direct=await page.goto(base+service(lang,'support'),{waitUntil:'domcontentloaded'})
    results.push({lang,enabled,inactive,direct:direct.status()})
    assert.equal(direct.status(),inactive?404:200)
    await open(page,base,service(lang,'rent'))
  }
  try{
    map.pages.services.support=false
    fs.writeFileSync(file,JSON.stringify(map))
    for(const lang of langs)await expect(lang,flows.filter(f=>f!=='support'))
  }finally{fs.writeFileSync(file,backup);emit('single-service-disabled',results)}
  for(const lang of langs)await expect(lang,flows)
  emit('restored-service',results.slice(3))
}

await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const before=await legacy(cn,old)
  const failures=[]
  const step=async(label,work)=>{
    try{await work();emit('checked',label)}
    catch(e){emit('failure-'+label,safeError(e));failures.push(e)}
  }
  try{
    if(process.argv.includes('installer'))await step('install-protection',async()=>{
      const {installation}=await import('./installer-test.mjs')
      installation(cn)
    })
    const products={cn:await visible(cn,old),intl:await visible(intl,old)}
    const pages={catalog:true,services:Object.fromEntries(flows.map(flow=>[flow,true]))}
    const result=await siteTest(ws=>server(cn,left=>server(intl,right=>webBridge({cn:left,intl:right},pages,
      async(page,base,log,context)=>{
        try{
          await step('entry-matrix',()=>matrix(page,base,products,log))
          await step('distribution',async()=>{const {triplet}=await import('./triplet.mjs');await triplet(ws)})
          await step('toggle',()=>toggle(ws,page,base))
          if(process.argv.includes('responsive')){
            const {responsive}=await import('./responsive.mjs')
            await step('layout',()=>responsive(page,base,products,log,context))
          }
        }finally{
          save('market-all-requests',log)
        }
      },fn=>fn(ws)),{origin:ws.base,flags:flags(intl)}),{origin:ws.base,flags:flags(cn)}))
    emit('matrix-browser',{browser:result.browser,blocked:result.blocked.length,responses:result.log.length})
  }finally{
    assert.deepEqual(before,await legacy(cn,old))
    emit('matrix-baseline',before)
  }
  if(failures.length)throw new AggregateError(failures,'site matrix failed')
})
