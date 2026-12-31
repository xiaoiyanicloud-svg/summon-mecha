import assert from 'node:assert/strict'
import {randomUUID as uuid} from 'node:crypto'
import {emit,save} from './run.mjs'
import {request,project,intake} from './lead-edges.mjs'
import {fixture,server} from './http.mjs'
import {signed,policy,consent_rev} from './identities.mjs'
const state=t=>fixture(t,'conversion','read')
export function options(user){
  const {scene_id,revision_id}=fixture(user.t,'conversion','seed')
  const entry={scene_id,revision_id,scene_ref:uuid(),scene_revision_ref:uuid(),enabled:true}
  const config=intake(user,'pc_claim')
  config.flags.PC_REQUEST_POLICY=policy(user.t,{flows:{rent:entry}})
  config.flags.PC_COOPERATION_POLICY=policy(user.t,{types:{provider:true,integrator:true}})
  return {entry,config}
}
export async function convert(u,api,via,setup,customer){
  const s=u.t
  const {entry,config}=setup
  const {a,ref,version,contact,facts}=customer
  const peer=await signed(api,u,'ja')
  const requestBody={version,contact,facts,area_ref:u.area,scene_ref:entry.scene_ref,
    scene_revision_ref:entry.scene_revision_ref,flow:'rent',original_text:'合成站点临时服务需求'}
  const payload={...requestBody,target_kind:'scene_request',consent_rev:'scene-contact-v1',confirmation:true}
  const send=(body,status=201,r=ref)=>a('inquiries/'+r+'/convert',status,body,{via})
  const initial=state(s)
  await send({...payload,contact:{...contact,phone:''}},422)
  await send({...payload,confirmation:false},422)
  await send({...payload,version:version+10},409)
  await send({...payload,consent_rev:'not-current'},422)
  assert.equal(await send({...payload,scene_revision_ref:uuid()},409),'PROJECT_REVIEW_REQUIRED')
  const other=await a('inquiries',202,project(u))
  const before=await a('inquiries/'+other.ref)
  assert.equal(await send({...payload,version:before.version},422,other.ref),'SOURCE_REQUIRED')
  const denied=state(s)
  assert.equal(denied.inquiry_links,initial.inquiry_links)
  assert.equal(denied.scene_requests,initial.scene_requests)
  const result=await server(s,async alt=>{
    const p={...requestBody,inquiry_ref:ref,confirmed:true,consent_version:'scene-contact-v1'}
    return Promise.all([send(payload),peer('requests',201,p,{via:alt})])
  },config)
  assert.deepEqual(result.map(x=>x.replayed).sort(),[false,true])
  const [action,direct]=result
  assert.equal(action.target_ref,direct.request_ref)
  assert.equal(direct.state,'submitted')
  assert.equal((await send(payload)).request_ref,direct.request_ref)
  await send({...payload,original_text:'修改意图'},409)
  const after=state(s)
  assert.equal(after.inquiry_links,initial.inquiry_links+1)
  assert.equal(after.scene_requests,initial.scene_requests+1)
  assert.equal(after.scene_request_revisions,initial.scene_request_revisions+1)
  assert.equal(after.pc_scene_scopes,initial.pc_scene_scopes+1)
  save('simultaneous-conversion',{initial,denied,result,after})
  emit('verified-convert',{ref,missing:[422,422,409,422,409,422],concurrent:[201,201],replayed:result.map(x=>x.replayed),
    links:after.inquiry_links,requests:after.scene_requests,scope:after.pc_scene_scopes,confirmed:direct.request_ref})
}
export async function partner(u,api,via){
  const a=await signed(api,u)
  const data={...request(u),kind:'partner',source:'pc.inquiry'}
  const ack=await a('inquiries',202,data)
  const link='inquiries/'+ack.ref
  const item=await a(link)
  const contact={...data.contact,company:'Local Synthetic Ltd',phone:'+44 0000001234'}
  const body={version:item.version,confirmation:true,area_ref:u.area,target_kind:'cooperation',contact,consent_rev,
    facts:{type:'provider',direction:'合成展会咨询'}}
  const send=(v,status=201)=>a(link+'/convert',status,v,{via})
  await send({...body,contact:{...contact,company:''}},422)
  const before=state(u.t)
  let sent
  if(process.argv.includes('focused')){
    const key=uuid()
    const submit=(endpoint,status)=>a(link+'/convert',status,body,{via:endpoint,key})
    assert.equal(await submit(via,503),'REGION_UNAVAILABLE')
    assert.deepEqual(state(u.t),before)
    const actual=intake(u,'pc_cooperate')
    actual.flags.PC_COOPERATION_POLICY=policy(u.t,{types:{provider:true,integrator:true}})
    await server(u.t,async allowed=>{
      sent=await submit(allowed,201)
      assert.equal((await submit(allowed,201)).target_ref,sent.target_ref)
      emit('missing-lock-retry',{missingInsert:503,unchanged:true,sameKey:201})
    },actual)
  }else sent=await send(body)
  assert.equal(sent.target_kind,'cooperation')
  assert.equal((await send(body)).target_ref,sent.target_ref)
  const info=await a(link)
  assert.equal(info.links.length,1)
  assert.equal(info.links[0].status,'pending')
  const after=state(u.t)
  assert.equal(after.pc_cooperation_intakes,before.pc_cooperation_intakes+1)
  assert.equal(after.inquiry_links,before.inquiry_links+1)
  assert.equal(after.cooperation[0].legacy_id,null)
  emit('partner-review',{ref:sent.target_ref,status:info.links[0].status,retry:true,domestic:false})
}
