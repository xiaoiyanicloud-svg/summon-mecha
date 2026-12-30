import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { withLab, reservePort, takeOffline } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { withHttp, php } from './backend.mjs'
import { legacy, registration, deploy } from './regional.mjs'
import { registrationFor, adminCall } from './staff.mjs'
import { actors, desk, digest, failure, intake, proposal, publisher, session } from './catalog-tools.mjs'

import { check, cursor, service, worker, normal } from './catalog-bridge.mjs'

const [source, output, ...manifest]=process.argv.slice(2)
const dir=fs.mkdtempSync(path.join(fs.realpathSync(output),'stream-'))
console.log('evidence',path.basename(dir))
const report={denied:[], checks:{}}
const users=actors()
await withLab(async ([cn,intl])=>{
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const old=prepareLegacy(cn)
    report.closed=await legacy(cn,old)
    for(const t of [cn,intl]) {
      publisher(t,old.password,users,t===cn)
      const modules=[...(t===cn?[]:['catalog.versions','catalog.stream']),'catalog.local','catalog.assets','catalog.consumer']
      const {pin}=registration(t)
      for(const step of ['installed','verified']) assert.equal(deploy(t,{...pin,modules}).modules['catalog.consumer'],step)
    }
    const target='http://127.0.0.1:'+await reservePort()
    const catalog={...desk,publish:true,withdraw:true,caps:{CN:['display','sale'],INTL:['display']}}
    const approve=async work=>withHttp(cn,async origin=>{
      const base=origin+'/'+old.prefix
      return session(cn,base,old.password,'approver',async(page,h)=>{
        const post=(row,action,data)=>adminCall(page,base,'masters/'+row.master_uuid+'/'+action,
          'POST',data,action==='publish'?201:200,{...h,'Idempotency-Key':randomUUID()})
        await work((item,scope=item.data.scope)=>{
          const row=intake(cn,item)
          return post(row,'publish',{version:row.version,draft_ref:row.draft_ref,digest:row.digest,
            approved_scope:scope,release_note:'QA technical check'})
        },(row,scope)=>post(row,'withdraw',{version:row.version,reason:'safety',scope}))
      })
    },{...registrationFor(cn,target),catalog})
    const master=proposal(users.localuser)
    let first,foreignOnly,privateRow
    await approve(async publish=>{first=await publish(master)})
    assert.equal(first.release_version,1)
    await service(cn,async send=>{
      report.initial=await worker(cn,normal(send))
      assert.equal(report.initial.changes.cursor,1)
      const local=check(cn,{link:randomUUID()})
      assert.equal(local.links[0].state,'unlisted')
      assert.equal(local.outbox[0].done,0)
    })
    console.log('local receipt')
    await approve(async(publish,withdraw)=>{
      const second=structuredClone(master)
      second.version=first.version
      second.draft_ref=randomUUID()
      second.data.technical.model_code='QA-X3'
      const updated=await publish(second)
      assert.equal(updated.release_version,2)
      await withdraw(updated,master.data.scope)
      const skill=proposal(users.localuser)
      skill.kind='skill'
      skill.data.technical={role:'finished_package',model_ref:first.master_uuid,asset_ref:randomUUID(),license_ref:randomUUID(),
        content_sha256:digest('test package'),channel:'stable',license_mode:'per_device',skill_version:'1.0',
        compatibility_sha256:digest('test compatibility')}
      const approval=await publish(skill,{INTL:['display']})
      await withdraw(approval,{INTL:['display']})
      privateRow=await publish(proposal(users.localuser),{CN:['display']})
      foreignOnly=await publish(proposal(users.localuser),{INTL:['display']})
    })
    report.scene=php(cn,'app','catalog-stream.php')
    assert.equal(report.scene.denied,7)
    assert.equal(report.scene.idle,'idle')
    console.log('seven events')
    await service(cn,async send=>{
      let onceOnly=false
      report.busyAndLost=await worker(intl,async call=>{
        if(!onceOnly) {
          onceOnly=true
          report.checks.concurrent=await worker(intl,normal(send),true,'BUSY')
          for(const headers of [{Cookie:'qa=1'},{Origin:target},{Authorization:'Bearer synthetic'},
            {'X-Catalog-Signature':'0'.repeat(64)},{'X-Catalog-Time':'1000000000'}, {Host:'wrong.example.invalid'}]) {
            const res=await send(call,headers)
            assert.equal(res.status,404)
            report.denied.push(Object.keys(headers)[0])
          }
          const wrong=structuredClone(call)
          wrong[2].consumer='CN'
          assert.equal((await send(wrong)).status,404)
          report.denied.push('audience')
        }
        const packet=await normal(send)(call)
        if(call[1].endsWith('/receipts')) {
          assert.equal(packet.data.contiguous_seq,0)
          return {} // 发布方已提交，模拟应答丢失
        }
        assert.deepEqual(packet.data.items.map(x=>x.stream_seq),[3,5])
        return packet
      },false,'REPLY_INVALID')
      report.barrier=check(intl)
      assert.equal(cursor(report.barrier).contiguous_seq,0)
      assert.equal(cursor(report.barrier).gap_from,1)
      assert.deepEqual(report.barrier.releases.map(x=>x.action),['withdraw','withdraw'])
      assert.deepEqual(report.barrier.inbox.map(x=>x.confirmed),[0,0])
      report.retry=await worker(intl,normal(send),false)
      assert.equal(report.retry.confirmed,2)
      assert.equal(report.retry.safety.added,0)
      assert.equal(check(cn).receipts.find(x=>x.consumer==='catalog.applied.INTL').total,2)
      report.stopped=await worker(cn,normal(send),false)
      const data=check(cn)
      assert.equal(data.links[0].state,'withdrawn')
      assert.equal(data.links[0].withdrawn_version,3)
      assert.equal(cursor(data).contiguous_seq,1)
      assert.equal(cursor(data).gap_from,2)
      assert.equal(data.outbox[2].done,1)
      assert.equal(data.outbox[1].done,0)
    },false)
    console.log('withdrawals safe')
    await service(cn,async send=>{
      report.checks.signature=await worker(intl,async call=>{
        const result=await normal(send)(call)
        result.data.high_water++
        return result
      },true,'REPLY_INVALID')
      assert.equal(cursor(check(intl)).contiguous_seq,0)
      report.completed=await worker(intl,async call=>{
        const result=await normal(send)(call)
        if(call[1].endsWith('releases')&&!result.data.withdrawals) {
          const page=result.data
          assert.deepEqual(page.items[5],{stream_seq:6,omitted:true})
          assert.doesNotMatch(JSON.stringify(page),new RegExp(privateRow.master_uuid))
          assert.equal(page.items[6].master_uuid,foreignOnly.master_uuid)
        }
        return result
      })
      report.local=await worker(cn,normal(send))
      report.beforeReplay=check(intl)
      report.replay=await worker(intl,normal(send))
      assert.equal(report.replay.confirmed,0)
      assert.equal(report.replay.changes.added,0)
      assert.deepEqual(check(intl),report.beforeReplay)
      assert.deepEqual(report.beforeReplay.releases.map(x=>x.stream_seq),[1,2,3,4,5,7])
      assert.deepEqual(report.beforeReplay.current.map(x=>x.stream_seq),[3,5,7])
      assert.equal(cursor(report.beforeReplay).contiguous_seq,7)
      assert.equal(cursor(report.beforeReplay).gap_from,null)
      assert.equal(report.beforeReplay.inbox.every(x=>x.confirmed===1),true)
      report.source=check(cn)
      assert.equal(report.source.outbox.every(x=>x.done===1),true)
      assert.equal(report.source.links[0].row_version,2)
      assert.equal(cursor(report.source,'confirmed.INTL').contiguous_seq,7)
      assert.equal(cursor(report.source,'confirmed.CN').contiguous_seq,7)
      assert.equal(report.source.receipts.find(x=>x.consumer==='catalog.applied.INTL').total,6)
      assert.equal(report.source.receipts.find(x=>x.consumer==='catalog.applied.CN').total,4)
    })
    console.log('continuous 7')
    await approve(async publish=>{await publish(proposal(users.localuser),{INTL:['display']})})
    await service(cn,async send=>{
      report.checks.conflict=await worker(intl,async call=>{
        const packet=await normal(send)(call)
        if(call[1].endsWith('releases')&&!packet.data.withdrawals) {
          const conflict=packet.data.items[0]
          const changed=structuredClone(conflict.approved_payload)
          changed.technical.model_code='QA-CONFLICT'
          const body=JSON.stringify(changed)
          check(intl,{conflict,body,hash:digest(body)})
        }
        return packet
      },true,'VERSION_CONFLICT')
      report.checks.quarantined=await worker(intl,normal(send),true,'VERSION_CONFLICT')
      const final=check(intl)
      report.conflict={position:cursor(final),receipts:final.receipts,inbox:final.inbox.length}
      assert.equal(report.conflict.position.last_error,'VERSION_CONFLICT')
      assert.equal(report.conflict.position.contiguous_seq,7)
      assert.equal(report.conflict.inbox,7)
      assert.deepEqual(report.conflict.receipts,report.beforeReplay.receipts)
      assert.equal(check(cn).outbox[7].done,0)
    })
    await approve(async (_,withdraw)=>{await withdraw(foreignOnly,{INTL:['display']})})
    await service(cn,async send=>{
      report.checks.safetyWhileHeld=await worker(intl,normal(send),true,'VERSION_CONFLICT')
      const target=check(intl),source=check(cn)
      assert.equal(cursor(target).contiguous_seq,7)
      assert.equal(cursor(target).gap_from,8)
      assert.equal(cursor(source,'confirmed.INTL').contiguous_seq,7)
      assert.equal(target.inbox.at(-1).stream_seq,9)
      assert.equal(target.inbox.at(-1).confirmed,1)
      assert.equal(target.current.some(row=>row.stream_seq===7),false)
      assert.equal(source.outbox[7].done,0)
      assert.equal(source.outbox[8].done,1)
      report.afterSafety={position:cursor(target),barrier:target.inbox.at(-1),confirmed:cursor(source,'confirmed.INTL')}
    })
    await takeOffline(intl)
    report.rollback=await legacy(cn,old)
    assert.deepEqual(report.rollback,report.closed)
    fs.writeFileSync(path.join(dir,'stream.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.checks)
  } catch(error){failure(error)}
})
