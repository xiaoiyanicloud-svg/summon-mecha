import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { spawnSync } from 'node:child_process'
import { setTimeout as delay } from 'node:timers/promises'
import { withLab, here, reservePort, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { withHttp } from './backend.mjs'
import { withWorkspace } from './workspace.mjs'
import { legacy, registration, regionalRuntime, deploy } from './regional.mjs'
import { registrationFor, adminCall } from './staff.mjs'
import { actors, desk, digest, failure, intake, observe, proposal, publisher, session } from './catalog-tools.mjs'
import { check, cursor, service, worker, normal } from './catalog-bridge.mjs'

const [source, output, ...manifest]=process.argv.slice(2)
const dir=fs.mkdtempSync(path.join(fs.realpathSync(output),'reconcile-'))
console.log('evidence',path.basename(dir))
const report={checks:{},legacy:{}}
const users=actors()
const scope={INTL:['display','sale','delivery']}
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
    PC_CATALOG_ASSET_ACCEPT:'true',PC_CATALOG_ASSET_VERIFY:'true',PC_CATALOG_MAX_AGE_SECONDS:'120',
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

await withLab(async ([cn,intl])=>{
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const old=prepareLegacy(cn)
    report.legacy.before=await legacy(cn,old)
    publisher(cn,old.password,users,true)
    publisher(intl,old.password,users,false,true,true)
    const pin={...registration(intl).pin,modules:['catalog.versions','catalog.stream','catalog.local','catalog.assets','catalog.consumer']}
    assert.equal(deploy(intl,pin).modules['catalog.consumer'],'installed')
    const local=observe(intl,'local-seed',{fixture:[]})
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
    await service(cn,async send=>{
      report.noApproval=await worker(intl,normal(send),true,'EMPTY_UNAPPROVED')
      report.approvedEmpty=await worker(intl,normal(send),true,null,{empty:randomUUID(),scan:randomUUID()})
      assert.equal(report.approvedEmpty.rescan.cursor,0)
      assert.equal(check(intl).inbox.length,0)
    })
    console.log('approved empty')
    const master=draft()
    const picture=draft()
    picture.kind='media'
    picture.data.scope={INTL:['display']}
    picture.data.technical={role:'public_media',mime:'image/png',asset_ref:randomUUID(),
      license_ref:randomUUID(),content_sha256:digest(asset)}
    let first,second,fourth,image
    await approve(async publish=>{
      first=await publish(master)
      image=await publish(picture)
      for(let i=0;i<11;i++) {
        const item=draft()
        item.data.technical.model_code='QA-BATCH-'+i
        await publish(item)
      }
    })
    console.log('published 13')
    let down
    const current={sale:inbound(first),delivery:inbound(first,'delivery')}
    const stale={sale:'CATALOG_STALE',delivery:'CATALOG_STALE'}
    const good={sale:[1,'model'],delivery:[1,'model']}
    await service(cn,async send=>{
      down=normal(send)
      report.page1=await worker(intl,down)
      assert.equal(report.page1.changes.cursor,12)
      assert.equal(report.page1.changes.complete,false)
      assert.deepEqual(query(intl,current),stale)
      const scan=randomUUID()
      report.page2=await worker(intl,down,true,null,{scan})
      assert.equal(report.page2.changes.cursor,13)
      assert.equal(report.page2.rescan.cursor,12)
      report.full=await worker(intl,down,true,null,{scan})
      assert.equal(report.full.rescan.complete,true)
      assert.equal(report.full.rescan.cursor,13)
      assert.equal(report.full.rescan.added,0)
      report.checks.active=query(intl,current)
      assert.deepEqual(report.checks.active,good)
      const item={origin:'linked',local_id:501,sku:'QA-LINK-501',source_sku_id:'web-501',brand_id:local.brand,
        category_id:local.category,master_uuid:first.master_uuid,release_version:1,digest:first.digest,version:0}
      const request={region:'INTL',market:'test-a',ref:randomUUID()}
      const config={PC_CATALOG_MAX_AGE_SECONDS:'120'}
      const pending=intake(intl,{...request,mode:'submit',subject:users.localuser,item},null,config)
      const answer=intake(intl,{...request,mode:'approve',subject:users.approver,digest:pending.digest},null,config)
      assert.equal(answer.status,'approved',answer.reason)
      const files=path.join(pin.resources.root,'files')
      assert.equal(fs.realpathSync.native(files),files)
      fs.writeFileSync(path.join(files,'catalog-in-'+picture.data.technical.asset_ref),asset,{flag:'wx'})
      report.checks.media=media(intl,'accept',image,picture.data.technical)
      assert.equal(report.checks.media,'accepted')
      report.initial=check(intl)
      assert.equal(report.initial.links[0].state,'unlisted')
      assert.equal(report.initial.inbox.length,13)
    })
    console.log('full and approval')
    await delay(2100)
    report.checks.expired=query(intl,current,1)
    assert.deepEqual(report.checks.expired,stale)
    let refused=0
    report.disconnected=await worker(intl,async call=>{
      try { return await down(call) } catch (error) {
        assert.equal(error.code,'ECONNREFUSED')
        refused++
        return {}
      }
    },true,'REPLY_INVALID')
    assert.equal(refused,1)
    assert.deepEqual(query(intl,current),stale)
    assert.deepEqual(check(intl).inbox,report.initial.inbox)
    report.checks.offlineMedia=media(intl,'verify',image,picture.data.technical,'CATALOG_STALE')
    assert.equal(deploy(intl,pin).modules['catalog.consumer'],'verified')
    await service(cn,async send=>{
      const scan=randomUUID()
      await worker(intl,normal(send),true,null,{scan})
      report.reinitialized=await worker(intl,normal(send),true,null,{scan})
      assert.equal(report.reinitialized.rescan.cursor,13)
      assert.deepEqual(check(intl).inbox,report.initial.inbox)
      assert.deepEqual(query(intl,current),good)
      assert.equal(media(intl,'verify',image,picture.data.technical),'verified')
    })
    console.log('reconnected')
    const update=(row,code)=>{
      const change=structuredClone(master)
      change.version=row.version
      change.draft_ref=randomUUID()
      change.data.technical.model_code=code
      return change
    }
    await approve(async (publish,_,read)=>{
      const prior=await read(first)
      assert.equal(prior.receipts.INTL,'applied')
      report.applied=prior.receipts
      second=await publish(update(first,'QA-V2'))
    })
    await service(cn,async send=>{
      report.delta=await worker(intl,normal(send))
      assert.equal(report.delta.changes.added,1)
      assert.equal(report.delta.changes.cursor,14)
      report.checks.fallback=query(intl,{current:inbound(second),old:inbound(first),selected:inbound(first,'sale',true),
        bad:[second.master_uuid,2,'f'.repeat(64),'sale'],onlyDisplay:inbound(image,'delivery')})
      assert.deepEqual(report.checks.fallback,{current:[2,'model'],old:'RELEASE_INACTIVE',selected:[1,'model'],
        bad:'VERSION_CONFLICT',onlyDisplay:'LICENSE_DENIED'})
    })
    let withdrawal
    await approve(async (_,withdraw)=>{
      withdrawal=await withdraw(second)
      await withdraw(image,picture.data.scope)
    })
    await service(cn,async send=>{
      report.withdrawals=await worker(intl,normal(send))
      assert.equal(report.withdrawals.safety.added,2)
      assert.equal(report.withdrawals.changes.cursor,16)
      assert.equal(report.withdrawals.changes.added,0)
      assert.equal(media(intl,'verify',image,picture.data.technical,'ASSET_FROZEN'),'ASSET_FROZEN')
      assert.equal(query(intl,{old:inbound(first,'sale',true)}).old,'RELEASE_INACTIVE')
    })
    await approve(async publish=>{fourth=await publish(update(withdrawal,'QA-V4'))})
    await service(cn,async send=>{
      const scan=randomUUID()
      await worker(intl,normal(send),true,null,{scan})
      report.rebuilt=await worker(intl,normal(send),true,null,{scan})
      assert.equal(report.rebuilt.rescan.cursor,17)
      report.checks.afterWithdrawal=query(intl,{active:inbound(fourth),prior:inbound(first,'sale',true),
        revoked:inbound(second,'delivery',true),media:inbound(image,'display',true)})
      assert.deepEqual(report.checks.afterWithdrawal,{active:[4,'model'],prior:'RELEASE_INACTIVE',
        revoked:'RELEASE_INACTIVE',media:'RELEASE_INACTIVE'})
      report.final=check(intl)
      assert.equal(cursor(report.final).contiguous_seq,17)
      assert.equal(report.final.inbox.length,17)
      assert.equal(report.final.links[0].state,'withdrawn')
      assert.equal(report.final.links[0].withdrawn_version,3)
      const original=report.final.inbox
      const empty=await worker(intl,normal(send))
      assert.equal(empty.changes.added,0)
      assert.equal(empty.confirmed,0)
      assert.deepEqual(check(intl).inbox,original)
      assert.deepEqual(observe(intl,'local-proof').local,local.local)
    })
    const unique={region:'INTL',market:'test-a',ref:randomUUID()}
    const localItem={origin:'local_only',local_id:503,sku:'QA-LINK-503',source_sku_id:'intl-503',brand_id:local.brand,
      category_id:local.category,master_uuid:null,release_version:null,digest:null,version:0}
    const localPending=intake(intl,{...unique,mode:'submit',subject:users.localuser,item:localItem})
    const localAnswer=intake(intl,{...unique,mode:'approve',subject:users.approver,digest:localPending.digest})
    assert.equal(localAnswer.status,'approved')
    const sourceBefore=observe(cn,'stream')
    report.sourceCount=sourceBefore.events
    assert.equal(sourceBefore.events,17)
    await withWorkspace(intl,async (_,base)=>{
      await session(intl,base,old.password,'approver',async (page,h)=>{
        const visible=await adminCall(page,base,'masters?source=local_only','GET',null,200,h)
        assert.equal(visible.items.length,1)
        assert.equal(visible.items[0].ref,localAnswer.public_ref)
        assert.equal(visible.items[0].state,'unlisted')
        report.reverse=await adminCall(page,base,'masters/'+localAnswer.public_ref+'/publish','POST',
          {version:1,draft_ref:unique.ref,digest:localPending.digest,approved_scope:{CN:['display']},
            release_note:'QA unauthorized'},403,{...h,'Idempotency-Key':randomUUID()})
        assert.equal(report.reverse,'ACTION_DENIED')
      })
    },true,p=>{p.catalog={...desk,local_review:true}},'staff')
    assert.deepEqual(observe(cn,'stream'),sourceBefore)
    report.reverseSent=observe(intl,'local-proof').sent
    assert.equal(report.reverseSent,0)
    await takeOffline(intl)
    report.legacy.rollback=await legacy(cn,old)
    assert.deepEqual(report.legacy.rollback,report.legacy.before)
    fs.writeFileSync(path.join(dir,'recovery.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.checks)
  } catch (error) {
    console.log('reconcile-step',error.stack.split('\n').filter(x=>/catalog-recovery|catalog-bridge/.test(x)).map(x=>x.split('/').at(-1)).slice(0,4))
    failure(error)
  }
})
