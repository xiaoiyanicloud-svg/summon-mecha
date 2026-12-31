import assert from 'node:assert/strict'
import path from 'node:path'
import fs from 'node:fs'
import {randomUUID} from 'node:crypto'
import {setTimeout as until} from 'node:timers/promises'
import {siteTest,emit,save,safeError,sha} from './run.mjs'

const normal={name:'QA Test',email:'Synthetic-'+randomUUID().slice(0,6)+'@example.invalid',
  kind:'client',lang:'zh',message:'合成零售咨询',elapsedMs:9000,source:'contact-qa'}
const plan=()=>({...normal,submissionId:'sm-qa-global-'+randomUUID(),project:{v:1,revision:0,flow:'retail',
  market:'global',original:'合成零售咨询',facts:{city:'合成城市',quantity:3},customerConfirmed:true}})
const checks=[]
const errors=[]
async function test(group,action){
  const results=[]
  try{
    await siteTest(async ws=>{
      assert.match(ws.base,/^http:\/\/127\.0\.0\.1:\d+$/)
      const log=path.join(ws.data,'leads.jsonl')
      assert.equal(path.dirname(fs.realpathSync(ws.data)),fs.realpathSync(ws.root))
      const rows=()=>fs.existsSync(log)?fs.readFileSync(log,'utf8').trim().split(/\r?\n/).filter(Boolean).map(row=>JSON.parse(row)):[]
      const send=async(body,status=202)=>{
        const r=await fetch(ws.base+'/api/contact',{method:'POST',redirect:'error',
          headers:{'Content-Type':'application/json',Origin:ws.base},body:JSON.stringify(body)})
        const result=await r.json()
        results.push({status:r.status,code:result.code,id:result.id,merged:result.merged,replayed:result.replayed,rows:rows().length})
        assert.equal(r.status,status)
        if(status===202)assert.ok(result.ok&&result.id)
        else assert.ok(!result.ok&&!result.id)
        return result
      }
      const notified=()=>ws.hits.filter(h=>h==='/notify').length
      const expect=async count=>{
        for(let i=0;notified()<count&&i<40;i++)await until(30)
        await until(90)
        assert.equal(notified(),count)
      }
      await action({ws,log,rows,send,notified,expect})
      checks.push({group,results,notices:notified(),writes:rows().length})
      emit('contact-'+group,checks.at(-1))
    })
  }catch(e){errors.push(e);emit('failed-'+group,{results,error:safeError(e)})}
}
await test('ordinary',async({ws,log,send,rows,expect})=>{
  await ws.start()
  const lead=await send(normal)
  const dup=await send({...normal,email:normal.email.toUpperCase()})
  assert.equal(dup.id,lead.id)
  assert.equal(dup.merged,true)
  const [row,patch]=rows()
  assert.equal(row.message,normal.message)
  assert.equal(patch._op,'merge')
  assert.deepEqual(Object.keys(patch.patch).sort(),['dupCount','lastAt'])
  assert.equal(patch.patch.dupCount,1)
  assert.ok(Date.parse(patch.patch.lastAt)>=Date.parse(row.receivedAt))
  const distinct=[lead.id]
  for(const change of [{kind:'partner'},{lang:'ja'},{source:'qa.other'}]){
    const other=await send({...normal,...change})
    assert.ok(!other.merged&&!distinct.includes(other.id))
    distinct.push(other.id)
  }
  await expect(4)
  assert.equal(rows().length,5)
})
await test('spam',async({ws,send,rows,expect})=>{
  await ws.start()
  const original=await send(normal)
  const second=await send({...normal,message:'合成零售咨询二'})
  assert.notEqual(original.id,second.id)
  const trap=await send({...normal,website:'bot.example.invalid'})
  assert.notEqual(trap.id,original.id)
  const fast=await send({...normal,elapsedMs:10})
  assert.equal(fast.merged,true)
  assert.equal(fast.id,trap.id)
  await send({...plan(),elapsedMs:100})
  const lines=rows()
  assert.deepEqual(lines.filter(x=>x.id&&!x._op).map(x=>x.spam),[false,false,true,true])
  assert.equal(lines.at(-1).recordType,'project')
  await expect(2)
})
await test('window',async({ws,log,send,rows,expect})=>{
  await ws.start()
  const now=Date.now()
  const old=(age,email,id)=>({...normal,id,email,spam:false,receivedAt:new Date(now-age).toISOString(),lastAt:new Date(now-1000).toISOString(),dupCount:3})
  const fixtures=[old(86400000,'day@example.invalid','LD-day'),old(86340000,'edge@example.invalid','LD-edge'),
    old(5000,'old@example.invalid',undefined)]
  const content=fixtures.map(x=>JSON.stringify(x)+'\n').join('')
  assert.equal(rows().length,0)
  fs.appendFileSync(log,content)
  const edge=await send({...normal,email:fixtures[1].email})
  const delta=Date.now()-now
  assert.ok(delta<60000)
  assert.ok(edge.merged&&edge.id==='LD-edge')
  assert.equal(rows().at(-1).patch.dupCount,4)
  const boundary=await send({...normal,email:fixtures[0].email})
  const noId=await send({...normal,email:fixtures[2].email})
  assert.ok(!boundary.merged&&boundary.id!=='LD-day')
  assert.ok(!noId.merged&&noId.id)
  assert.ok(fs.readFileSync(log,'utf8').startsWith(content))
  await expect(2)
  emit('boundary',{minAgeMs:86400000,latestPossibleMs:Date.now()-now+86400000,insideMs:delta+86340000})
})
await test('project',async({ws,log,send,rows,expect})=>{
  await ws.start()
  const old=plan()
  const stale=await send({...old,project:{...old.project,catalogVersion:'qa-discontinued'}},409)
  assert.equal(stale.code,'PROJECT_REVIEW_REQUIRED')
  const project=plan()
  const create=await send(project)
  assert.equal(create.replayed,false)
  const conflict=await send({...project,message:'changed'},409)
  assert.equal(conflict.code,'SUBMISSION_CONFLICT')
  await expect(1)
  const archive=path.join(ws.data,'archive')
  fs.mkdirSync(archive,{recursive:true})
  assert.equal(fs.realpathSync(archive),archive)
  assert.ok(fs.lstatSync(log).isFile()&&rows().length===1)
  fs.renameSync(log,path.join(archive,'leads-qa.jsonl'))
  const replay=await send(project)
  assert.ok(replay.id===create.id&&replay.replayed)
  assert.equal(rows().length,0)
  fs.appendFileSync(log,JSON.stringify({_op:'delete',id:create.id,submissionId:project.submissionId,at:new Date().toISOString()})+'\n')
  assert.equal((await send(project,409)).code,'SUBMISSION_DELETED')
  assert.equal(rows().length,1)
  await expect(1)
})
await test('write-failure',async({ws,log,send,rows,expect})=>{
  await ws.start()
  await send(normal)
  await expect(1)
  assert.equal(rows().length,1)
  const sum=sha(fs.readFileSync(log))
  assert.ok(process.platform==='win32'&&fs.lstatSync(log).isFile()&&fs.realpathSync(log)===log)
  fs.chmodSync(log,0o444)
  try{
    for(const payload of [normal,{...normal,message:'Another lead'},plan()]){
      const fail=await send(payload,500)
      assert.equal(fail.error,'storage failed')
      assert.equal(sha(fs.readFileSync(log)),sum)
    }
  }finally{fs.chmodSync(log,0o600)}
  assert.equal((await send(normal)).merged,true)
  assert.equal(rows().length,2)
  await expect(1)
})
save('legacy-contact',checks)
if(errors.length)throw new AggregateError(errors,'see isolated request results')
emit('closed',{stopped:true,groups:checks.length})
