import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import {run,save,emit,sha,safeError} from './run.mjs'
import {client,server,primary,fixture} from './http.mjs'
import {identity,initialize,count,consent_rev,address,policy,loginData,signed,consume} from './identities.mjs'

const reset='auth/password-reset'
const verify=async promise=>{
  const r=await promise
  assert.deepEqual(r,{replayed:false,next:'verify'})
  return r
}
async function openAccount(u,api,other){
  const t=api.t
  const f=client(api)
  const initial=await f('context')
  assert.deepEqual(initial.account.methods,['email_password','register','reset','link'])
  const before=count(t)
  assert.equal(before.customers,3)
  const negative=[]
  for(const body of [loginData(u,other.password),loginData(u,u.password,u.placeholder)]){
    negative.push(await f('auth/login',401,body))
  }
  assert.deepEqual(negative,['AUTH_FAILED','AUTH_FAILED'])
  assert.equal((await f('context')).session_state,'guest')
  const ask=identifier=>f(reset,202,{step:'request',identifier})
  const hidden=await verify(ask(address('missing',u.id)))
  assert.deepEqual(await verify(ask(u.placeholder)),hidden)
  const reg={name:'Synthetic QA',email:u.email,credential:randomUUID(),consent_rev,verification_ref:null}
  assert.deepEqual(await verify(f('auth/register',202,reg)),hidden)
  assert.deepEqual(count(t),before)
  u.inbox(null)
  emit('privacy-'+t.region,{unknown:202,placeholder:202,duplicate:202,attempts:negative,challenges:0})
  const member=await signed(api,u)
  const link=identifier=>member('auth/link',202,{method:'email',identifier,credential:u.password,consent_rev})
  await verify(link(u.linked))
  assert.equal(count(t).challenged,0)
  const next=address('expired',u.id)
  await verify(link(next))
  const linkTicket=u.inbox('link',next)
  fixture(t,'account','expired',{ref:linkTicket.challenge_ref})
  const expired=await member('auth/link',409,{...linkTicket,method:'email',consent_rev})
  assert.equal(expired,'STATE_CONFLICT')
  u.inbox(null)
  assert.equal((await member('context')).session_state,'authenticated')
  reg.email=address('new',u.id)
  await verify(f('auth/register',202,reg))
  const ticket=u.inbox('register',reg.email)
  const bad=await f('auth/register',409,{...reg,name:'Different',verification_ref:ticket.proof})
  assert.equal(bad,'STATE_CONFLICT')
  const result=await f('auth/register',201,{...reg,verification_ref:ticket.proof})
  assert.equal(result.next,'login')
  const otherAccount=await signed(api,{email:reg.email,password:reg.credential})
  assert.notEqual(member.ref,otherAccount.ref)
  const after=count(t)
  assert.equal(after.customers,4)
  assert.equal(after.links,2)
  assert.equal(after.verified,1)
  assert.deepEqual(await verify(ask(u.email)),hidden)
  emit('account-'+t.region,{before,after,link:{bound:202,new:202,expired},register:{changed:bad,created:201,sameNameIndependent:true}})
  return {member,f,api,challenge:u.inbox('reset')}
}

async function accounts(unchanged,target,first,second){
  const repeat=process.argv.includes("second")
  if(repeat){[unchanged,target,first,second]=[target,unchanged,second,first]}
  const a=await openAccount(unchanged,first,target)
  const b=await openAccount(target,second,unchanged)
  assert.notEqual(a.member.ref,b.member.ref)
  const confirm=(state,ticket,code)=>state.f(reset,code,{step:'confirm',...ticket,new_credential:target.next})
  const refused=await Promise.all([confirm(a,b.challenge,409),confirm(b,a.challenge,409)])
  assert.deepEqual(refused,['STATE_CONFLICT','STATE_CONFLICT'])
  for(const who of [unchanged,target])assert.equal(count(who.t).verified,1)
  assert.equal((await confirm(b,b.challenge,200)).next,'login')
  assert.equal((await b.f('context')).session_state,'guest')
  assert.equal(await confirm(b,b.challenge,409),'STATE_CONFLICT')
  assert.equal((await b.member('context')).session_state,'guest')
  assert.equal((await a.member('context')).session_state,'authenticated')
  assert.equal(await b.f('auth/login',401,loginData(target)),'AUTH_FAILED')
  assert.equal(await a.f('auth/login',401,loginData(unchanged,target.next)),'AUTH_FAILED')
  const restored=await signed(second,{...target,password:target.next})
  const untouched=await signed(first,unchanged)
  assert.equal(restored.ref,b.member.ref)
  assert.equal(untouched.ref,a.member.ref)
  const snapshot=[count(unchanged.t),count(target.t)]
  assert.deepEqual(snapshot.map(x=>[x.customers,x.verified,x.links]),[[4,1,2],[4,2,2]])
  const results={refused,resetRegion:target.t.region,resetCode:200,replayedProof:409,staleLogin:401,priorSession:'guest',
    unchangedRegion:unchanged.t.region,independentSession:'authenticated',oldLogin:200,newLogin:200,independent:true,snapshot}
  save('accounts',results)
  emit('T04.6',results)
  target.password=target.next
}

