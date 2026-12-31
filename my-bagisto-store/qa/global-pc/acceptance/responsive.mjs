import assert from 'node:assert/strict'
import {emit,save,safeError} from './run.mjs'
import {open,shot} from './entry-checks.mjs'
import {langs,prefix,service} from './visible-catalog.mjs'

const widths=[1920,1440,1280,1024,720,375,360]
const primary=[1920,1440,1024,375]
export async function metrics(page,selector='#main'){
  return page.evaluate(async root=>{
    await document.fonts.ready
    await new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done)))
    const el=document.querySelector(root)
    const on=e=>!!(e?.getClientRects().length&&getComputedStyle(e).visibility!=='hidden')
    const pos=e=>{const r=e.getBoundingClientRect();return [Math.round(r.x),Math.round(r.width)]}
    const cols=q=>{
      const e=el.querySelector(q)
      if(!on(e))return []
      const style=getComputedStyle(e)
      return style.gridTemplateColumns.split(' ').map(parseFloat).filter(n=>n>0).map(Math.round)
    }
    const overflow=[]
    for(const x of el.querySelectorAll('h1,h2,h3,h4,button,select,input,textarea,dt,dd,p,strong,a,small,label,.pc-no-image')){
      if(!on(x)||x.closest('dialog:not([open])'))continue
      const rect=x.getBoundingClientRect()
      if(rect.x < -1 ||rect.right > innerWidth+1||x.clientWidth>0&&x.scrollWidth>x.clientWidth+2&&
        !['INPUT','TEXTAREA','SELECT'].includes(x.tagName)&&['hidden','clip'].includes(getComputedStyle(x).overflowX))
        overflow.push([x.tagName,x.className,...pos(x),x.scrollWidth])
    }
    return {width:innerWidth,scroll:document.documentElement.scrollWidth,main:pos(el),overflow,
      cols:cols('.pc-cards'),detail:cols('.pc-detail'),form:cols('.pc-split'),aside:on(el.querySelector('.pc-rail')),
      drawer:on(el.querySelector('.pc-open')),emptyImage:el.querySelector('.pc-no-image')?.textContent,
      cta:el.querySelectorAll('button,a').length}
  },selector)
}
export async function responsive(page,base,products,log,context){
  const result=[],errors=[]
  const model=products.intl
  const windows=async(kind,lang)=>{
    for(const w of widths){
      const name=kind+'-'+lang+'-'+w
      await page.setViewportSize({width:w,height:w>=1280?1000:820})
      const observed=await metrics(page)
      const row={name,...observed}
      result.push(row)
      if(lang==='zh'||primary.includes(w))await shot(page,name,true)
      try{
        assert.equal(observed.width,w)
        assert.ok(observed.scroll<=w+1)
        assert.deepEqual(observed.overflow,[])
        assert.ok(observed.cta>0)
        if(kind==='listing'){
          const n=w>=1680?4:w>=1280?3:w>720?2:1
          assert.equal(observed.cols.length,n)
          assert.equal(observed.drawer,w<=1024)
          assert.equal(observed.aside,w>1024)
          assert.ok(observed.emptyImage)
          if(observed.drawer){
            const btn=page.locator('button.pc-open')
            await btn.click()
            await page.locator('dialog.pc-drawer[open] .pc-filters').waitFor()
            await page.keyboard.press('Escape')
            await page.waitForFunction(()=>document.activeElement.matches('button.pc-open'))
            row.focusRestored=true
          }
        }else{
          assert.equal(kind==='form'?observed.form.length:observed.detail.length,w>1024?2:1)
          if(kind==='form'&&w<=375){
            const qty=page.locator('[name=quantity]').first()
            await qty.focus()
            await page.setViewportSize({width:w,height:420})
            await qty.scrollIntoViewIfNeeded()
            row.shortViewport=await qty.evaluate(input=>{
              const r=input.getBoundingClientRect()
              return r.top>=0&&r.bottom<=innerHeight&&input===document.activeElement&&
                document.elementFromPoint(r.left+r.width/2,r.top+r.height/2)===input
            })
            assert.equal(row.shortViewport,true)
          }
        }
      }catch(e){
        errors.push(name)
        row.failure=safeError(e)
        if(errors.length<=6)emit('layout-'+name,row)
      }
    }
    save('layout-'+kind+'-'+lang,result.filter(r=>r.name.startsWith(kind+'-'+lang+'-')))
    await page.setViewportSize({width:1440,height:960})
    await page.evaluate(()=>window.scrollTo(0,0))
  }
  for(const lang of langs){
    await open(page,base,prefix(lang)+'/products/?view=market&flow=rent')
    const item=page.locator('#pc-product-'+model.product_ref)
    await item.waitFor()
    assert.equal(await item.textContent(),model.name[lang].title)
    await windows('listing',lang)
    await item.click()
    await page.locator('.pc-detail').waitFor()
    await windows('detail',lang)
    await open(page,base,service(lang,'rent'))
    await page.locator('select[name=product] option[value="'+model.product_ref+'"]').waitFor({state:'attached'})
    await page.selectOption('select[name=product]',model.product_ref)
    await page.locator('form a[href*="/products/'+model.product_ref+'/"]').first().waitFor()
    await windows('form',lang)
    emit('layout-'+lang,{count:result.length,failures:errors.length})
  }
  // Chromium 页面缩放只记录视口变化与可见性，移动软键盘和浏览器原生 200% 缩放仍须独立实测。
  const cdp=await context.newCDPSession(page)
  try{
    await cdp.send('Emulation.setPageScaleFactor',{pageScaleFactor:2})
    const factor=await page.evaluate(()=>window.visualViewport.scale)
    assert.ok(Math.abs(factor-2)<0.01)
    await shot(page,'form-pinch-2')
    emit('page-scale',{factor,nativeZoom:false,keyboardDevice:false})
  }finally{await cdp.send('Emulation.setPageScaleFactor',{pageScaleFactor:1});await cdp.detach()}
  save('layout',{result,errors})
  assert.equal(result.length,63)
  assert.deepEqual(errors,[])
}
