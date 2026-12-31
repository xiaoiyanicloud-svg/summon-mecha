import assert from 'node:assert/strict'
import path from 'node:path'
import {emit,out,safeError,save,sha} from './run.mjs'
import {choose} from './http.mjs'
import {flows,langs,routes,prefix,service} from './visible-catalog.mjs'

const tri=(lang,flow)=>routes[flow][langs.indexOf(lang)]
const empty=['当地暂无可核实的产品。','No verified products for this area.','この地域で確認済みの製品はありません。']
export const shot=(page,name,fullPage=false)=>page.screenshot({path:path.join(out,name+'.jpg'),type:'jpeg',quality:83,fullPage,animations:'disabled'})
export async function open(page,base,url){
  const r=await page.goto(base+url,{waitUntil:'domcontentloaded',timeout:32000})
  assert.equal(r.status(),200,url)
  assert.equal(new URL(r.url()).pathname,url.split('?')[0])
}
async function identity(page,lang,flow){
  const root=page.locator('#main')
  await root.locator('h1').first().waitFor()
  assert.equal(await root.getAttribute('data-page'),'service')
  assert.equal(await root.getAttribute('data-ref'),flow)
  assert.equal(await page.locator('html').getAttribute('data-lang'),lang)
  assert.equal((await root.locator('h1').first().textContent()).trim(),tri(lang,flow))
}
async function readRoute(page,lang,flow,sample){
  await identity(page,lang,flow)
  const body=page.locator('#pc-content')
  const list=body.locator('select[name=product]')
  await list.waitFor()
  const product=sample.product_ref
  const available=flow==='rent'
  if(available){
    await list.locator('option[value="'+product+'"]').waitFor({state:'attached'})
    assert.equal((await list.locator('option').count()),2)
    assert.equal(await list.locator('option').last().textContent(),sample.name[lang].title)
  }else{
    await body.getByText(empty[langs.indexOf(lang)],{exact:false}).first().waitFor()
    assert.equal(await list.locator('option').count(),1)
  }
  const state=await page.evaluate(()=>{
    const c=window.Pc.context
    const form=document.querySelector('#pc-content form')
    return {market:c.market,locale:c.locale,region:c.region,area:c.area.area_ref,ceiling:c.features?.rent,
      submitDisabled:form.querySelector('button[type="submit"]').disabled,condition:form.querySelector('p')?.textContent,
      options:[...form.querySelector('select[name=product]').options].map(x=>x.value),
      contacts:document.querySelectorAll('#pc-content a[href$="#pc-contact"]').length,
      checkout:document.querySelectorAll('#pc-content a[href*="/checkout/"]').length}
  })
  assert.equal(state.market,sample.market)
  assert.equal(state.area,sample.area_ref)
  assert.equal(state.locale,lang)
  assert.equal(state.region,sample.market==='test-cn'?'CN':'INTL')
  assert.deepEqual(state.ceiling,['display'])
  assert.ok(state.submitDisabled&&state.contacts>=1&&state.condition.length&&state.checkout===0)
  return state
}
async function interrupted(page,tag,rows){
  const dom=await page.evaluate(()=>({path:location.pathname,lang:document.documentElement.dataset.lang,
    flow:document.querySelector('#main')?.dataset.ref,pc:typeof window.Pc,market:window.Pc?.context?.market,
    entries:[...document.querySelectorAll('a[data-pc-flow]')].map(a=>[a.dataset.pcFlow,!!a.getClientRects().length]),
    text:document.querySelector('#pc-content')?.textContent.slice(0,210)}))
  emit('repeated-route-failure',{tag,dom})
  save('partial-grid',rows)
  throw new Error('Repeated route failure: '+tag)
}
export async function matrix(page,base,products,log){
  page.setDefaultTimeout(11500)
  const rows=[],issues=[],unknown=[]
  for(const lang of langs){
    for(const flow of flows){
      const tag='ask-'+flow+'-'+lang
      try{
        await open(page,base,service(lang,flow))
        await identity(page,lang,flow)
        const prompt=page.locator('#pc-content button.pc-primary')
        await prompt.waitFor()
        assert.equal(await page.evaluate(()=>window.Pc.context),null)
        assert.equal(await page.locator('#pc-content form').count(),0)
        assert.ok(await page.locator('#pc-content a[href$="#pc-contact"]').count())
        unknown.push({lang,flow,call:await prompt.textContent(),title:tri(lang,flow)})
      }catch(e){
        issues.push(tag)
        emit(tag,safeError(e))
        if(issues.length<=3)await shot(page,tag)
        if(issues.length>=2)await interrupted(page,tag,unknown)
      }
    }
  }
  save('unknown-market',unknown)
  emit('unknown-market',{observed:unknown.length,failures:issues.length})
  for(const [zone,record] of Object.entries(products)){
    await choose(page,base,record.market)
    for(const lang of langs){
      const home=prefix(lang)+'/'
      await open(page,base,home)
      for(const flow of flows){
        const index=log.length
        const url=service(lang,flow)
        const tag=[zone,lang,flow].join('-')
        const entry={zone,lang,flow,path:url,title:tri(lang,flow)}
        try{
          const button=page.locator('a[data-pc-flow="'+flow+'"]')
          assert.equal(await button.count(),1)
          await button.waitFor()
          assert.equal(await button.getAttribute('href'),url)
          await button.click()
          await page.waitForURL(base+url)
          entry.clicked=await readRoute(page,lang,flow,record)
          await page.goBack({waitUntil:'domcontentloaded'})
          assert.equal(new URL(page.url()).pathname,home)
          entry.back=true
          await open(page,base,url)
          entry.direct=await readRoute(page,lang,flow,record)
          assert.deepEqual(entry.direct,entry.clicked)
          const requests=log.slice(index).filter(x=>x[2]?.endsWith('/products')||x[2]?.endsWith('/context'))
          assert.ok(requests.filter(x=>x[2].endsWith('/products')).length>=2)
          assert.ok(requests.every(r=>r[0]===zone&&r[2].startsWith('/pc-api/v1/'+record.market+'/')&&r[3]===200))
          entry.requests=requests.length
          entry.ok=true
          if(flow==='rent'&&lang==='zh')await shot(page,'form-'+zone)
        }catch(e){
          issues.push(tag)
          entry.failure=safeError(e)
          emit('failed-'+tag,entry.failure)
          if(issues.length<=8)await shot(page,'failure-'+tag)
          if(issues.length>=3&&!rows.at(-1)?.ok)await interrupted(page,tag,[...rows,entry])
        }
        rows.push(entry)
        if(!entry.ok)await open(page,base,home)
        else await page.goBack({waitUntil:'domcontentloaded'})
      }
      emit('six-'+zone+'-'+lang,{passed:rows.slice(-6).filter(x=>x.ok).length,issues:issues.slice(-3)})
      save('six-'+zone+'-'+lang,rows.slice(-6))
    }
  }
  save('discovery-entries',{unknown,rows,issues})
  assert.equal(rows.length,36)
  assert.equal(unknown.length,18)
  assert.deepEqual(issues,[])
}
