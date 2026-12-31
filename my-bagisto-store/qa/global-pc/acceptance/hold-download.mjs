import assert from 'node:assert/strict'
import {emit} from './run.mjs'
import {server} from './http.mjs'
import {uuid,pc} from './storefront.mjs'
import {review} from './certificate.mjs'

// 只验证纸面合成订单的下载许可。上一个下载已消费，这一张在撤回前保持有效和未使用。
export async function reserveDownload(s,{a,device_ref,ref}){
  const prefix='entitlements/'+ref
  const scope=work=>server(s.t,work,pc(s,{account:'pc_receipt'}))
  const body=await scope(async via=>{
    const q=await a(prefix,200,undefined,{via})
    assert.ok(q.allowed_actions.includes('acknowledge'))
    assert.equal(q.last_delivery.customer_report,'not_installed')
    const risk={version:q.version,device_ref,confirmed:true,digest:q.digest,checked:q.disclosure.items.map(x=>x.key)}
    const ack=await a(prefix+'/risk-acknowledgments',201,risk,{via})
    const payload={version:q.version,device_ref,delivery_channel:'app',asset_ref:q.asset_ref,risk_ack_ref:ack.risk_ack_ref}
    const key=uuid()
    const receipt=await a(prefix+'/delivery',201,payload,{via,key})
    assert.equal(receipt.status,'issued')
    assert.equal((await a(prefix+'/delivery',201,payload,{via,key})).download_ref,receipt.download_ref)
    assert.equal(review(s).pc_skill_deliveries,3)
    emit('before-freeze',{downloads:3,used:1,live:1,ack:true,expires:receipt.expires_at})
    return {payload,key,receipt}
  })
  return ()=>scope(async via=>{
    const {payload,key,receipt}=body
    assert.ok(Date.parse(receipt.expires_at)>Date.now())
    const reject=async(request)=>{
      const v=await request
      assert.ok([403,404,409].includes(v.status),'expected authorization refusal, got '+v.status)
      assert.ok(v.json.error?.code)
      assert.equal(v.headers['content-disposition'],undefined)
      assert.ok(!v.text.includes(s.sample))
      assert.ok(!v.json.data?.download_ref)
      assert.ok(!['DELIVERY_EXPIRED','FEATURE_DISABLED'].includes(v.json.error.code))
      return [v.status,v.json.error.code]
    }
    const link=await reject(a(prefix+'/downloads/'+receipt.download_ref,null,undefined,{via,raw:true}))
    const replay=await reject(a(prefix+'/delivery',null,payload,{via,key,raw:true}))
    const fresh=await reject(a(prefix+'/delivery',null,{...payload,version:receipt.version},{via,raw:true}))
    assert.ok(Date.parse(receipt.expires_at)>Date.now())
    const after=review(s)
    assert.equal(after.pc_skill_deliveries,3)
    assert.equal(after.issued.filter(x=>x.status==='served').length,1)
    assert.equal(after.issued.find(x=>x.ref===receipt.delivery_ref).served_at,null)
    assert.equal(after.pc_installation_reports,1)
    assert.equal(after.skill_entitlements,1)
    assert.equal(after.deploy_task,0)
    emit('freeze-no-reuse',{link,replay,fresh,unexpired:true,consumed:1,reports:1,tasks:0,rights:1})
  })
}
