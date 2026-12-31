import assert from 'node:assert/strict'
import {randomUUID as uuid} from 'node:crypto'
import {qa,emit,save,safeError,deploy,registration,legacy,run} from './run.mjs'
import {fixture,server} from './http.mjs'
import {identity} from './identities.mjs'
import {edges,intake} from './lead-edges.mjs'
import {claim} from './lead-claim.mjs'
import {convert,partner,options} from './lead-convert.mjs'
import {follow} from './lead-follow.mjs'
const {bootstrap}=await qa('market-tools')
const {actors}=await qa('catalog-tools')
const {prepareLegacy}=await qa('profile')

await run(async(cn,t)=>{
  const old=prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const access={localuser:['inquiry.read','inquiry.follow','inquiry.contact'],approver:['inquiry.read']}
  bootstrap(t,old.password,actors(),access)
  deploy(t,{...registration(t).pin,modules:['market.prices','market.resources','market.calendars','pc.identity','pc.assets','pc.inquiries',
    'pc.followups','pc.proofs','pc.conversions','pc.cooperation','pc.orders','pc.cancellations','pc.rentals','intl.orders','intl.funds']})
  const u=identity(t,uuid().slice(0,8))
  const errors=[]
  const test=async(label,work)=>{
    try{return await work()}catch(e){emit('failed-'+label,safeError(e));errors.push(e)}
  }
  const counters=()=>fixture(t,'conversion','read')
  const before=counters()
  const setup=options(u)
  await server(t,async api=>{
    if(!process.argv.includes('focused'))await edges(u,api,errors)
    else await test('report-path',async()=>{
      const {proveRedirect}=await import('./report-path.mjs')
      await proveRedirect(u,api)
    })
    await server(t,async via=>{
      const c=await test('claim',()=>claim(u,api,via,errors))
      if(c&&!process.argv.includes('focused'))await test('convert',()=>convert(u,api,via,setup,c))
      await test('cooperation',()=>partner(u,api,via))
    },setup.config)
    if(!process.argv.includes('focused'))await test('followups',()=>follow(u,old,api))
  },intake(u))
  const after=counters()
  save('lead-counters',{before,after})
  for(const k of ['orders','payment_attempts','payment_transaction','stock','reserved','product_ordered_inventories']){
    assert.deepEqual(after[k],before[k],k)
  }
  emit('unaffected',{orders:after.orders,payments:after.payment_attempts,inventoryUnchanged:true,
    claims:after.inquiry_claims,requests:after.scene_requests,contacts:after.inquiry_followups,partners:after.pc_cooperation_intakes})
  assert.deepEqual(await legacy(cn,old),baseline)
  if(errors.length)throw errors[0]
})
