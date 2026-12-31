import assert from 'node:assert/strict'
import path from 'node:path'
import {emit,qa,out,sha} from './run.mjs'
import {market,uuid,state} from './storefront.mjs'
const {withWorkspace,staffLogin}=await qa('workspace')
const {asOperator}=await qa('market-tools')
const {browserSession}=await qa('browser')

// 保留浏览器全部异常。并发页面须先完成两方观察，关闭临时会话后再统一判定。
async function member(s,base,actor,issues,work){
  let value
  const errors=[]
  const observed=await browserSession({allowed:[new URL(base).origin],width:1440,height:960},async page=>{
    page.on('pageerror',e=>{
      const name=e.name.replace(/[^a-zA-Z]/g,'').slice(0,32)
      const summary=e.message.replace(/[a-f0-9-]{16,}|[A-Za-z0-9_=/+.-]{28,}/gi,'[masked]').split('\n')[0].slice(0,132)
      const trace=e.stack?.split('\n').slice(1,6).map(v=>v.replace(/https?:\/\/[^ /]+/g,'').replace(/[a-f0-9-]{16,}|\?.*(?=:\d+:\d+)/gi,'[masked]').trim().slice(0,124))
      errors.push({name,summary,trace})
      emit('workspace-error',{actor,name,summary,trace})
    })
    page.on('response',r=>{
      if(r.status()>=500){
        const u=new URL(r.url())
        emit('workspace-5xx',{status:r.status(),path:u.pathname.replace(/[a-f0-9-]{18,}/gi,'[ref]')})
      }
    })
    await staffLogin(page,base,actor,s.old.password)
    if(actor==='localuser'){
      const expected=state(s.t).attempts.length
      const responses=[]
      const collect=r=>{
        if(r.url().startsWith(base+'/regional/v1/')&&r.request().method()==='GET'&&r.request().headers()['x-admin-market']===market)responses.push(r)
      }
      page.on('response',collect)
      const item=await page.evaluate(()=>{
        const here=document.querySelector('[data-workspace] [data-current]')
        const filter=here.querySelector('[data-filter]')
        const before=document.documentElement.classList.contains('dark')
        here.querySelector('[data-theme]').click()
        const switched=document.documentElement.classList.contains('dark')!==before
        here.querySelector('[data-theme]').click()
        const desk=Array.from(here.querySelectorAll('[data-business-work]')).find(x=>x.id.startsWith('desk-finance-payments'))||
          here.querySelector('[data-business-work]')
        desk?.querySelector('[data-open]')?.click()
        return {name:desk?.id,formOwner:filter?.closest('[data-business-work]')?.id??null,
          enabled:!!filter?.elements.enabled,switched,opened:desk?.querySelector('dialog')?.open??false}
      })
      if(item.opened){
        const dialog=page.locator('[data-business-work] dialog[open]')
        try{
          const empty=dialog.locator('[data-status]').filter({hasText:/暂无符合条件的记录|No matching records|該当する記録はありません/})
          await dialog.locator('[data-list] button').or(empty).first().waitFor({timeout:12000})
          const reply=responses.at(-1)
          item.http=reply?.status()
          const payload=await reply.json()
          item.market=payload.meta?.market
          item.records=payload.data?.items?.length
          item.empty=await empty.isVisible()
          if(item.name.startsWith('desk-finance-payments'))item.expectedPayments=expected
          item.rows=await dialog.locator('[data-list] button').count()
          if(!s.skipUIImages)await page.screenshot({path:path.join(out,item.name+'-'+uuid().slice(0,10)+'.jpg'),type:'jpeg',quality:80})
        }catch(error){
          item.emptyOrFailed=error.name
        }
        await dialog.locator('[data-close]').click()
      }
      page.off('response',collect)
      emit('workspace-controls',item)
      if(item.formOwner||!item.enabled||!item.switched||!item.opened||item.emptyOrFailed||item.http!==200||item.market!==market||
        !Number.isInteger(item.rows)||item.records!==item.rows||item.empty!==(item.rows===0)||
        (item.expectedPayments!==undefined&&item.rows!==item.expectedPayments)){
        issues.push(item)
      }
    }
    const scope=await page.evaluate(async url=>{
      const r=await fetch(url,{cache:'no-store',redirect:'manual'})
      await r.arrayBuffer()
      return r.status===200?r.headers.get('X-Admin-Scope'):null
    },base+'/regional/v1/contexts')
    assert.match(scope,/^[0-9a-f]{64}$/)
    const cached={...s.old,operators:{base,region:s.t.region,[actor]:[page,{'X-Admin-Scope':scope,'X-Admin-Market':market}]}}
    value=await asOperator(s.t,base,cached,actor,user=>work({...user,base}))
  })
  emit('workspace-session',{actor,browser:observed.browser,errors:observed.errors,intercepted:observed.blocked})
  if(observed.errors.length||errors.length)issues.push({actor,errors,all:observed.errors})
  return value
}