async function inquiries(u,first,second){
  const t=u.t,market=primary(t)
  const before=count(t)
  const repeat=process.argv.includes("second")
  const [a,b]=await Promise.all([signed(repeat?second:first,u,repeat?'ja':'zh'),signed(repeat?first:second,u,'en')])
  assert.equal(a.ref,b.ref)
  const normal={kind:'client',source:'pc.test',consent_rev,flow:'rent',area_ref:u.area,locale:'zh',
    contact:{name:'Synthetic QA',email:u.email},message:'合成会展租赁咨询'}
  if(repeat){
    normal.locale='ja'
    normal.message='合成展示会のレンタル相談'
  }
  const body={...normal,kind:'project',submission_id:market+'.'+randomUUID(),
    project:{v:1,revision:1,original:normal.message,facts:{days:2},selected_ids:[],customer_confirmed:true}}
  const key=randomUUID()
  const receipt=await Promise.all([a('inquiries',202,body,{key}),b('inquiries',202,body)])
  assert.equal(receipt[0].ref,receipt[1].ref)
  assert.deepEqual(receipt.map(r=>r.replayed).sort(),[false,true])
  const after=count(t)
  emit('concurrent-'+t.region,{receipt,after})
  assert.equal(after.projects,1)
  assert.equal(after.publications,1)
  assert.equal(after.jobs,1)
  const [retried,reposted]=await Promise.all([a('inquiries',202,body,{key}),b('inquiries',202,body)])
  for(const r of [retried,reposted]){
    assert.equal(r.replayed,true)
    assert.equal(r.ref,receipt[0].ref)
  }
  const changed={...body,message:'另一个主题'}
  assert.equal(await b('inquiries',409,changed),'SUBMISSION_CONFLICT')
  assert.equal(await a('inquiries',409,changed,{key}),'IDEMPOTENCY_CONFLICT')
  const guest=client(first)
  await guest('context')
  assert.equal(await guest('inquiries',409,body),'SUBMISSION_CONFLICT')
  assert.equal(await guest('inquiries/'+retried.ref,404),'NOT_FOUND')
  assert.equal((await b('inquiries/'+retried.ref)).ref,retried.ref)
  assert.deepEqual(after,count(t))
  const other={...body,submission_id:market+'.'+randomUUID()}
  // 丢弃第一次客户端回执，消费者只能拿原提交号重新提交。
  await a('inquiries',202,other)
  const lost=count(t)
  const replay=await b('inquiries',202,other)
  assert.equal(replay.replayed,true)
  assert.notEqual(replay.ref,retried.ref)
  assert.equal(replay.ref,lost.leads[1].ref)
  assert.deepEqual(count(t),lost)
  const plain=await a('inquiries',202,normal)
  const merged=await b('inquiries',202,normal)
  assert.equal(merged.merged,true)
  assert.equal(plain.ref,merged.ref)
  assert.ok(![replay.ref,retried.ref].includes(plain.ref))
  const queued=count(t)
  assert.deepEqual([queued.inquiries,queued.projects,queued.publications,queued.jobs,queued.notices,queued.merged],[3,2,3,3,0,1])
  const work=()=>consume(t,'pc_notice',['inquiry.received'])
  const firstRun=work()
  const served=count(t)
  assert.equal(served.notices,3)
  assert.equal(served.jobs,0)
  const secondRun=work()
  assert.deepEqual(count(t),served)
  save('inquiries-'+t.region,{keyDigest:sha(key),before,receipt,after,retried,reposted,lost,replay,plain,merged,queued,firstRun,secondRun,served})
  emit('T08.3-'+t.region,{concurrent:[202,202],changed:409,otherOwner:404,retry:retried.replayed,otherProject:replay.replayed,
    projects:served.projects,contacts:served.inquiries-served.projects,notices:served.notices,workers:[firstRun.exit,secondRun.exit]})
}

await run(async(cn,intl)=>{
  const sample=randomUUID().slice(0,8)
  const [domestic,foreign]=[cn,intl].map(t=>{
    initialize(t,['pc.identity','pc.assets','pc.inquiries','pc.conversions'])
    const u=identity(t,sample)
    emit('fixture-'+t.region,{target:sha(u.email).slice(0,12),before:count(t)})
    return u
  })
  const errors=[]
  const test=async(key,body)=>{
    try{await body()}catch(e){errors.push(e);emit('failed-'+key,safeError(e))}
  }
  const choice=process.argv[6]
  if(choice!=='leads')await test('T04.6',()=>server(cn,a=>server(intl,b=>accounts(domestic,foreign,a,b),
      {account:'pc_http',flags:foreign.flags}),{account:'pc_http',flags:domestic.flags}))
  if(choice!=='credentials')for(const u of [domestic,foreign]){
    const options={account:'pc_intake',caps:{rent:['display','consult']},events:['inquiry.received'],
      flags:{...u.flags,PC_INQUIRY_POLICY:policy(u.t,{writer:'pc-web.v1',client:true,project:true,intake:true})}}
    const other=u===domestic?intl:cn
    const previous=count(other)
    await test('T08.3-'+u.t.region,()=>server(u.t,a=>server(u.t,b=>inquiries(u,a,b),options),options))
    assert.deepEqual(count(other),previous)
  }
  if(errors.length)throw new AggregateError(errors,'see independent evidence')
})
