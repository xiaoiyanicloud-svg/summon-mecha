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
export function accept(t,users,mode,release,tech,asset,expected=null) {
  const {pin}=registration(t)
  const run=regionalRuntime(t,{...pin,role:'deploy',user:t.accounts.deploy.name},'deploy','deploy')
  const input=JSON.stringify({market:'test-a',region:'INTL',subject:users.approver,mode,master_uuid:release.master_uuid,
    version:1,digest:release.digest,asset_ref:tech.asset_ref,license_ref:tech.license_ref,purpose:'delivery',skill_asset_id:asset})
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
  return value.result
}



export async function publish(cn,intl,old,sample){
    const users=actors()
    publisher(cn,old.password,users,true)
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


    const model=draft()
    model.data.technical.model_code='mock'
    const payload=draft()
    payload.kind='skill'
    payload.data.titles={zh:'非执行性合成资料',en:'Synthetic text only',ja:'テスト用テキスト'}
    let first,second
    await approve(async publish=>{
      first=await publish(model)
      payload.data.technical={model_ref:first.master_uuid,skill_version:'1.0.0',channel:'stable',
        license_mode:'per_device',compatibility_sha256:digest('Synthetic printed text'),
        asset_ref:randomUUID(),role:'finished_package',content_sha256:digest(sample),license_ref:randomUUID()}
      second=await publish(payload)
    })
    let delta
    await service(cn,async send=>{delta=await worker(intl,normal(send),true,null,{})})
    assert.equal(delta.changes.added,2)
    assert.equal(delta.changes.cursor,2)
    const files=registration(intl).pin.resources.root
    fs.writeFileSync(path.join(files,'files','catalog-in-'+payload.data.technical.asset_ref),sample,{flag:'wx'})
    emit('catalog-commercial',{model:first.master_uuid,data:second.master_uuid,changes:delta.changes,
      sha256:digest(sample),bytes:sample.length})
    return {release:second,tech:payload.data.technical}
}