export const flags=(s,extras={})=>({
  PC_INTL_SIGNATORIES:s.flags.PC_INTL_SIGNATORIES,PC_GATEWAY_POLICIES:s.flags.PC_GATEWAY_POLICIES,PC_GATEWAY_REFUND_MARKETS:market,
  PC_FINANCE_MARKETS:market,PC_INTL_REFUND_MARKETS:market,PC_ADMIN_ORDER_MARKETS:market,
  PC_FINANCE_REVIEW_MARKETS:market,PC_INTL_CLAIM_ADMIN:market,PC_INTL_CLAIM_REVIEW:market,...extras
})
export const access={
  maker:['finance.read','order.read','finance.refund','after_sale.read','finance.review'],
  checker:['finance.read','order.read','finance.review','after_sale.read','after_sale.review']
}
export const audit=(version,decision='approve')=>({version,decision,reason:'QA independent decision',evidence_ref:uuid()})
export const money=value=>({currency:'USD',exponent:2,amount_minor:String(value)})
export const office=async(s,work,role='pc_finance',extras={})=>{
  const setup=(profile,env)=>{
    Object.assign(env,flags(s,extras))
    if(role==='pc_dispatch'){
      const pin=JSON.parse(env.PC_DEPLOYMENT)
      assert.equal(pin.region,'INTL')
      assert.equal(pin.user,s.t.accounts.pc_dispatch.name)
      assert.equal(pin.environment,'testing')
      assert.equal(pin.database,'summon_mecha_step10_test')
      profile.market_policy={caps:s.caps,partners:{[market]:{read:true,register:false}},resources:{[market]:{read:true,pause:false,calendar:true}}}
      env.PC_DEPLOYMENT=JSON.stringify({...pin,feature_caps:s.caps})
    }
  }
  const issues=[]
  const result=await withWorkspace(s.t,(_,base)=>member(s,base,'localuser',issues,maker=>
    member(s,base,'approver',issues,checker=>{
      const peer=callback=>withWorkspace(s.t,(_other,second)=>member(s,second,'localuser',issues,callback),true,setup,role)
      return work(maker,checker,peer)
    })),true,setup,role)
  assert.deepEqual(issues,[])
  return result
}
export async function capture(actor,label){
  await actor.page.screenshot({path:path.join(out,label+'.jpg'),type:'jpeg',quality:80,animations:'disabled'})
}
// 第二个 PHP 进程、第二个独立浏览器会话。一方返回 409 时仍须保留双方响应与时间窗口。
export async function competing(actor,suffix,body,key=uuid()){
  const request=await actor.page.evaluate(async({target,h,payload})=>{
    const token=document.querySelector('input[name="_token"]')?.value
    if(!token)throw Error('CSRF form missing')
    const start=Date.now()
    const r=await fetch(target,{method:'POST',redirect:'manual',cache:'no-store',
      body:JSON.stringify(payload),headers:{...h,'X-CSRF-TOKEN':token,Accept:'application/json','Content-Type':'application/json'}})
    const json=r.headers.get('content-type')?.includes('json')?await r.json():null
    return {start,end:Date.now(),status:r.status,data:json?.data,error:json?.error?.code,
      cache:r.headers.get('cache-control'),request_id:json?.meta?.request_id}
  },{target:actor.base+'/regional/v1/'+suffix,h:{...actor.h,'Idempotency-Key':key},payload:body})
  emit('admin-submit',{start:request.start,end:request.end,key:sha(key),status:request.status,error:request.error,
    request:request.request_id,action:suffix.split('/').at(-1)})
  assert.match(request.cache,/no-store/)
  assert.ok(request.request_id)
  return request
}
export const overlap=res=>assert.ok(Math.max(...res.map(r=>r.start))<=Math.min(...res.map(r=>r.end)),'concurrent requests must overlap')
