import assert from 'node:assert/strict'
import {emit,save,qa,legacy,run,safeError} from './run.mjs'
import {server} from './http.mjs'
import {pc,state} from './storefront.mjs'
import {prepare,review} from './certificate.mjs'
import {purchase} from './purchase-proof.mjs'
import {issue,buyerScreen} from './receipt.mjs'
import {office} from './office.mjs'

await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const before=await legacy(cn,old)
  const errors=[]
  const step=async(label,work)=>{
    try{await work(); emit('checked',label);return true}
    catch(error){errors.push(error);emit('failed-'+label,safeError(error));return false}
  }
  let s
  try{
    if(process.argv.includes('installer'))await step('install-protection',async()=>{
      const {installation}=await import('./installer-test.mjs')
      installation(intl)
    })
    s=await prepare(cn,intl,old)
    await server(intl,async api=>{
      const proof=await purchase(s,api)
      await step('order-snapshot',proof.compareOrder)
      const issued=await step('single-use',()=>issue(s,proof))
      if(issued){
        const inventory=state(s.t)
        emit('inventory-after-receipt',{reserved:inventory.reserved,stock:inventory.inventory,entries:inventory.facts.length})
        assert.deepEqual(inventory.reserved,proof.inventory.reserved)
        assert.deepEqual(inventory.inventory,proof.inventory.inventory)
        await step('browser-receipt',()=>buyerScreen(s,proof.row))
      }
      let denied
      if(issued&&process.argv.includes('another'))await step('hold',async()=>{
        const {reserveDownload}=await import('./hold-download.mjs')
        denied=await reserveDownload(s,proof)
      })
      await step('freeze',async()=>{
        const {ref,version}=s.license
        await office(s,async(maker,checker)=>{
          const row=await checker.post('skill-decisions/'+ref+'/freeze',{version,kind:'license'},200)
          assert.equal(row.status,'revoked')
        },'pc_cert',s.cert)
        const after=await proof.a('entitlements/'+proof.ref)
        assert.deepEqual(after.allowed_actions,[])
        assert.equal(after.asset_ref,undefined)
        const stopped=review(s)
        assert.equal(stopped.skill_entitlements,1)
        assert.equal(stopped.deploy_task,0)
        emit('revoked',{reason:after.reason,retained:after.last_delivery?.customer_report})
        if(denied)await denied()
      })
    },pc(s,{inspect:process.argv.includes('inspect')}))
  }finally{
    if(s)save('licence-final',{ledger:state(intl),rights:review(s)})
    assert.deepEqual(before,await legacy(cn,old))
    emit('CN-restored',before)
  }
  if(errors.length)throw new AggregateError(errors,'licence checks retained')
})
