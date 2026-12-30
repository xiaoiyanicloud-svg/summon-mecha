import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, takeOffline, reservePort } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { withHttp } from './backend.mjs'
import { deploy, legacy, registration } from './regional.mjs'
import { withWorkspace } from './workspace.mjs'
import { local, region, registrationFor, adminCall } from './staff.mjs'
import { actors, digest, failure, intake, observe, proposal, publisher, session } from './catalog-tools.mjs'

const [source, output, ...manifest]=process.argv.slice(2)
const dir=fs.mkdtempSync(path.join(fs.realpathSync(output),'links-'))
console.log('evidence',path.basename(dir))
const users=actors()
const report={ refusal:{}, quarantine:{}, regions:{}, browser:{} }
const canonical = value => !value || typeof value!=='object' ? value : Array.isArray(value) ? value.map(canonical)
  : Object.fromEntries(Object.keys(value).sort().map(k=>[k,canonical(value[k])]))
// 这里只模拟已核验的本区版本数据形状。传输、签名、乱序和真实消费独立验收。
function specimen(type) {
  const item=proposal(users.localuser)
  const uuid=randomUUID()
  // 与 MasterPayload::scope 的发布顺序一致，另保留未规范化的反例。
  if (type!=='unsorted') item.data.scope.CN=['display','sale']
  if (type==='missing') delete item.data.titles.ja
  if (type==='wrong-zone') item.data.scope={CN:['display']}
  const payload=JSON.stringify(canonical({ ...item.data,master_uuid:uuid,kind:'model',version:1,schema:1 }))
  return { uuid, payload, actor:randomUUID(),event:randomUUID(),digest:type==='corrupt'?'a'.repeat(64):digest(payload) }
}
const fixture=['ok','missing','wrong-zone','corrupt','unsorted'].map(specimen)
const review = (t,row,actor=users.approver) => ({ mode:'approve',region:region(t),market:local(t),
  subject:actor,ref:row.ref,digest:row.digest })
const submit = (t,item) => ({ mode:'submit',region:region(t),market:local(t),
  subject:users.localuser,ref:randomUUID(),item })
function candidate(t,id,idx=0) {
  const data=report.regions[t.region].before
  const release=fixture[idx]
  return {local_id:id,sku:'QA-LINK-'+id,source_sku_id:'site-'+id,version:0,brand_id:data.brand,
    category_id:data.category,origin:release?'linked':'local_only',master_uuid:release?.uuid??null,
    digest:release?.digest??null,release_version:release?1:null}
}
function approve(t,item,expected='approved') {
  const row=intake(t,submit(t,item))
  const result=intake(t,review(t,row))
  assert.equal(result.status,expected, 'local #'+item.local_id+' '+String(result.reason))
  return result
}

