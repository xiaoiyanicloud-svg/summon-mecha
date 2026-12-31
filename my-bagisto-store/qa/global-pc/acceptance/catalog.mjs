import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {randomUUID} from 'node:crypto'
import {spawnSync} from 'node:child_process'
import {run,qa,out,siteTest,emit,save,php,legacy,deploy,registration,sha,local,host,marketRegistration} from './run.mjs'
import {fixture,client,server,webBridge,choose} from './http.mjs'
const {reservePort,here}=await qa('lab')
const {prepareLegacy}=await qa('profile')
const {withHttp}=await qa('backend')
const {withWorkspace}=await qa('workspace')
const {regionalRuntime}=await qa('regional')
const {enroll,approval,provision,registrationFor,adminCall}=await qa('staff')
const {actors,desk,digest,intake,observe,proposal,publisher,session}=await qa('catalog-tools')
const {check,cursor,service,worker,normal}=await qa('catalog-bridge')
const {asOperator,withOperators,command,decision,listingBody,offerBody,marketState,record,supply}=await qa('market-tools')
const scope={INTL:['display','sale','delivery']}
const config={PC_CATALOG_MAX_AGE_SECONDS:'1800'}
const users=actors(), market='test-a',flags={...config,PC_CATALOG_MARKETS:'test-a',PC_PARTNER_MARKETS:'test-a'}
const snap=(t,step='observe')=>fixture(t,'catalog',step)
const linked=(row,id,base)=>({
  local_id:id,sku:'QA-LINK-'+id,source_sku_id:'QA-local-'+id,brand_id:base.brand,category_id:base.category,
  origin:row?'linked':'local_only',master_uuid:row?.master_uuid??null,release_version:row?.release_version??null,
  digest:row?.digest??null,version:0
})
function mapOne(t,item,expect='approved'){
  const request={region:'INTL',market,ref:randomUUID()}
  const pending=intake(t,{...request,mode:'submit',subject:users.localuser,item},null,config)
  const answer=intake(t,{...request,mode:'approve',subject:users.approver,digest:pending.digest},null,config)
  emit('mapping',{id:item.local_id,status:answer.status,reason:answer.reason,ref:answer.public_ref})
  assert.equal(answer.status,expect,String(answer.reason))
  return {...item,product_ref:answer.public_ref,request:request.ref,approval:pending.digest}
}
async function openDesk(t,old,work){
  return withWorkspace(t,(_,base)=>withOperators(t,base,old,operators=>work(base,operators)),true,(p,env)=>{
    p.catalog={...desk,local_review:true}
    p.market_policy={partners:{[market]:{read:true,register:true}},listings:{[market]:{read:true,write:true}},caps:{rent:['display']}}
    Object.assign(env,config)
  },'staff')
}
function receiver(t,old){
  const staff=provision(t,old.password,users)
  const modules=['catalog.versions','catalog.stream','catalog.local','catalog.assets','catalog.consumer','market.coverage','market.partners.intl','market.listings','catalog.aliases']
  const result=deploy(t,{...registration(t).pin,modules})
  for(const name of modules)assert.equal(result.modules[name],'installed')
  const common=['regional.enter','market.read','partner.read','catalog.master.read','catalog.local.read','listing.read','offer.read','listing.publish']
  for(const actor of ['localuser','approver']){
    const perms=actor==='localuser'?['partner.create','partner.record','partner.revoke','catalog.local.submit','listing.create',
        'offer.create','listing.localize','offer.source','listing.stop','offer.stop']:
        ['partner.review','partner.capability','catalog.local.approve','listing.withdraw','catalog.asset.accept','catalog.asset.verify','catalog.asset.freeze']
    const cmd=enroll(t,staff.users,users,actor,[...common,...perms])
    if(actor==='approver')cmd.approved_by=staff.users.supervisor
    approval(t,cmd)
  }
  const {areas}=php(t,'schema','partner-fixture.php',['seed'],{contract:randomUUID()}).values
  const base=observe(t,'local-seed',{fixture:[]})
  marketState(t,'seed')
  save('stock-before',snap(t,'stock'))
  return {areas,base}
}
async function listOne(t,old,base,areas,item,ordinal){
  const product_ref=item.product_ref
  const translations=Object.fromEntries(['zh','en','ja'].map(lang=>[lang,{
    ref:randomUUID(),title:item.master_uuid?{zh:'合成机型',en:'Test model',ja:'試験機'}[lang]:'QA name '+(lang==='zh'?'zh_CN':lang),
    description:{zh:'隔离验收样本',en:'QA sample',ja:'試験用'}[lang]+' '+item.local_id,
    seo_title:'QA '+lang+' '+item.local_id
  }]))
  const put=(mode,data,expected=null)=>record(t,command(t,users.localuser,mode,data),expected,'market',config)
  if(!ordinal)assert.equal(put('localize',{product_ref,translations:{zh:translations.zh,en:translations.en}},'VALIDATION_FAILED'),'VALIDATION_FAILED')
  const local=put('localize',{product_ref,translations})
  const source=await supply(t,base,old,users,{areas,product_ref:item.master_uuid||product_ref})
  source.product_ref=product_ref
  source.sku_code=item.sku
  put('source',source)
  let listing,offer
  await asOperator(t,base,old,'localuser',async ({post})=>{
    const body={...listingBody(product_ref,local.translation_refs),source:item.origin,link_ref:item.master_uuid}
    listing=await post('listings',body,201)
    assert.equal(listing.status,'draft')
    offer=await post('offers',offerBody(listing.ref,source),201)
    assert.equal(offer.status,'ready')
    if(!ordinal)assert.equal(await post('listings/'+listing.ref+'/publish',decision(2),403),'ACTION_DENIED')
  })
  await asOperator(t,base,old,'approver',async ({post})=>{
    const released=await post('listings/'+listing.ref+'/publish',decision(2),200)
    assert.equal(released.status,'published')
    emit('listed',{product_ref,id:item.local_id,version:released.version,listing:listing.ref,offer:offer.ref})
  })
}
const ids=items=>items.map(row=>row.public_id).sort()
async function buyer(api,items,phase,hidden){
  const get=client(api)
  const cats=await get('categories/tree')
  const brands=await get('brands')
  const list=await get('products')
  const expected=items.map(item=>item.product_ref).sort()
  const seen=ids(list.items)
  emit(phase+'-CA03',{expected,seen,revision:list.catalog_rev})
  assert.deepEqual(seen,expected)
  const data={phase,brands:brands.items,categories:cats.roots,list:list.items,details:[],related:[]}
  save('list-'+phase,list)
  assert.ok(brands.items.length===1&&cats.roots.length===1,'catalog facets')
  for(const item of items){
    const detail=await get('products/'+item.product_ref)
    assert.equal(detail.public_id,item.product_ref)
    assert.equal(detail.summary,'隔离验收样本 '+item.local_id)
    const related=await get('products/'+item.product_ref+'/related')
    assert.deepEqual(ids(related.items),expected.filter(ref=>ref!==item.product_ref))
    data.details.push(detail)
    data.related.push(ids(related.items))
  }
  if(hidden){
    assert.equal(await get('products/'+hidden,404),'NOT_FOUND')
    assert.equal(await get('products/'+hidden+'/related',404),'NOT_FOUND')
  }
  assert.doesNotMatch(JSON.stringify(data),/"(?:price|cost|stock|supplier_id|customer_id|source_key|master_uuid|private|quantity|inventory|seller_id|sku_code|admin_id)"\s*:/i)
  save('public-'+phase,data)
  const {phase:omit,...facts}=data
  return sha(JSON.stringify(facts))
}
async function browser(api,items,phase,hidden,site){
  const pages={catalog:true,services:{rent:true}}
  const seen=await webBridge({intl:api},pages,async(page,base)=>{
    await choose(page,base,market)
    await page.goto(base+'/products/?view=market',{waitUntil:'domcontentloaded'})
    try{
      await page.locator('#pc-content .pc-pager').waitFor()
      const rows=await page.locator('#pc-content a.pc-title').evaluateAll(nodes=>nodes.map(n=>n.id.replace(/^pc-product-/,'')))
      emit('chrome-'+phase,{rows})
      assert.deepEqual(rows.sort(),items.map(i=>i.product_ref).sort())
      await page.screenshot({path:path.join(out,phase+'.jpg'),type:'jpeg',quality:86,fullPage:true})
      const detail=items[0]
      await page.locator('#pc-product-'+detail.product_ref).click()
      await page.getByText('隔离验收样本 '+detail.local_id,{exact:true}).first().waitFor()
      if(hidden){
        await page.goto(base+'/products/'+hidden+'/?view=market')
        await page.getByText('此项目当前不可访问。',{exact:true}).first().waitFor()
        await page.screenshot({path:path.join(out,'withdrawn-detail.jpg'),type:'jpeg',quality:88})
      }
    }catch(e){
      await page.screenshot({path:path.join(out,'failure-'+phase+'.jpg'),type:'jpeg',quality:80})
      throw e
    }
  },fn=>fn(site))
  save('chrome-'+phase,seen)
}
const asset=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')
const inbound = (row,use='sale',prior=false)=>[row.master_uuid,row.release_version,row.digest,use,prior]
function query(t,checks,age=120) {
  const run=regionalRuntime(t,registration(t).pin)
  run.options.env.PC_CATALOG_MAX_AGE_SECONDS=String(age)
  const result=spawnSync('php',[...run.args,path.join(here,'catalog-access.php')],{
    ...run.options,input:JSON.stringify(checks),timeout:30000})
  const data=JSON.parse(result.stdout)
  assert.ok(result.status===0&&data.ok,JSON.stringify(data))
  return data.checks
}
function media(t,mode,release,tech,expected=null) {
  const {pin}=registration(t)
  const run=regionalRuntime(t,{...pin,role:'deploy',user:t.accounts.deploy.name},'deploy','deploy')
  const input=JSON.stringify({market:'test-a',region:'INTL',subject:users.approver,mode,master_uuid:release.master_uuid,
    version:1,digest:release.digest,asset_ref:tech.asset_ref,license_ref:tech.license_ref,purpose:'display',skill_asset_id:null})
  Object.assign(run.options.env,{PC_CATALOG_LOCAL_DESK:JSON.stringify({region:'INTL',market:'test-a',issuer:'qa-staff',environment:'testing'}),
    PC_CATALOG_ASSET_ACCEPT:'true',PC_CATALOG_ASSET_VERIFY:'true',PC_CATALOG_MAX_AGE_SECONDS:'1800',
    PC_CATALOG_INPUT_SHA256:digest(input),PC_CATALOG_ASSET_MAX_BYTES:'1048576'})
  const proc=spawnSync('php',[...run.args,path.join(here,'catalog-asset.php')],{...run.options,input,timeout:45000})
  const value=JSON.parse(proc.stdout)
  if(expected) {
    assert.equal(proc.status,1)
    assert.equal(value.code,expected)
    return value.code
  }
  assert.ok(proc.status===0&&value.ok,JSON.stringify(value))
  return value.result.status
}


