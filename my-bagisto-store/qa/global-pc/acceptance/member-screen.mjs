import assert from 'node:assert/strict'
import {emit,save,siteTest} from './run.mjs'
import {server,choose,webBridge,primary} from './http.mjs'
import {shot,open} from './entry-checks.mjs'
import {prefix,langs} from './visible-catalog.mjs'

export async function screen(t,account,user,mobile){
  const pages={catalog:true,services:{buy:true},account:true,orders:true}
  const evidence=await siteTest(ws=>server(t,api=>webBridge({cn:api},pages,async(page,base)=>{
    try{
      await choose(page,base,primary(t),'/account/login/','shipping')
      const form=page.locator('#pc-content form').filter({has:page.locator('input[name=credential]')})
      await form.locator('[name=identifier]').fill(user.email)
      await form.locator('[name=credential]').fill(user.password)
      await Promise.all([page.waitForURL(base+'/account/'),form.locator('[type=submit]').click()])
      const marker=['默认地址','Default address','既定の住所']
      const path='/account/assets/?kind=addresses'
      const root=page.locator('#pc-content')
      const cards=root.locator('article.pc-panel')
      const line='PC-Web-2026 合成地址'
      const mobileDefaults=async()=>(await mobile.read()).addresses.filter(x=>Number(x.default_address)).map(x=>x.address[0])
      const checked=async(lang,txt)=>{
        await page.setViewportSize({width:lang==='en'?375:1440,height:900})
        await open(page,base,prefix(lang)+path)
        const badge=cards.getByText(marker[langs.indexOf(lang)],{exact:true})
        await badge.first().waitFor()
        assert.equal(await badge.count(),1)
        const holder=cards.filter({hasText:txt})
        assert.equal(await holder.getByText(marker[langs.indexOf(lang)],{exact:true}).count(),1)
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false)
        await shot(page,'address-default-'+lang,true)
        emit('address-badge-'+lang,{count:await cards.count(),marker:await badge.textContent(),width:page.viewportSize().width})
      }
      await open(page,base,path)
      const fresh=root.locator('form').filter({has:page.locator('input[name=recipient]')}).last()
      await fresh.locator('input[name=line]').waitFor()
      await cards.first().waitFor()
      const controls=await fresh.locator('input').evaluateAll(rows=>rows.map(x=>[x.name,x.type]))
      const fields=await fresh.locator('input[type=checkbox]').count()
      emit('address-form',{controls,hasDefault:fields>0,cards:await cards.count(),defaultCount:(await mobileDefaults()).length})
      await shot(page,'address-start',true)
      assert.equal(fields,1,'ADDRESS_DEFAULT_UNAVAILABLE')
      for(const [name,v] of Object.entries({recipient:'合成丙',phone:'10000000003',postcode:'000000',line})){
        await fresh.locator('[name='+name+']').fill(v)
      }
      await fresh.locator('[name=default]').check()
      const sent=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().includes('/me/addresses'))
      await fresh.locator('[type=submit]').click()
      assert.equal((await sent).status(),201)
      await cards.filter({hasText:line}).getByText(marker[0],{exact:true}).waitFor()
      assert.deepEqual(await mobileDefaults(),[line])
      for(const lang of langs)await checked(lang,line)
      await open(page,base,path)
      const previous=cards.filter({hasText:'手机重新选择默认'}).first()
      await previous.getByRole('button',{name:'编辑',exact:true}).click()
      await previous.locator('[name=default]').check()
      const edited=page.waitForResponse(r=>r.request().method()==='PUT'&&r.url().includes('/me/addresses/'))
      await previous.locator('[type=submit]').click()
      assert.equal((await edited).status(),200)
      await previous.getByText(marker[0],{exact:true}).waitFor()
      assert.deepEqual(await mobileDefaults(),['手机重新选择默认'])
      assert.equal(await cards.getByText(marker[0],{exact:true}).count(),1)
      emit('address-browser-changed',{added:201,updated:200,unchangedOrder:(await mobile.details()).id===mobile.customer.id})
    }catch(e){await shot(page,'address-error',true);throw e}
  },fn=>fn(ws)),{...account,origin:ws.base}))
  save('customer-browser',evidence)
}
