import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, takeOffline, reservePort } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { withHttp, php } from './backend.mjs'
import { legacy } from './regional.mjs'
import { registrationFor, adminCall } from './staff.mjs'
import { actors, desk, digest, failure, intake, observe, proposal, publisher, session } from './catalog-tools.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output),'release-'))
console.log('evidence',path.basename(dir))
const report = { refused:{}, screens:[] }
const users = actors()
const initial = proposal(users.localuser)
const request = (row, note='QA technical check') => ({ version:row.version,draft_ref:row.draft_ref,
  digest:row.digest,approved_scope:initial.data.scope,release_note:note })
const post = (page,base,h) => (row,input,status,key=randomUUID(),action='publish',extra={}) =>
  adminCall(page,base,'masters/'+row.master_uuid+'/'+action,'POST',input,status,{ ...h,'Idempotency-Key':key,...extra })
const open = async (page,row) => {
  await page.locator('[data-admin-regions] summary').click()
  await page.locator('[data-open-masters]').click()
  const dialog = page.locator('dialog.sm-masters')
  await dialog.locator('[data-master-id="'+row.master_uuid+'"]').click()
  await dialog.locator('h2').waitFor()
  return dialog
}
async function capture(page,dialog,name) {
  const overflow=await dialog.evaluate(d=>[d,...d.querySelectorAll('.md-catalog,.md-detail,.md-row')].filter(x=>x.scrollWidth>x.clientWidth+1).length)
  assert.equal(overflow,0,'width '+name)
  assert.doesNotMatch(await dialog.innerText(),/admin::|undefined|\[object Object\]|ACTION_DENIED|test-a|test-b/)
  await page.screenshot({path:path.join(dir,name+'.jpg'),type:'jpeg',quality:86})
  report.screens.push({name,width:page.viewportSize().width,overflow})
}
async function click(page,dialog,action,status) {
  page.once('dialog',d=>d.accept())
  const [r]=await Promise.all([page.waitForResponse(res=>res.request().method()==='POST' && res.url().endsWith('/'+action)),
    dialog.locator('[data-master-action='+action+']').click()])
  assert.equal(r.status(),status)
  const data=(await r.json()).data
  assert.equal(data.replayed,false)
  await dialog.locator('[data-master-details]').getByText(data.event_id,{exact:true}).waitFor()
  return data
}

