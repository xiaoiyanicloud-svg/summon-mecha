import assert from 'node:assert/strict'
import {emit,save} from './run.mjs'
import {fixture} from './http.mjs'
import {state,market} from './storefront.mjs'
import {turn,session,ask,choice} from './advisor-access.mjs'

export async function changes(s,a,check){
  const sale=s.item.source
  const refs={partner:s.sample.qaPartner.ref,sku:s.item.offer.ref,capacity:sale.capability_ref,licence:sale.source_ref}
  for(const [key,ref] of Object.entries(refs)){
    await check('supply-'+key,async()=>{
      const before=state(s.t)
      const initial=await a(turn,200,ask(s.u.area,choice(s)))
      assert.equal(initial.verification.cards.length,1)
      const restore=mode=>fixture(s.t,'scope',mode,{object:key,ref,market})
      const changed=restore('pause')
      try{
        const prior=await a(session(initial))
        const current=await a(turn,200,ask(s.u.area,choice(s),'ja'))
        const available=await a('availability',null,{...choice(s),plan:{area_ref:s.u.area,mode:'onsite',quantity:1,flow:'buy'}},{raw:true})
        const summary=v=>({reasons:v.reason_codes,options:v.verification.cards.length,stale:v.invalidated,handed:v.handoff?.selected_ids?.length??0})
        const result={key,changed,old:summary(prior),fresh:summary(current),availability:available.status,decision:available.json.data?.decision}
        emit('supply-revocation',result)
        save('supply-'+key,result)
        assert.ok([403,404,409].includes(available.status)||available.status===200&&available.json.data.decision!=='CHECKOUT')
        assert.ok(prior.invalidated.includes('candidateOptions'))
        for(const response of [prior,current]){
          assert.deepEqual(response.verification.cards,[])
          assert.equal(response.catalog_version,null)
          assert.equal(response.handoff?.selected_ids?.length??0,0)
          const body=JSON.stringify(response)
          assert.ok(!body.includes('76000')&&!body.includes('USD'))
        }
      }finally{
        const revert=restore('restore')
        assert.equal(revert.to,changed.from)
        const back=await a(session(initial))
        assert.equal(back.verification.cards.length,1)
        assert.equal(back.verification.cards[0].public_id,s.item.product_ref)
      }
      const after=state(s.t)
      for(const n of ['orders','inventory','reserved','facts','shipments','rights'])assert.deepEqual(after[n],before[n])
    })
  }
}