await withLab(async ([cn,intl])=>{
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const old=prepareLegacy(cn)
    report.closed=await legacy(cn,old)
    for (const t of [cn,intl]) {
      publisher(t,old.password,users,false,true)
      const modules=t===cn?['catalog.local']:['catalog.versions','catalog.local']
      const pin={...registration(t).pin,modules}
      for (const status of ['installed','verified'])assert.equal(deploy(t,pin).modules['catalog.local'],status)
      report.regions[t.region]={before:observe(t,'local-seed',{fixture})}
    }
    console.log('catalog prepared')
    const request=submit(cn,candidate(cn,501))
    const declined=(title,t,input,env={})=>{report.refusal[title]=intake(t,input,'ACTION_DENIED',env)}
    declined('wrongRegion',intl,request)
    declined('noAuth',cn,{...request,subject:users.supervisor})
    declined('importOff',cn,request,{PC_CATALOG_IMPORT:'false'})
    const staged=intake(cn,request)
    assert.deepEqual(intake(cn,request),{...staged,replayed:true})
    declined('self',cn,review(cn,staged,users.localuser))
    report.refusal.changed=intake(cn,{...request,item:candidate(cn,502)},'IDEMPOTENCY_CONFLICT')
    report.refusal.wrongDigest=intake(cn,{...review(cn,staged),digest:'b'.repeat(64)},'VERSION_CONFLICT')
    const answer=intake(cn,review(cn,staged))
    assert.equal(answer.status,'approved','CN '+answer.reason)
    const repeat=intake(cn,review(cn,staged))
    assert.ok(repeat.replayed && repeat.public_ref===answer.public_ref)
    const a=approve(intl,candidate(intl,501))
    const b=approve(intl,candidate(intl,502))
    const unique=approve(intl,candidate(intl,503,-1))
    assert.equal(new Set([a,b,unique,answer].map(x=>x.public_ref)).size,4)
    console.log('branches accepted')
    const quarantine=(name,item,why)=>{
      const value=approve(intl,item,'quarantined')
      assert.equal(value.reason,why,name)
      assert.equal(value.public_ref,null)
      report.quarantine[name]=why
    }
    quarantine('missing',candidate(intl,504,1),'VALIDATION_FAILED')
    quarantine('zone',candidate(intl,504,2),'ACTION_DENIED')
    quarantine('hash',candidate(intl,505,3),'VERSION_CONFLICT')
    quarantine('unsorted',candidate(intl,504,4),'VERSION_CONFLICT')
    quarantine('translation',candidate(intl,506,-1),'VALIDATION_FAILED')
    quarantine('channel',candidate(intl,507),'NOT_VISIBLE')
    quarantine('category',{...candidate(intl,504),category_id:999999},'NOT_VISIBLE')
    quarantine('brand',{...candidate(intl,504),brand_id:999999},'STATE_CONFLICT')
    quarantine('replacement',{...candidate(intl,501,-1),version:1},'STATE_CONFLICT')
    quarantine('overwrite',{...candidate(intl,503),version:1},'STATE_CONFLICT')
    report.intlMarker=observe(intl,'withdraw-marker').links
    quarantine('withdrawn',{...candidate(intl,502),version:2},'STATE_CONFLICT')
    for(const t of [cn,intl]) {
      const data=report.regions[t.region]
      data.after=observe(t,'local-proof')
      assert.deepEqual(data.after.local,data.before.local)
      assert.deepEqual(data.after.edges,data.before.edges)
      assert.equal(data.after.sent,0)
      assert.equal(data.after.releases,fixture.length)
      assert.equal(data.after.links.length,t===cn?1:3)
      assert.equal(data.after.links[0].state,'unlisted')
      assert.equal(data.after.links[0].master_uuid,fixture[0].uuid)
    }
    assert.deepEqual(report.intlMarker,report.regions.intl.after.links)
    assert.equal(report.intlMarker[1].withdrawn_version,2)
    assert.equal(report.intlMarker[2].origin,'local_only')
    assert.equal(report.intlMarker[2].master_uuid,null)
    const readAt=async (t,base) => {
      report.browser[t.region]=await session(t,base,old.password,'approver',async(page,h)=>{
        const read=(url,status=200,extra={})=>adminCall(page,base,'masters'+url,'GET',null,status,{...h,...extra})
        const items=await read('?source=linked&sort=oldest')
        assert.equal(items.items.length,t===cn?1:2)
        assert.equal(items.items[0].source_sku_id,'site-501')
        const other=t===cn?a:answer
        assert.equal(await read('/'+other.public_ref+'?source=linked',404),'NOT_FOUND')
        assert.equal(await read('?source=linked',403,{'X-Admin-Market':'test-b'}),'ACTION_DENIED')
        const localOnly=await read('?source=local_only')
        assert.equal(localOnly.items.length,t===cn?0:1)
        if(t===intl) {
          assert.ok(items.items[1].needs_review)
          assert.equal(localOnly.items[0].ref,unique.public_ref)
          const page1=await read('?source=linked&limit=1')
          const page2=await read('?source=linked&limit=1&cursor='+encodeURIComponent(page1.next_cursor))
          assert.equal(page2.next_cursor,null)
          assert.notEqual(page1.items[0].ref,page2.items[0].ref)
        }
        assert.doesNotMatch(JSON.stringify([items,localOnly]),/price|local_id|customer|admin_id|reviewer|inventory/)
      })
    }
    const catalog={local_review:true}
    await withWorkspace(intl,(_,base)=>readAt(intl,base),true,p=>{p.catalog=catalog},'staff')
    await takeOffline(intl)
    const foreign='http://127.0.0.1:'+await reservePort()
    await withHttp(cn,site=>readAt(cn,site+'/'+old.prefix),{...registrationFor(cn,foreign),catalog})
    const prior=observe(cn,'local-proof')
    declined('stopped',cn,submit(cn,candidate(cn,504)),{PC_CATALOG_IMPORT:'false'})
    assert.deepEqual(observe(cn,'local-proof'),prior)
    report.rollback=await legacy(cn,old)
    assert.deepEqual(report.closed,report.rollback)
    fs.writeFileSync(path.join(dir,'links.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.regions.intl.after.reviews,report.browser)
  } catch(error){failure(error)}
})
