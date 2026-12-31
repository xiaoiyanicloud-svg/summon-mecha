import assert from 'node:assert/strict'
import {login} from './receipt.mjs'
import {server,webBridge} from './http.mjs'
import {siteTest,emit,save} from './run.mjs'
import {pc} from './storefront.mjs'
import {shot,open} from './entry-checks.mjs'
import {prefix,langs} from './visible-catalog.mjs'

// 只核对本人订单的国际押金收据。页面不应从合计或退款申请推断已退资金。
export async function depositScreen(s,row,observed){
  const pages={catalog:true,services:{rent:true},account:true,orders:true}
  const proof=await siteTest(ws=>server(s.t,api=>webBridge({intl:api},pages,async(page,base)=>{
    const rows=[]
    try{
      await login(page,base,s)
      for(const lang of langs){
        const route=prefix(lang)+'/account/orders/'+row.ref+'/'
        await open(page,base,route)
        const pane=page.locator('#pc-content section.pc-stack').first()
        await pane.locator('h2').first().waitFor()
        const value=await pane.innerText()
        const evidence={lang,original:value.includes('USD 200.00'),goods:value.includes('USD 760.00'),
          returned:value.includes('USD 170.00'),deducted:value.includes('USD 30.00'),
          settled:/押金已结清|Deposit settled|保証金精算済み/.test(value),confirmed:observed.deposits[0].confirmed}
        rows.push(evidence)
        emit('buyer-deposit-'+lang,evidence)
        await shot(page,'deposit-order-'+lang,true)
      }
    }catch(e){await shot(page,'deposit-error',true);throw e}
    finally{save('deposit-ui',rows)}
    assert.ok(rows.length===3&&rows.every(x=>x.original&&x.goods&&x.returned&&x.deducted&&x.settled&&x.confirmed))
  },fn=>fn(ws)),pc(s,{origin:ws.base})))
  save('deposit-browser',proof)
}
