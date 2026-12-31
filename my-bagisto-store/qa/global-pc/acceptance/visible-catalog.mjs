import assert from 'node:assert/strict'
import {qa,emit,save,legacy,registration,deploy} from './run.mjs'
const {actors}=await qa('catalog-tools')
const {asOperator,bootstrap,command,decision,headers,listingBody,marketState,offerBody,record,runMarket,supply,withOperators}=await qa('market-tools')
const {local}=await qa('staff')

export const flows=['rent','buy','skills','develop','parts','support']
export const langs=['zh','en','ja']
export const routes={rent:['机器人租赁','Robot rental','レンタル'],buy:['机器人购买','Buy robots','ロボット購入'],
  skills:['技能升级','Skill upgrades','機能追加'],develop:['定制开发','Custom development','個別開発'],
  parts:['配件与套件','Parts & kits','部品・キット'],support:['部署与运维','Setup & support','導入・保守']}
export const label=(code,lang)=>({zh:'合成 ',en:'Test ',ja:'テスト '}[lang]+code)
export const prefix=lang=>lang==='zh'?'':'/'+lang
export const service=(lang,key)=>prefix(lang)+'/services/'+key+'/'
export const flags=t=>({PC_CATALOG_MARKETS:local(t),PC_PARTNER_MARKETS:local(t),PC_CATALOG_MAX_AGE_SECONDS:'1800'})
export async function visible(t,old){
  const users=actors()
  const sample=bootstrap(t,old.password,users)
  const {product_ref,translations}=sample
  const put=(mode,data)=>record(t,command(t,users.localuser,mode,data))
  const locale=put('localize',{product_ref,translations})
  const fields=listingBody(product_ref,locale.translation_refs)
  let listing,offer,source
  await runMarket(t,old,base=>withOperators(t,base,old,async ops=>{
    source=await supply(t,base,ops,users,sample)
    put('source',source)
    await asOperator(t,base,ops,'localuser',async({post})=>{
      listing=await post('listings',fields,201)
      offer=await post('offers',offerBody(listing.ref,source),201)
      assert.equal(offer.status,'ready')
      assert.equal(await post('listings/'+listing.ref+'/publish',decision(2),403),'ACTION_DENIED')
    })
    await asOperator(t,base,ops,'approver',async({post})=>{
      const ack=await post('listings/'+listing.ref+'/publish',decision(2),200)
      assert.equal(ack.status,'published')
    })
  }))
  const result={market:local(t),product_ref,offer:offer.ref,listing:listing.ref,area_ref:sample.areas[0],name:translations}
  emit('market-visible',result)
  save('published-'+t.region,result)
  return result
}
