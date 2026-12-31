import assert from 'node:assert/strict'
import {run,emit,save,qa,legacy,safeError} from './run.mjs'
import {server} from './http.mjs'
import {state,market,store,pc,buyer,preview,order,pay} from './storefront.mjs'
import {follow} from './halt.mjs'
import {paymentEvent} from './gateway-check.mjs'
import {access} from './office.mjs'
import {afterSale,balances} from './finance.mjs'

await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const s=await store(intl,{access})
  s.flags.PC_INTL_CLAIM_MARKETS=market
  try{
    await server(intl,async api=>{
      const {a,address_ref}=await buyer(s,api)
      const row=await order(a,await preview(s,a,address_ref))
      const attempt=await pay(a,row)
      const event=paymentEvent(s,attempt)
      const errors=[]
      const check=async (label,work)=>{try{await work();emit('checked',label)}catch(error){
        errors.push(error);emit('failed-'+label,safeError(error))
      }}
      await follow({...s,afterSale},a,row,attempt,event,check)
      if(errors.length)throw new AggregateError(errors,'refund details retained')
    },pc(s))
  }finally{
    save('refund-final',state(intl))
    save('balances-final',balances(intl))
    assert.deepEqual(await legacy(cn,old),baseline)
    emit('CN-restored',baseline)
  }
})
