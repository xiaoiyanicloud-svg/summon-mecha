import assert from 'node:assert/strict'
import {generateKeyPairSync,sign} from 'node:crypto'
import {emit,save,sha} from './run.mjs'
import {fixture} from './http.mjs'
import {market,store,uuid} from './storefront.mjs'
import {publish,accept} from './digital-publish.mjs'
import {office} from './office.mjs'
const normalize=v=>Array.isArray(v)?v.map(normalize):v&&typeof v==='object'?Object.fromEntries(
  Object.keys(v).sort().map(k=>[k,normalize(v[k])])):v
const access={maker:['skill.read'],checker:['catalog.master.read','catalog.asset.accept','catalog.asset.verify',
  'skill.read','skill.license.review','skill.device.review','skill.freeze']}
const extra=['catalog.stream','catalog.assets','catalog.consumer','pc.proofs','pc.skills','pc.packages','pc.skill_safety']
export const review=(s,stage='read')=>fixture(s.t,'rights',stage)
export const amount=process.argv.includes('another')?81477:76000
function attest(s,details,batch,receipt){
  const common={issuer_ref:uuid(),approved:true,market,region:'INTL',valid_from:'2025-01-01T00:00:00Z',valid_to:'2097-01-01T00:00:00Z',
    model_ref:batch.tech.model_ref,model_key:details.model}
  const claim={...common,ref:uuid(),kind:'device',customer_id:101,device_id:details.device,exclusive:true,transfer:'none',
    registry_ref:uuid(),hardware_hash:details.hardware_hash,owner_hash:details.owner_hash,firmware:details.firmware}
  const grant={...common,ref:uuid(),kind:'license',area_ref:s.u.area,mode:'onsite',level:'L1',purchase:true,download:true,
    delivery_channel:'app',public_id:s.item.product_ref,receipt_ref:receipt.ref,version:batch.tech.skill_version,firmware:[details.firmware],
    manual:{zh:'纯文本验收凭据',en:'Plain text receipt only',ja:'テキストのみ'},sha256:details.digest,license_ref:batch.tech.license_ref}
  const {publicKey,privateKey}=generateKeyPairSync('ed25519')
  const key=publicKey.export({type:'spki',format:'der'}).subarray(-32).toString('base64')
  const evidence=Object.fromEntries([claim,grant].map(payload=>[payload.ref,{payload,
    signature:sign(null,Buffer.from('pc.skill.v1|'+JSON.stringify(normalize(payload))),privateKey).toString('base64')}]))
  const env={PC_SKILL_EVIDENCE:JSON.stringify({[market]:evidence}),PC_SKILL_AUTHORITY_PUBLIC:key,
    PC_SKILL_MARKETS:market,PC_SKILL_SALES_MARKETS:market,PC_SKILL_DELIVERY_MARKETS:market,
    PC_CATALOG_ASSET_MAX_BYTES:'1048576',PC_CATALOG_MAX_AGE_SECONDS:'1800'}
  const cert={...env,PC_SKILL_ADMIN_MARKETS:market,PC_SKILL_LICENSE_MARKETS:market,PC_DEVICE_REVIEW_MARKETS:market,PC_SKILL_FREEZE_MARKETS:market}
  return {claim,grant,env,cert}
}

export async function prepare(cn,intl,old){
  const sample='Synthetic commercial licence '+uuid()+'\n'
  const s=await store(intl,{flow:'skills',amount,access,extra})
  const batch=await publish(cn,intl,old,sample)
  const info=fixture(intl,'rights','seed',{sample,assetRef:batch.tech.asset_ref})
  assert.equal(info.digest,sha(sample))
  emit('test-fixture',{synthetic:info.test_fixture,hardwareTested:info.hardware_tested,version:info.version,
    asset:info.asset,bytes:sample.length,digest:info.digest})
  const {release,tech}=batch
  assert.equal(info.digest,tech.content_sha256)
  const receipt=accept(intl,s.users,'accept',release,tech,info.asset)
  const check=accept(intl,s.users,'verify',release,tech,info.asset)
  assert.equal(receipt.status,'accepted')
  assert.equal(check.status,'verified')
  assert.equal(check.ref,receipt.ref)
  assert.equal(check.bytes,sample.length)
  emit('receipt-verified',{ref:receipt.ref,asset:tech.asset_ref,status:check.status,bytes:check.bytes})
  const {claim,grant,env,cert}=attest(s,info,batch,receipt)
  Object.assign(s.flags,env)
  await office(s,async(maker,checker)=>{
    const claims='skill-decisions/claims',licenses='skill-decisions/licenses'
    await maker.post(claims,{evidence_ref:claim.ref},403)
    await maker.post(licenses,{evidence_ref:grant.ref},403)
    const registered=await checker.post(claims,{evidence_ref:claim.ref},201)
    assert.equal(registered.status,'confirmed')
    const license=await checker.post(licenses,{evidence_ref:grant.ref},201)
    assert.equal(license.status,'approved')
    s.license=license
    emit('review-actions',{denied:[403,403],claim:registered.status,license:license.status,synthetic:true})
  },'pc_cert',cert)
  const start=review(s)
  assert.equal(start.pc_skill_decisions,2)
  assert.equal(start.deploy_task,0)
  assert.equal(start.skill_entitlements,0)
  save('before-purchase',start)
  return Object.assign(s,{sample,info,batch,receipt,cert})
}