async function exercise(cn,intl){
    const old=prepareLegacy(cn)
    const start=await legacy(cn,old)
    emit('old',start)
    publisher(cn,old.password,users,true)
    const {areas,base}=receiver(intl,old)
    emit('regional-modules',{zone:'INTL',partner:'test-a',areas:areas.length})
    const target='http://127.0.0.1:'+await reservePort()
    const profile={...registrationFor(cn,target),catalog:{...desk,publish:true,withdraw:true,caps:scope}}
    const approve=async work=>withHttp(cn,async origin=>{
      const base=origin+'/'+old.prefix
      return session(cn,base,old.password,'approver',async(page,h)=>{
        const post=(row,action,data)=>adminCall(page,base,'masters/'+row.master_uuid+'/'+action,
          'POST',data,action==='publish'?201:200,{...h,'Idempotency-Key':randomUUID()})
        await work(async item=>{
          const row=intake(cn,item)
          const record=await post(row,'publish',{version:row.version,draft_ref:row.draft_ref,digest:row.digest,
            approved_scope:item.data.scope,release_note:'QA recheck'})
          return {...record,digest:row.digest}
        },(row,uses=scope)=>post(row,'withdraw',{version:row.version,reason:'safety',scope:uses}),
        row=>adminCall(page,base,'masters/'+row.master_uuid,'GET',null,200,h))
      })
    },profile)
    const draft=()=>{
      const item=proposal(users.localuser)
      item.data.scope=scope
      return item
    }

    const a=draft(),b=draft(),picture=draft()
    b.data.technical.model_code='QA-X2'
    picture.kind='media'
    picture.data.scope={INTL:['display']}
    picture.data.technical={role:'public_media',mime:'image/png',asset_ref:randomUUID(),
      license_ref:randomUUID(),content_sha256:digest(asset)}
    const sync=async(scan=false)=>{
      let result
      await service(cn,async send=>{result=await worker(intl,normal(send),true,null,scan?{scan:randomUUID()}:{})})
      return result
    }
    let first,second,image
    await approve(async publish=>{first=await publish(a)})
    const one=await sync()
    assert.equal(one.changes.added,1)
    await approve(async publish=>{second=await publish(b);image=await publish(picture)})
    const delta=await sync()
    emit('delta',delta)
    assert.equal(delta.changes.added,2)
    assert.equal(delta.changes.cursor,3)
    const files=registration(intl).pin.resources.root
    fs.writeFileSync(path.join(files,'files','catalog-in-'+picture.data.technical.asset_ref),asset,{flag:'wx'})
    assert.equal(media(intl,'accept',image,picture.data.technical),'accepted')
    const invalid=query(intl,{onlyDisplay:inbound(image,'delivery'),bad:[first.master_uuid,1,'f'.repeat(64),'sale']})
    emit('denied',invalid)
    assert.deepEqual(invalid,{onlyDisplay:'LICENSE_DENIED',bad:'VERSION_CONFLICT'})
    const items=[mapOne(intl,linked(first,501,base)),mapOne(intl,linked(second,503,base)),mapOne(intl,linked(null,505,base))]
    mapOne(intl,linked(null,506,base),'quarantined')
    mapOne(intl,{...linked(first,504,base),digest:'e'.repeat(64)},'quarantined')
    const marker=check(intl)
    save('delta',marker)
    assert.equal(marker.links.length,3)
    assert.ok(marker.links.every(row=>row.state==='unlisted'))
    await server(intl,async api=>{
      const list=await client(api)('products')
      assert.equal(list.items.length,0)
      emit('zero-list',{count:list.items.length,links:marker.links})
    },{flags})
    const upstream=observe(cn,'stream')
    await openDesk(intl,old,async(base,ops)=>{
      await asOperator(intl,base,ops,'approver',async({read,post})=>{
        const view=await read('masters?source=local_only')
        assert.equal(view.items.length,1)
        const local=items[2]
        assert.equal(view.items[0].ref,local.product_ref)
        const denied=await post('masters/'+local.product_ref+'/publish',{version:1,draft_ref:local.request,digest:local.approval,
          approved_scope:{CN:['display']},release_note:'QA nonpublisher'},403)
        assert.equal(denied,'ACTION_DENIED')
        emit('local-only',{denied,attempts:1})
      })
      for(const [n,item] of items.entries())await listOne(intl,ops,base,areas,item,n)
    })
    assert.deepEqual(observe(cn,'stream'),upstream)
    assert.equal(observe(intl,'local-proof').sent,0)
    const show=async (phase,display,hidden)=>siteTest(ws=>server(intl,api=>browser(api,display,phase,hidden,ws),{origin:ws.base,flags}))
    const firstBuyer=await server(intl,async api=>{
      const hash=await buyer(api,items,'delta-check')
      const r=await client(api)('products?limit=1')
      assert.ok(r.next_cursor)
      const stale='products?limit=1&cursor='+encodeURIComponent(r.next_cursor)
      assert.equal(await client(api)(stale+'&sort=newest',409),'CURSOR_STALE')
      assert.equal(await client(api,'test-a','en')(stale,409),'CURSOR_STALE')
      const outside=await client(api,'test-b')('products',null,undefined,{raw:true})
      assert.ok([403,404,503].includes(outside.status))
      return {hash,stale}
    },{flags})
    await show('delta-check',items)
    const full=await sync(true)
    assert.equal(full.rescan.complete,true)
    assert.equal(full.rescan.added,0)
    assert.equal(full.rescan.cursor,3)
    assert.deepEqual(marker.inbox,check(intl).inbox)
    const same=await server(intl,api=>buyer(api,items,'rebuild'),{flags})
    assert.equal(same,firstBuyer.hash)
    emit('exact-equality',{incremental:firstBuyer.hash,full:same,scan:full.rescan})
    await show('rebuild',items)
    const selected=process.argv[5]==='second'?1:0
    const removed=items[selected]
    const left=items.filter((item,i)=>i!==selected)
    const before=snap(intl)
    await approve(async (_,withdraw,read)=>{
      assert.equal((await read(first)).receipts.INTL,'applied')
      await withdraw(selected?second:first)
      await withdraw(image,picture.data.scope)
    })
    const revoked=await sync()
    emit('withdraw',revoked)
    assert.equal(revoked.safety.added,2)
    const next=snap(intl)
    save('before-withdraw',before)
    save('after-withdraw',next)
    for(const key of ['flat','stock','orders'])assert.deepEqual(next[key],before[key])
    assert.equal(next.identity.find(row=>row.local_id===removed.local_id).state,'withdrawn')
    assert.equal(media(intl,'verify',image,picture.data.technical,'ASSET_FROZEN'),'ASSET_FROZEN')
    assert.equal(query(intl,{old:inbound(selected?second:first,'sale',true)}).old,'RELEASE_INACTIVE')
    await server(intl,async api=>{
      const hidden=await buyer(api,left,'withdrawn',removed.product_ref)
      const code=await client(api)(firstBuyer.stale,409)
      assert.equal(code,'CURSOR_STALE')
      const replay=await sync(true)
      assert.equal(replay.rescan.added,0)
      assert.equal(await buyer(api,left,'replay',removed.product_ref),hidden)
      emit('replay',{code,removed:removed.product_ref,remaining:left.map(x=>x.product_ref),hash:hidden,replayed:replay.rescan})
    },{flags})
    await show('withdrawn',left,removed.product_ref)
    const end=check(intl)
    save('final',end)
    assert.equal(end.inbox.length,5)
    await server(intl,async api=>{
      const r=await client(api)('products',null,undefined,{raw:true})
      emit('closed-catalog',{status:r.status,code:r.json.error?.code})
      assert.ok([403,404,503].includes(r.status)&&!r.json.data)
    })
    const rollback=await legacy(cn,old)
    assert.deepEqual(rollback,start)
    emit('old-replay',rollback)
}
await run(exercise)