await withLab(async ([cn,intl]) => {
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const fixture=prepareLegacy(cn)
    report.closed=await legacy(cn,fixture)
    publisher(cn,fixture.password,users,true)
    publisher(intl,fixture.password,users)
    report.abroadBefore=observe(intl)
    const site='http://127.0.0.1:'+await reservePort()
    const policy={...desk,publish:true,withdraw:true,caps:{CN:['display','sale'],INTL:['display']}}
    const config={...registrationFor(cn,site),catalog:policy}
    const access=(name,work,settings=config,width=1440) => withHttp(cn,async origin=>{
      const base=origin+'/'+fixture.prefix
      return session(cn,base,fixture.password,name,(page,h)=>work(page,base,h),width)
    },settings)
    const seed=()=>proposal(users.localuser)
    const stream=()=>observe(cn,'stream')
    const first=intake(cn,initial)
    const broken=seed()
    delete broken.data.titles.ja
    const incomplete=intake(cn,broken)
    const fault=intake(cn,seed())
    assert.ok(php(cn,'deploy','catalog-fault.php',[],{master_uuid:fault.master_uuid}).values.armed)
    console.log('prepared')
    await access('supervisor',async (page,base,h)=>{
      assert.equal(await page.locator('[data-open-masters]').count(),0)
      report.refused.role=await post(page,base,h)(first,request(first),403)
    })
    await access('localuser',async (page,base,h)=>{
      const d=await open(page,first)
      assert.equal(await d.locator('[data-master-action=publish]').count(),0)
      report.refused.self=await post(page,base,h)(first,request(first),403)
      await capture(page,d,'author')
    })
    report.browser=await access('approver',async (page,base,h)=>{
      const execute=post(page,base,h)
      const denied=report.refused
      const req=request(first)
      denied.incomplete=await execute(incomplete,request(incomplete),422)
      denied.market=await execute(first,req,403,randomUUID(),'publish',{'X-Admin-Market':'test-a'})
      denied.digest=await execute(first,{...req,digest:'0'.repeat(64)},409)
      denied.expanded=await execute(first,{...req,approved_scope:{INTL:['delivery']}},403)
      denied.overpost=await execute(first,{...req,price:100},422)
      denied.foreign=await execute({...first,master_uuid:randomUUID()},req,404)
      const before=stream()
      assert.equal(before.events,0)
      denied.outbox=await execute(fault,request(fault),503)
      assert.equal(denied.outbox,'REGION_UNAVAILABLE')
      assert.deepEqual(stream(),before)
      const failed=await adminCall(page,base,'masters/'+fault.master_uuid,'GET',null,200,h)
      assert.equal(failed.version,fault.version)
      assert.equal(failed.draft_status,'pending')
      report.eventFailure={...before,draft:failed.draft_status}
      console.log('failure rolled back')
      const d=await open(page,first)
      const publish=d.locator('[data-master-action=publish]')
      assert.ok(await publish.isDisabled())
      for (const box of await d.locator('input[type=checkbox]').all()) await box.check()
      await d.locator('.md-form input:not([type=checkbox])').fill('QA reviewed version one')
      assert.ok(await publish.isEnabled())
      await capture(page,d,'review')
      report.first=await click(page,d,'publish',201)
      assert.equal(report.first.release_version,1)
      denied.stale=await execute(first,req,409)
      const update=structuredClone(initial)
      update.version=report.first.version
      update.draft_ref=randomUUID()
      update.data.technical.model_code='QA-X3'
      const replacement=intake(cn,update)
      assert.equal(replacement.master_uuid,first.master_uuid)
      await d.locator('[data-master-id="'+first.master_uuid+'"]').click()
      await d.getByText('QA-X3',{exact:true}).waitFor()
      await d.getByText('QA-X1',{exact:true}).waitFor()
      await capture(page,d,'comparison')
      const key=randomUUID()
      const input=request(replacement,'Independent version two')
      await access('approver',async(other,b,headers)=>{
        const answers=await Promise.all([execute(replacement,input,201,key),post(other,b,headers)(replacement,input,201,key)])
        assert.deepEqual(answers.map(x=>x.replayed).sort(),[false,true])
        assert.equal(answers[0].event_id,answers[1].event_id)
        report.second=answers.find(x=>!x.replayed)
        report.concurrency={processes:2,sessions:2,applied:1,replayed:1}
      })
      assert.equal(report.second.release_version,2)
      denied.key=await execute(replacement,{...input,release_note:'Modified'},409,key)
      const old=await adminCall(page,base,'masters/'+first.master_uuid,'GET',null,200,h)
      assert.deepEqual(old.releases.map(x=>x.version),[2,1])
      assert.equal(old.releases[0].release_note,input.release_note)
      assert.deepEqual(old.receipts,{ CN:'pending', INTL:'pending' })
      const skill=seed()
      skill.kind='skill'
      skill.data.technical={role:'finished_package',model_ref:first.master_uuid,asset_ref:randomUUID(),license_ref:randomUUID(),
        content_sha256:digest('QA finished'),channel:'stable',license_mode:'per_device',skill_version:'1.0',
        compatibility_sha256:digest('QA compat')}
      const version=intake(cn,skill)
      report.skill=await execute(version,{...request(version),approved_scope:{INTL:['display']}},201)
      report.preStop=stream()
      assert.equal(report.preStop.cursor,3)
      console.log('releases',report.preStop.events)
    })
    const waiting=intake(cn,{ ...initial,draft_ref:randomUUID(),version:report.second.version })
    const stopped={...config,catalog:{...policy,publish:false,caps:{}}}
    await access('approver',async (page,base,h)=>{
      const execute=post(page,base,h)
      report.refused.paused=await execute(waiting,request(waiting),503)
      assert.equal(report.refused.paused,'FEATURE_DISABLED')
      const wrong={ version:waiting.version,reason:'license',scope:{CN:['display']} }
      report.refused.scope=await execute(first,wrong,409,randomUUID(),'withdraw')
      const d=await open(page,first)
      assert.equal(await d.locator('[data-master-action=publish]').count(),0)
      await d.locator('.md-form select').selectOption('license')
      report.withdrawn=await click(page,d,'withdraw',200)
      assert.equal(report.withdrawn.withdrawn_version,3)
      const view=await adminCall(page,base,'masters/'+first.master_uuid,'GET',null,200,h)
      assert.equal(view.draft_status,'frozen')
      assert.deepEqual(view.approved_scope,{})
      assert.equal(view.state,'withdrawn')
      assert.equal(view.releases[0].payload,null)
      await capture(page,d,'withdrawn')
      const key=randomUUID()
      const item=await adminCall(page,base,'masters/'+report.skill.master_uuid,'GET',null,200,h)
      assert.deepEqual(item.approved_scope,{INTL:['display']})
      const revoke={ version:item.version,reason:'safety',scope:item.approved_scope }
      const end=await execute(item,revoke,200,key,'withdraw')
      assert.deepEqual(await execute(item,revoke,200,key,'withdraw'),{...end,replayed:true})
      report.skillWithdrawal=end
      report.refused.repeat=await execute(item,revoke,409,randomUUID(),'withdraw')
    },stopped,1024)
    report.after=stream()
    for(const field of ['cursor','receipts','events','decisions']) assert.equal(report.after[field],5,field)
    assert.equal(report.after.private,0)
    assert.deepEqual(report.after.versions.map(x=>x.stream_seq),[1,2,3,4,5])
    assert.deepEqual(report.after.versions.map(x=>x.event_type),
      ['catalog.publish','catalog.publish','skill.release.publish','catalog.withdraw','skill.release.withdraw'])
    for(const v of report.after.versions) {
      for (const k of ['local_key','matched_version','matched_digest','undelivered','independent','audited']) assert.equal(v[k],1,k)
    }
    report.abroadAfter=observe(intl)
    assert.deepEqual(report.abroadBefore,report.abroadAfter)
    await takeOffline(intl)
    report.rollback=await legacy(cn,fixture)
    assert.deepEqual(report.rollback,report.closed)
    fs.writeFileSync(path.join(dir,'publication.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.after.cursor,report.concurrency,report.refused)
  } catch(e){failure(e)}
})
