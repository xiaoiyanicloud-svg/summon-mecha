import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {run,siteTest,qa,source,emit,save,php,legacy,deploy,registration,install,marketRegistration,host,withRegion,local,takeOffline} from './run.mjs'
const {portalReplay,closedSite}=await qa('portals')
const {mobile}=await qa('mobile')
const {compareMobile}=await qa('compare-mobile')
const {boundary}=await qa('entry')
const {withHttp}=await qa('backend')
const expected=JSON.parse(fs.readFileSync(path.resolve(source,'../docs/global-pc/evidence/mobile/http.json')))
await siteTest(async ws=>{
  await ws.start()
  const closed=await closedSite(ws.base)
  save('site-closed',closed)
  emit('closed-site',{pages:closed.checks.length,regional:closed.requests.length})
})
await run(async (cn,intl)=>{
  const audit=path.join(cn.app,'storage/framework/qa-legacy-queries')
  fs.writeFileSync(audit,'',{flag:'wx'})
  let old
  const now=await mobile(cn,async ({credentials,product,guest,guestOrder})=>{
    const {password}=credentials
    const {prefix}=php(cn,'app','admin.php',[],{password,guestOrder})
    old={password,prefix,product,guest,guestOrder}
  })
  save('mobile',now)
  const delta=compareMobile(expected,now)
  emit('mobile-comparison',{count:now.results.length,delta})
  assert.deepEqual(delta,[])
  const before=await legacy(cn,old)
  emit('closed-before',before)
  const trace=stage=>{
    const text=fs.readFileSync(audit,'utf8')
    emit(stage,{queries:text.length,unexpected:text.replaceAll('.','').length})
    assert.match(text,/^\.+$/)
  }
  trace('legacy-before')
  await withHttp(cn,async origin=>{
    const reply=await fetch(origin+'/pc-api/v1/markets',{redirect:'manual',headers:{Accept:'application/json'}})
    await reply.arrayBuffer()
    emit('legacy-new-route',reply.status)
    assert.equal(reply.status,404)
  })
  const pre=marketRegistration(intl)
  await withRegion(intl,pre,async({inspect})=>{
    const status=(await inspect()).status
    emit('unmigrated',status)
    assert.equal(status,503)
  })
  const refs={}
  const portals=await portalReplay(cn,old,()=>{
    for(const t of [cn,intl]){
      const dictionary=t===intl?{locales:['en','ja','zh_CN'],currencies:['USD','JPY']}:null
      assert.equal(deploy(t,registration(t).pin,dictionary).applied,true)
      refs[t.region]=php(t,'schema','entry-fixture.php').refs
      install(t,true)
    }
  })
  save('portals',portals)
  const compare=async stage=>{
    const after=await legacy(cn,old)
    emit(stage,after)
    assert.deepEqual(after,before)
    trace(stage+'-trace')
  }
  await compare('closed-extended')
  await siteTest(async ws=>{
    await ws.start()
    const result=await closedSite(ws.base)
    save('site-extended',result)
    assert.deepEqual(result,JSON.parse(fs.readFileSync(path.join(process.argv[4],'site-closed.json'))))
  })
  const origin='https://store.example.invalid'
  for(const t of [cn,intl]){
    const config=marketRegistration(t,origin)
    await withRegion(t,config,async({port,inspect})=>{
      assert.equal((await inspect()).status,200)
      const data=await boundary(t,port,origin,refs[t.region])
      save('boundary-'+t.region,data)
      emit('boundary-'+t.region,{keys:Object.keys(data).length,markets:Object.keys(refs[t.region])})
    })
    await withRegion(t,config,async({port})=>{
      const status=(await local(port,'/pc-api/v1/markets',{Host:host(t)})).status
      emit('off-'+t.region,status)
      assert.equal(status,404)
    },false)
  }
  await takeOffline(intl)
  await compare('international-offline')
  await withRegion(cn,marketRegistration(cn,origin),async({port})=>{
    const status=(await local(port,'/pc-api/v1/test-cn/context',{Host:host(cn)})).status
    emit('cn-independent',status)
    assert.equal(status,200)
  })
  await compare('rollback')
})
