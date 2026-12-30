import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, takeOffline, reservePort } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { withHttp } from './backend.mjs'
import { legacy } from './regional.mjs'
import { withWorkspace } from './workspace.mjs'
import { registrationFor, adminCall } from './staff.mjs'
import { actors, desk, digest, failure, freeze, intake, observe, proposal, publisher, session } from './catalog-tools.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output),'registry-'))
console.log('evidence',path.basename(dir))
const report = { denied:[], read:{}, actors:[] }
const users = actors()
const subject = users.localuser

await withLab(async ([cn,intl]) => {
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const fixture = prepareLegacy(cn)
    report.closed = await legacy(cn,fixture)
    publisher(cn,fixture.password,users)
    publisher(intl,fixture.password,users)
    const primary = proposal(subject)
    const second = proposal(subject,{source_key:'proposal:'+randomUUID()})
    second.data.technical.model_code = 'QA-X2'
    delete second.data.titles.ja
    const first = intake(cn,primary)
    assert.deepEqual(intake(cn,primary),{...first,replayed:true})
    const other = intake(cn,second)
    assert.notEqual(first.master_uuid,other.master_uuid)
    assert.notEqual(first.digest,other.digest)
    console.log('two distinct')
    const foreign = 'http://127.0.0.1:'+await reservePort()
    const profile = { ...registrationFor(cn,foreign),catalog:desk }
    const asset = proposal(subject,{kind:'media'})
    asset.data.technical = { asset_ref:randomUUID(),role:'public_media',license_ref:randomUUID(),
      mime:'image/webp',content_sha256:digest('example') }
    const bad = (id,input,expected='VALIDATION_FAILED',options={}) => {
      report.denied.push({ id, error:intake(cn,input,expected,options) })
    }
    for (const field of ['sales_count','inventory','price','customer','file_path']) {
      bad(field,{...asset,data:{ ...asset.data,technical:{ ...asset.data.technical,[field]:'private' }}})
    }
    bad('hash',asset,'ACTION_DENIED',{PC_CATALOG_INPUT_SHA256:'0'.repeat(64)})
    bad('switch',asset,'ACTION_DENIED',{PC_CATALOG_INTAKE:'false'})
    bad('expired',{...asset,data:{...asset.data,valid_until:'2001-01-01T00:00:00Z'}})
    bad('reader',{...asset,subject:users.approver},'ACTION_DENIED')
    bad('identity',{...asset,market:'test-b'},'ACTION_DENIED')
    bad('reuse',{...primary,data:second.data},'IDEMPOTENCY_CONFLICT')
    bad('version',{...primary,draft_ref:randomUUID()},'VERSION_CONFLICT')
    bad('same-source',{...primary,draft_ref:randomUUID(),version:1},'STATE_CONFLICT')
    const read = (page,base,h) => (url='',status=200,headers={}) => adminCall(page,base,'masters'+url,'GET',null,status,{ ...h,...headers })
    const detail = '/'+first.master_uuid
    await withHttp(cn, async origin => {
      const base = origin+'/'+fixture.prefix
      report.browser = await session(cn,base,fixture.password,'approver',async (page,h) => {
        const get=read(page,base,h)
        const items=await get('?q='+encodeURIComponent(primary.data.titles.zh))
        assert.deepEqual(items.items.map(x=>x.master_uuid),[other.master_uuid,first.master_uuid])
        assert.deepEqual(items.items[0].missing_locales,['ja'])
        assert.deepEqual(items.items[1].missing_locales,[])
        const shape=await get(detail)
        assert.equal(shape.digest,first.digest)
        assert.equal(shape.candidate.technical.model_code,'QA-X1')
        assert.deepEqual(shape.proposed_scope,{ CN:['display','sale'], INTL:['display'] })
        assert.deepEqual(shape.approved_scope,{})
        assert.deepEqual(shape.releases,[])
        assert.doesNotMatch(JSON.stringify(shape),/author_ref|source_key|market_key|owner_id|subject|price|customer|inventory|stock|sales_count|file_path/)
        report.read.first = shape
        report.read.second = items.items[0]
        const begin=await get('?limit=1&sort=oldest')
        assert.equal(begin.items[0].master_uuid,first.master_uuid)
        const tail='&cursor='+encodeURIComponent(begin.next_cursor)
        const last=await get('?limit=1&sort=oldest'+tail)
        assert.equal(last.next_cursor,null)
        assert.equal(last.items[0].master_uuid,other.master_uuid)
        assert.equal((await get('?source=proposal&state=pending')).items.length,1)
        assert.equal(await get('?limit=2&sort=oldest'+tail,409),'CURSOR_STALE')
        assert.equal(await get('?region_override=INTL',400),'INVALID_REQUEST')
        assert.equal(await get('?limit=49',400),'INVALID_REQUEST')
        assert.equal(await get('/'+randomUUID(),404),'NOT_FOUND')
        assert.equal(await get(detail,403,{'X-Admin-Scope':'a'.repeat(64)}),'ACTION_DENIED')
        assert.equal(await get(detail,403,{'X-Admin-Market':'test-a'}),'ACTION_DENIED')
        const media = intake(cn,asset)
        assert.equal(await get('?limit=1&sort=oldest'+tail,409),'CURSOR_STALE')
        const result=await get('/'+media.master_uuid)
        assert.equal(result.candidate.technical.license_ref,asset.data.technical.license_ref)
        report.read.media = result.candidate
        const hold = freeze(second,other)
        const frozen = intake(cn,hold)
        assert.equal(frozen.status,'frozen')
        assert.deepEqual(intake(cn,hold),{...frozen,replayed:true})
        assert.equal((await get('?state=frozen')).items[0].master_uuid,other.master_uuid)
        const fixed = { ...second,draft_ref:randomUUID(),version:frozen.version }
        fixed.data.titles.ja = '試験機'
        const replacement=intake(cn,fixed)
        assert.equal(replacement.master_uuid,other.master_uuid)
        assert.deepEqual(intake(cn,fixed),{...replacement,replayed:true})
        assert.deepEqual((await get('/'+other.master_uuid)).missing_locales,[])
        report.read.freeze = intake(cn,freeze(fixed,replacement))
        assert.equal((await get('/'+other.master_uuid)).state,'frozen')
        report.actors.push({name:'reviewer',status:200,stale:409,changedMarket:403})
      })
      await session(cn,base,fixture.password,'supervisor',async (page,h) => {
        assert.equal(await read(page,base,h)(detail,403),'ACTION_DENIED')
        report.actors.push({name:'dual-region-manager',status:403})
      })
    },profile)
    await withWorkspace(intl,async (_,base)=>{
      await session(intl,base,fixture.password,'localuser',async (page,h)=>{
        assert.equal(await read(page,base,h)(detail,503),503)
        report.actors.push({name:'other-installation',status:503})
      })
    },true,(p)=>{p.catalog=desk},'staff')
    report.intl=observe(intl)
    assert.deepEqual(report.intl.present,[])
    await takeOffline(intl)
    await withHttp(cn,async origin=>{
      const base=origin+'/'+fixture.prefix
      await session(cn,base,fixture.password,'localuser',async (page,h)=>{
        const code=await read(page,base,h)(detail,503)
        assert.equal(code,'FEATURE_DISABLED')
        report.actors.push({name:'review-off',status:503})
      })
    },{ ...profile,catalog:{...desk,review:false} })
    report.cn=observe(cn)
    assert.deepEqual(report.cn.bindings,[['author_ref','admin_identity_links','subject'],['owner_id','admins','id'],
      ['record_id','master_records','id']])
    assert.equal(report.cn.records.length,3)
    assert.deepEqual(report.cn.drafts,{pending:2,frozen:2})
    assert.equal(report.cn.published,0)
    assert.equal(report.cn.unexpected,0)
    report.rollback=await legacy(cn,fixture)
    assert.deepEqual(report.closed,report.rollback)
    fs.writeFileSync(path.join(dir,'registry.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.cn.drafts,report.actors,report.denied.length)
  } catch(e) { failure(e) }
})
