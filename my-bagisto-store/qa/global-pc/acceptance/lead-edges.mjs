import assert from 'node:assert/strict'
import {randomUUID as uuid} from 'node:crypto'
import {run,emit,save,safeError} from './run.mjs'
import {client,fixture,server,primary} from './http.mjs'
import {initialize,identity,signed,count,policy,consent_rev,consume} from './identities.mjs'

export const read=(t,ref,key='read')=>fixture(t,'lead',key,{ref})
export const request=u=>({kind:'client',source:'pc.verify.account',consent_rev,flow:'rent',area_ref:u.area,
  locale:'zh',contact:{name:'Test lead',email:u.email},message:'合成咨询内容'})
export function project(u){
  const base=request(u)
  return {...base,kind:'project',submission_id:primary(u.t)+'.'+uuid(),
    project:{v:1,revision:1,original:base.message,facts:{days:3},selected_ids:[],customer_confirmed:true}}
}
export function intake(u,account='pc_intake'){
  const rules={writer:'pc-web.v1',intake:true,client:true,project:true,partner:true,claim:true,convert:true}
  return {account,events:['inquiry.received'],caps:{rent:['display','consult']},
    flags:{...u.flags,PC_INQUIRY_POLICY:policy(u.t,rules)}}
}
async function windowCases(u,a){
  const t=u.t
  const body=request(u)
  const add=(data=body)=>a('inquiries',202,data)
  const ack=await add()
  assert.equal(ack.merged,false)
  const first=read(t,ack.ref,'before')
  const changed={...body,contact:{...body.contact,email:u.email.toUpperCase()}}
  const dedup=await add(changed)
  assert.equal(dedup.ref,ack.ref)
  assert.ok(dedup.merged)
  const within=read(t,ack.ref)
  assert.ok(within.age_us>=86340000000&&within.age_us<86400000000)
  assert.equal(within.dup_count,1)
  assert.ok(within.last_merged_at&&within.last_merged_at>first.received_at)
  for(const k of ['body_hash','contact_hash','received_at'])assert.equal(within[k],first[k])
  const seen=count(t)
  assert.deepEqual([seen.inquiries,seen.publications,seen.jobs],[1,1,1])
  const edge=read(t,ack.ref,'boundary')
  assert.ok(edge.age_us>=86400000000)
  const next=await add(changed)
  assert.notEqual(next.ref,ack.ref)
  assert.equal(next.merged,false)
  const rest=[{source:'pc.verify.footer'},{kind:'partner'},{locale:'ja'},{message:body.message+'。'},{website:'field'}]
  const rows=[]
  for(const variant of rest){
    const sent=await add({...body,...variant})
    assert.equal(sent.merged,false)
    rows.push(read(t,sent.ref))
  }
  const spam=rows.at(-1)
  assert.equal(spam.spam,1)
  assert.equal(await a('inquiries/'+spam.ref,404),'NOT_FOUND')
  assert.equal(new Set([first.ref,next.ref,...rows.map(x=>x.ref)]).size,7)
  const saved=count(t)
  assert.deepEqual([saved.inquiries,saved.publications,saved.jobs],[7,6,6])
  const work=()=>consume(t,'pc_notice',['inquiry.received'])
  work()
  const delivered=count(t)
  assert.deepEqual([delivered.notices,delivered.jobs],[6,0])
  work()
  assert.deepEqual(count(t),delivered)
  emit('window',{first:first.ref,before:within.age_us,merged:within.dup_count,after:edge.age_us,accepted:next.ref,
    variants:rest.map(v=>Object.keys(v)[0]),inquiries:saved.inquiries,notices:delivered.notices,spam:1,workers:2})
  save('pc-window',{first,dedup,within,edge,next,rows,delivered})
}
async function edits(u,a,api){
  const t=u.t
  const body=project(u),key=uuid()
  const accepted=await a('inquiries',202,body,{key})
  const {ref}=accepted
  assert.equal(accepted.project_version,1)
  const modified={...body,message:'合成更正'}
  assert.equal(await a('inquiries',409,modified),'SUBMISSION_CONFLICT')
  assert.equal(await a('inquiries',409,modified,{key}),'IDEMPOTENCY_CONFLICT')
  assert.equal(await a('inquiries',409,{...body,consent_rev:'stale'}),'RECONFIRM_REQUIRED')
  const unrelated=client(api,primary(t),'en')
  await unrelated('context')
  assert.equal(await unrelated('inquiries/'+ref,404),'NOT_FOUND')
  consume(t,'pc_notice',['inquiry.received'])
  const before=count(t)
  const closed=read(t,ref,'closed')
  const duplicate=await a('inquiries',202,body)
  assert.equal(duplicate.ref,ref)
  assert.equal(duplicate.replayed,true)
  assert.equal((await a('inquiries/'+ref)).status,'closed')
  const mark=read(t,ref,'tombstone')
  assert.ok(mark.deleted_at)
  for(const opts of [{key},{}])assert.equal(await a('inquiries',409,body,opts),'SUBMISSION_DELETED')
  await a('inquiries/'+ref,404)
  const after=count(t)
  assert.deepEqual(after,before)
  save('pc-receipts',{accepted,closed,duplicate,mark,before,after})
  emit('submission',{sameId:409,sameKey:409,consent:409,closedRef:duplicate.ref,tombstone:[409,409],read:404,newNotifications:0})
}
async function rejectedWrites(u,a){
  const t=u.t
  const ordinary={...request(u),message:'合成存储失败复核'}
  const initial=await a('inquiries',202,ordinary)
  const stable=count(t)
  const sources=[ordinary,{...ordinary,message:'合成新联系'},project(u)]
  const attempts=sources.map(body=>({key:uuid(),body}))
  const failures=[]
  await server(t,async via=>{
    for(const {body,key} of attempts){
      const r=await a('inquiries',null,body,{via,key,raw:true})
      failures.push([r.status,r.json.error?.code])
      assert.equal(r.status,503)
      assert.ok(!r.json.data?.ref)
      assert.deepEqual(count(t),stable)
    }
  },intake(u,'pc_receipt'))
  const results=[]
  for(const {body,key} of attempts)results.push(await a('inquiries',202,body,{key}))
  assert.equal(results[0].ref,initial.ref)
  assert.ok(results[0].merged)
  assert.equal(read(t,initial.ref).dup_count,1)
  assert.equal(new Set(results.map(x=>x.ref)).size,3)
  const pending=count(t)
  assert.equal(pending.inquiries,stable.inquiries+2)
  assert.equal(pending.jobs,stable.jobs+2)
  const junk=await a('inquiries',202,{...project(u),website:'field'})
  const isolated=read(t,junk.ref)
  assert.equal(isolated.spam,1)
  await a('inquiries/'+junk.ref,404)
  assert.equal(count(t).publications,pending.publications)
  consume(t,'pc_notice',['inquiry.received'])
  const after=count(t)
  assert.equal(after.jobs,0)
  assert.equal(after.notices,pending.publications)
  emit('persistence',{failures,noChanges:true,retryMerges:1,retryCreated:2,spamProjects:1,addedNotices:after.notices-stable.notices})
  save('persistence',{failures,results,isolated,stable,pending,after})
}
export async function edges(u,api,errors){
  const a=await signed(api,u)
  for(const [name,work] of [['window',windowCases],['receipt',edits],['persistence',rejectedWrites]]){
    try{await work(u,a,api)}
    catch(e){errors.push(e);emit('failed-'+name,safeError(e))}
  }
}
if(process.argv[1].endsWith('lead-edges.mjs'))await run(async(cn,intl)=>{
  initialize(intl,['pc.identity','pc.assets','pc.inquiries','pc.conversions'])
  const user=identity(intl,uuid().slice(0,8))
  const errors=[]
  await server(intl,api=>edges(user,api,errors),intake(user))
  if(errors.length)throw errors[0]
})
