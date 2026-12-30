import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import {spawnSync} from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import {withLab, here, reservePort, takeOffline} from './lab.mjs'
import {preparePair} from './pair.mjs'
import {prepareLegacy} from './profile.mjs'
import {withHttp, php} from './backend.mjs'
import {withWorkspace} from './workspace.mjs'
import {legacy, registration, regionalRuntime, deploy} from './regional.mjs'
import {approval, enroll, local, provision, region, registrationFor, adminCall} from './staff.mjs'
import {actors, digest, session} from './catalog-tools.mjs'

const [source, output, ...manifest]=process.argv.slice(2)
const dir=fs.mkdtempSync(path.join(fs.realpathSync(output),'partners-'))
console.log('evidence',path.basename(dir))
const users=actors(), model=randomUUID(), legal=randomUUID(), contact=randomUUID()
const report={legacy:{},cn:{},intl:{},browser:[]}
const future='2099-01-01T00:00:00Z'
const fixture=(t,step,input={})=>php(t,'schema','partner-fixture.php',[step],input).values
const observe=t=>fixture(t,'observe',{contact})
const desk=(t,market)=>({region:region(t),market,issuer:'qa-staff',environment:'testing'})
const headers=(h,key=randomUUID())=>({...h,'Idempotency-Key':key})
const input=(t,market=local(t))=>({legal_ref:legal,contact_ref:contact,display_name:'QA '+market,market,
  type:t.region==='cn'?'merchant':'provider'})
const reason='QA scope checked'
const claims=(value)=>({type:value.type,contact_ref:value.contact_ref,display_name:value.display_name,
  shop_code:value.type==='merchant'?'QA-SHOP':null})

function bootstrap(t,pw) {
  const staff=provision(t,pw,users)
  const {pin}=registration(t)
  const mod='market.partners.'+t.region
  const opposite='market.partners.'+(t.region==='cn'?'intl':'cn')
  assert.equal(deploy(t,{...pin,modules:['market.coverage',opposite]},null,true),'REGION_UNAVAILABLE')
  for (const expected of ['installed','verified']) {
    const result=deploy(t,{...pin,modules:['market.coverage',mod]})
    assert.deepEqual(result.modules,{'market.coverage':expected,[mod]:expected})
  }
  const review=['regional.enter','market.read','partner.read','partner.review','partner.capability']
  const intake=[...review,'partner.create','partner.record','partner.revoke','partner.obligation']
  for (const name of ['localuser','approver']) {
    const cmd=enroll(t,staff.users,users,name,name==='localuser'?intake:review)
    if (name==='approver') cmd.approved_by=staff.users.supervisor
    approval(t,cmd)
    if (name==='localuser' && t.region==='intl') approval(t,{...cmd,approval_ref:randomUUID(),market_key:'test-b'})
  }
  const contract=randomUUID()
  return {...fixture(t,'seed',{contract}),contract}
}

function put(t,body,expect=null,change={}) {
  const {pin}=registration(t)
  const run=regionalRuntime(t,{...pin,role:'deploy',user:t.accounts.deploy.name},'deploy','deploy')
  const data={region:region(t),market:local(t),mode:'record',subject:users.localuser,legal_ref:legal,...body}
  const raw=JSON.stringify(data)
  Object.assign(run.options.env,{PC_PARTNER_DESK:JSON.stringify(desk(t,data.market)),PC_PARTNER_INPUT_SHA256:digest(raw),
    ['PC_PARTNER_'+data.mode.toUpperCase()]:'true',...change})
  const proc=spawnSync('php',[...run.args,path.join(here,'partner-record.php')],{...run.options,input:raw,timeout:30000})
  const answer=JSON.parse(proc.stdout)
  if (expect) {
    assert.equal(proc.status,1)
    assert.equal(answer.code,expect,JSON.stringify(answer))
    return answer.code
  }
  assert.ok(proc.status===0 && answer.ok,'record '+JSON.stringify(answer))
  return answer.result
}

function query(t,batch,enabled=true) {
  const run=regionalRuntime(t,registration(t).pin)
  if (enabled) run.options.env.PC_PARTNER_MARKETS=local(t)
  const proc=spawnSync('php',[...run.args,path.join(here,'partner-access.php')],{
    ...run.options,input:JSON.stringify(batch),timeout:30000})
  const answer=JSON.parse(proc.stdout)
  assert.ok(proc.status===0 && answer.ok,'coverage '+JSON.stringify(answer))
  return answer.checks
}
function record(t,kind,data,extra={}) {
  const payload={kind,ref:randomUUID(),claims:data,valid_until:future,...extra}
  assert.deepEqual(put(t,payload),{ref:payload.ref,replayed:false})
  return payload
}

async function openDesk(page) {
  const regionMenu=page.locator('[data-admin-regions]:not([open]) > summary')
  if (await regionMenu.count()) await regionMenu.click()
  const button=page.locator('[data-partner-open]:visible').first()
  await button.click()
  const pane=page.locator('[data-partners] dialog[open]')
  await pane.waitFor()
  return pane
}
async function shot(page,slug,width) {
  await page.setViewportSize({width,height:900})
  await page.evaluate(()=>document.fonts.ready)
  const stats=await page.locator('dialog.sm-partners[open]').evaluate(e=>({
    overflow:[e,...e.querySelectorAll('.pd-directory,.pd-sheet,.pd-heading,.pd-card')].some(x=>x.scrollWidth>x.clientWidth+2),
    top:Math.floor(e.getBoundingClientRect().top),width:e.clientWidth,
    missing:/admin::|undefined|\[object Object\]/.test(e.innerText),
    heading:e.querySelector('strong').innerText,
    blocked:e.querySelectorAll('.pd-warn').length
  }))
  assert.ok(!stats.overflow && !stats.missing && stats.top>=0 && stats.width<=width,JSON.stringify(stats))
  await page.screenshot({path:path.join(dir,slug+'.jpg'),type:'jpeg',quality:88})
  report.browser.push({slug,width,...stats})
}
async function clickWrite(page,button,method,status) {
  page.once('dialog',dialog=>dialog.accept())
  const [res]=await Promise.all([
    page.waitForResponse(r=>r.request().method()===method&&r.url().includes('/regional/v1/partners')),
    button.click()
  ])
  const value=await res.json().catch(()=>null)
  assert.equal(res.status(),status,'UI '+JSON.stringify(value?.error))
  await page.waitForFunction(()=>!document.querySelector('dialog.sm-partners[open] [data-partner-market]')?.disabled)
  assert.equal(await page.locator('[data-partner-notice][data-error]').count(),0)
  return value.data
}

function prepareProofs(t,area) {
  const data=input(t)
  const application=record(t,'application',claims(data))
  const agreement=record(t,'agreement',{application_ref:application.ref,contract_ref:randomUUID(),verification_ref:randomUUID()})
  const facts={area_ref:area,flow:'rent',mode:'onsite',scope_key:model,
    limits:{max_units:2,staff_refs:[randomUUID(),randomUUID()],parts_refs:[randomUUID()]},
    valid_from:'2021-01-01T00:00:00Z',valid_to:'2098-01-01T00:00:00Z'}
  const capacity=record(t,'capacity',{...facts,agreement_ref:agreement.ref})
  const capability={...facts,evidence_ref:capacity.ref,version:2}
  const approve={version:1,decision:'approve',reason,evidence_ref:agreement.ref}
  return {application,agreement,capacity,capability,approve}
}
async function exercise(t,old,sample,crossRef=null) {
  const cn=t.region==='cn', data=input(t), market=local(t), log=report[t.region]
  const target='http://127.0.0.1:'+await reservePort()
  const serve=(work,register=true)=>{
    const policy={partners:Object.fromEntries((cn?[market]:[market,'test-b']).map(m=>[m,{read:true,register}]))}
    if (cn) return withHttp(t,origin=>work(origin+'/'+old.prefix),{...registrationFor(t,target),market_policy:policy})
    return withWorkspace(t,(_,base)=>work(base),true,p=>{p.market_policy=policy},'staff')
  }
  const as=(base,name,work)=>session(t,base,old.password,name,(page,h)=>{
    const read=(suffix='',expected=200,opts={})=>adminCall(page,base,'partners'+suffix,'GET',null,expected,{...h,...opts})
    const post=(suffix,body,expected,opts={},method='POST')=>adminCall(page,base,'partners'+suffix,method,body,expected,{...headers(h),...opts})
    return work({page,h,read,post})
  })
  let ref,other,proof,cap,extra,firstAck
  const status=()=>observe(t)
  const checks=[]
  const deny=async (call,code)=>{
    const answer=await call
    assert.equal(answer,code)
    checks.push(code)
  }
  const paths=()=>({detail:'/'+ref,review:'/'+ref+'/review',capability:'/'+ref+'/capabilities'})
  console.log(t.region,'registry')
  await serve(async base=>{
    await as(base,'shared',async ({read,page})=>{
      assert.equal(await page.locator('[data-partner-open]').count(),0)
      await deny(read('',403),'ACTION_DENIED')
    })
    await as(base,'localuser',async ({page,h,read,post})=>{
      assert.deepEqual((await read()).items,[])
      await deny(post('',data,409),'EVIDENCE_INACTIVE')
      await deny(read('?db=other',400),'INVALID_REQUEST')
      await deny(read('',403,{'X-Admin-Scope':'0'.repeat(64)}),'ACTION_DENIED')
      proof=prepareProofs(t,sample.areas[0])
      assert.equal(put(t,proof.application).replayed,true)
      checks.push(put(t,proof.application,'ACTION_DENIED',{PC_PARTNER_INPUT_SHA256:'a'.repeat(64)}))
      checks.push(put(t,{...proof.application,region:cn?'INTL':'CN'},'ACTION_DENIED'))
      checks.push(put(t,{...proof.application,valid_until:'2088-01-01T00:00:00Z'},'STATE_CONFLICT'))
      await deny(post('',{...data,contact_ref:randomUUID()},409),'EVIDENCE_INACTIVE')
      await deny(post('',{...data,region_override:'XY'},422),'VALIDATION_FAILED')
      if (cn) {
        await deny(post('',data,409),'SHOP_INELIGIBLE')
        assert.equal(status().intents,1)
        fixture(t,'verify')
        const key=randomUUID()
        firstAck=await post('',data,201,{'Idempotency-Key':key})
        assert.deepEqual(await post('',data,201,{'Idempotency-Key':key}),{...firstAck,replayed:true})
        await deny(post('',{...data,display_name:'QA Changed'},409,{'Idempotency-Key':key}),'IDEMPOTENCY_CONFLICT')
      } else {
        const panel=await openDesk(page)
        await panel.locator('[data-partner-create]').click()
        for (const name of ['display_name','legal_ref','contact_ref']) await panel.locator('[name='+name+']').fill(data[name])
        firstAck=await clickWrite(page,panel.locator('.pd-sheet form button'),'POST',201)
        await panel.locator('[data-partner-close]').click()
      }
      ref=firstAck.ref
      assert.equal(firstAck.status,'pending')
      assert.equal(firstAck.version,1)
      const {review,capability,detail}=paths()
      assert.equal((await read(detail)).coverage.length,0)
      const prior=status()
      const csrf=[]
      for (const [path,method,body] of [['','POST',data],[review,'POST',proof.approve],[capability,'PUT',proof.capability]]) {
        const res=await page.context().request.fetch(base+'/regional/v1/partners'+path,{method,headers:{
          ...headers(h),Origin:new URL(base).origin,Accept:'application/json'
        },data:body,maxRedirects:0})
        csrf.push(res.status())
        assert.equal(res.status(),419)
      }
      log.noCsrf=csrf
      assert.deepEqual(status(),prior)
      await deny(post(review,proof.approve,403),'ACTION_DENIED')
      await deny(post(capability,{...proof.capability,version:1},409,{},'PUT'),'PARTNER_INACTIVE')
      await deny(post('',data,409),'STATE_CONFLICT')
      if (!cn) {
        const second=input(t,'test-b'),b={'X-Admin-Market':'test-b'}
        record(t,'application',claims(second),{market:'test-b'})
        other=await post('',second,201,b)
        await deny(read('/'+other.ref,404),'NOT_FOUND')
        await deny(read(detail,404,b),'NOT_FOUND')
        await deny(read('/'+crossRef,404),'NOT_FOUND')
        await deny(post('/'+other.ref+'/review',proof.approve,404),'NOT_FOUND')
        const candidate={...data,display_name:'QA Rejected',legal_ref:randomUUID(),contact_ref:randomUUID()}
        record(t,'application',claims(candidate),{legal_ref:candidate.legal_ref})
        extra=await post('',candidate,201)
        const page1=await read('?limit=1'),token=encodeURIComponent(page1.next_cursor)
        assert.equal(page1.items[0].ref,ref)
        assert.equal((await read('?limit=1&cursor='+token)).items[0].ref,extra.ref)
        await deny(read('?limit=1&cursor='+token,409,b),'CURSOR_STALE')
        assert.deepEqual((await read('',200,b)).items.map(x=>x.ref),[other.ref])
        assert.deepEqual((await read('?q=Rejected')).items.map(x=>x.ref),[extra.ref])
      }
    })
    console.log(t.region,'pending')
    await as(base,'approver',async ({page,read,post})=>{
      const {review,capability,detail}=paths()
      if (!cn) {
        await deny(read('',403,{'X-Admin-Market':'test-b'}),'ACTION_DENIED')
        await deny(post('',data,403),'ACTION_DENIED')
        assert.equal((await post('/'+extra.ref+'/review',{version:1,decision:'reject',reason,evidence_ref:randomUUID()},200)).status,'rejected')
      }
      await deny(post(review,{...proof.approve,evidence_ref:proof.application.ref},409),'EVIDENCE_INACTIVE')
      await deny(post(review,{...proof.approve,version:12},409),'VERSION_CONFLICT')
      const original=await read(detail)
      assert.equal(original.application_ref,proof.application.ref)
      assert.ok(!JSON.stringify(original).includes(contact))
      if (cn) {
        const result=await post(review,proof.approve,200)
        assert.equal(result.version,2)
      } else {
        const panel=await openDesk(page)
        await panel.locator('[data-partner-list] button').first().click()
        await panel.locator('[name=evidence_ref]').fill(proof.agreement.ref)
        await panel.locator('[name=reason]').fill(reason)
        const result=await clickWrite(page,panel.locator('.pd-sheet form button').first(),'POST',200)
        assert.equal(result.status,'approved')
        await panel.locator('.pd-card details').waitFor()
        await shot(page,'intl-approval',1440)
      }
      assert.equal((await read(detail)).coverage.length,0)
      const reject=body=>deny(post(capability,{...proof.capability,...body},409,{},'PUT'),'EVIDENCE_INACTIVE')
      await reject({scope_key:randomUUID()})
      await reject({limits:{...proof.capability.limits,max_units:3}})
      await reject({limits:{...proof.capability.limits,parts_refs:[]}})
      await reject({limits:{...proof.capability.limits,staff_refs:[randomUUID()]}})
      for (const change of [{area_ref:sample.otherArea},{mode:'shipping'},{area_ref:sample.areas[2],mode:'shipping'}]) {
        await deny(post(capability,{...proof.capability,...change},409,{},'PUT'),'AREA_INACTIVE')
      }
      if (cn) await deny(post(capability,{...proof.capability,flow:'buy'},409,{},'PUT'),'SHOP_INELIGIBLE')
      log.before=await read(detail)
      assert.equal(log.before.proposals.length,1)
      assert.equal(log.before.coverage.length,0)
      if (!cn) {
        cap=await clickWrite(page,page.locator('dialog.sm-partners .pd-card form button'),'PUT',200)
        await page.locator('[data-partner-close]:visible').click()
      } else {
        const key=randomUUID()
        cap=await post(capability,proof.capability,200,{'Idempotency-Key':key},'PUT')
        assert.deepEqual(await post(capability,proof.capability,200,{'Idempotency-Key':key},'PUT'),{...cap,replayed:true})
      }
      assert.equal(cap.version,3)
      assert.ok(cap.capability_ref)
      await deny(post(capability,proof.capability,409,{},'PUT'),'VERSION_CONFLICT')
      log.enabled=await read(detail)
      assert.equal(log.enabled.coverage[0].eligible,true)
      assert.equal(log.enabled.proposals.length,0)
      assert.equal(log.enabled.coverage.length,1)
      assert.equal(log.enabled.coverage[0].parts,1)
      assert.equal(log.enabled.coverage[0].staff,2)
      put(t,{mode:'obligation',ref:sample.contract})
      assert.equal(put(t,{mode:'obligation',ref:sample.contract}).replayed,true)
      const panel=await openDesk(page)
      await panel.locator('[data-partner-list] button').first().click()
      await panel.locator('.pd-card').last().waitFor()
      await shot(page,cn?'domestic-coverage':'intl-coverage',cn?1440:1024)
      await panel.locator('[data-partner-close]').click()
    })
  })
  console.log(t.region,'active')
  const plan={area_ref:sample.areas[0],mode:'onsite',scope_key:model,flow:'rent',units:2}
  const use=(changes={})=>[market,ref,cap.capability_ref,{...plan,...changes}]
  log.checks=query(t,{eligible:use(),units:use({units:3}),mode:use({mode:'remote'}),scope:use({scope_key:randomUUID()}),
    other:use({area_ref:sample.otherArea}),wrong:[cn?'test-a':'test-b',...use().slice(1)]})
  assert.equal(log.checks.eligible.version,3)
  assert.equal(log.checks.units,'CAPACITY_EXCEEDED')
  assert.equal(log.checks.mode,'AREA_INACTIVE')
  assert.equal(log.checks.scope,'CAPABILITY_INACTIVE')
  assert.equal(log.checks.other,'AREA_INACTIVE')
  assert.equal(log.checks.wrong,'FEATURE_DISABLED')
  log.disabled=query(t,{closed:use()},false)
  assert.equal(log.disabled.closed,'FEATURE_DISABLED')
  if (cn) {
    fixture(t,'disable')
    assert.equal(query(t,{shop:use()}).shop,'SHOP_INELIGIBLE')
    fixture(t,'enable')
    assert.equal(query(t,{shop:use()}).shop.version,3)
    assert.equal(put(t,{mode:'revoke',ref:proof.capacity.ref}).replayed,false)
    assert.equal(put(t,{mode:'revoke',ref:proof.capacity.ref}).replayed,true)
    put(t,{mode:'obligation',ref:randomUUID()})
    log.late=observe(t).open.map(row=>row.flagged)
    assert.deepEqual(log.late,[1,1])
    log.revoked=query(t,{live:use()})
    assert.equal(log.revoked.live,'EVIDENCE_INACTIVE')
    checks.push(put(t,proof.capacity,'STATE_CONFLICT'))
  }
  const {review,capability,detail}=paths()
  let revision=3
  if (!cn) {
    await serve(base=>as(base,'approver',async ({post})=>{
      const end=Math.floor(Date.now()/1000)+7
      const valid_to=new Date(end*1000).toISOString().replace('.000Z','Z')
      const expiryModel=randomUUID()
      const claims={...proof.capacity.claims,scope_key:expiryModel,valid_to}
      checks.push(put(t,{ref:randomUUID(),kind:'capacity',claims,valid_until:'2020-05-01T00:00:00Z'},'VALIDATION_FAILED'))
      const expiring=record(t,'capacity',claims,{valid_until:valid_to})
      const body={...proof.capability,scope_key:expiryModel,version:revision,valid_to,evidence_ref:expiring.ref}
      const receipt=await post(capability,body,200,{},'PUT')
      revision=receipt.version
      const test=[market,ref,receipt.capability_ref,{...plan,scope_key:expiryModel}]
      const keys={short:test,long:use()}
      const before=query(t,keys)
      assert.equal(before.short.version,4)
      await new Promise(resolve=>setTimeout(resolve,Math.max(0,end*1000-Date.now()+250)))
      const after=query(t,keys)
      assert.equal(after.short,'CAPABILITY_INACTIVE')
      assert.equal(after.long.version,4)
      log.expiry={before,after,valid_to}
    }))
  }
  console.log(t.region,'stop')
  const pause={decision:'pause',version:revision,reason:'QA stop',evidence_ref:randomUUID()}
  await serve(async base=>{
    await as(base,'localuser',async ({post})=>{
      const closed=cn?'FEATURE_DISABLED':503
      await deny(post('',data,503),closed)
      await deny(post(capability,proof.capability,503,{},'PUT'),closed)
      await deny(post(review,proof.approve,503),closed)
    })
    if (cn) {
      log.pause=await asResult(base,'approver',pause)
    } else {
      await serve(async another=>{
        let release
        const gate=new Promise(resolve=>{release=resolve})
        let count=0
        const race=async url=>as(url,'approver',async ({page,h})=>{
          if (++count===2) release()
          await Promise.race([gate,new Promise((_,reject)=>{setTimeout(()=>reject(new Error('second actor missing')),30000).unref()})])
          const result=await page.evaluate(async ({url,body,header})=>{
            const csrf=document.querySelector('input[name=_token]').value
            const response=await fetch(url,{method:'POST',headers:{...header,'Content-Type':'application/json',
              'X-CSRF-TOKEN':csrf,Accept:'application/json'},body:JSON.stringify(body)})
            const json=await response.json()
            return {status:response.status,result:json.data||json.error.code}
          },{url:url+'/regional/v1/partners'+review,body:{...pause,evidence_ref:randomUUID()},header:headers(h)})
          log.race.push(result)
        })
        log.race=[]
        await Promise.all([race(base),race(another)])
        log.race.sort((a,b)=>a.status-b.status)
        assert.deepEqual(log.race.map(row=>row.status),[200,409])
        assert.equal(log.race[1].result,'VERSION_CONFLICT')
        log.pause=log.race[0].result
      },false)
    }
    async function asResult(url,name,body) {
      let result
      await as(url,name,async ({post})=>{result=await post(review,body,200)})
      return result
    }
    assert.equal(log.pause.affected,cn?1:2)
    assert.equal(log.pause.flagged,cn?0:1)
    log.stopped=query(t,{now:use()})
    assert.equal(log.stopped.now,'PARTNER_INACTIVE')
    await as(base,'approver',async ({page,read,post})=>{
      const item=await read(detail)
      log.after=item
      assert.equal(item.review_count,cn?2:1)
      assert.equal(item.obligations[0].ref,sample.contract)
      if (cn) {
        const first=await read(detail+'?limit=1')
        const next=await read(detail+'?limit=1&cursor='+encodeURIComponent(first.next_cursor))
        assert.equal(next.obligations[0].ref,item.obligations[1].ref)
        assert.equal(next.next_cursor,null)
      }
      assert.ok(item.coverage.every(x=>x.eligible===false))
      if (!cn) {
        const approved=await read('/'+extra.ref)
        assert.equal(approved.status,'rejected')
        for (const lang of ['zh_CN','en','ja']) {
          await page.goto(base+'/dashboard?market=test-a&lang='+lang,{waitUntil:'networkidle'})
          const panel=await openDesk(page)
          await panel.locator('[data-partner-list] button').first().click()
          await panel.locator('.pd-card').last().waitFor()
          assert.equal(await panel.locator('[name=evidence_ref]').count(),0)
          assert.equal(await panel.locator('[data-partner-create]:visible').count(),0)
          assert.ok((await panel.innerText()).includes(sample.contract))
          await shot(page,'intl-paused-'+lang,lang==='zh_CN'?1440:1024)
          await panel.locator('[data-partner-close]').click()
        }
      }
    })
  },false)
  await serve(async base=>{
    await as(base,'approver',async ({read,post})=>{
      const version=log.pause.version
      await deny(post(review,{...proof.approve,version},409),'EVIDENCE_USED')
      assert.equal((await read(detail)).version,version)
      if (!cn) {
        const replacement=record(t,'agreement',{...proof.agreement.claims,verification_ref:randomUUID()})
        const approved=await post(review,{...proof.approve,version,evidence_ref:replacement.ref},200)
        assert.equal(approved.status,'approved')
        await deny(post(capability,{...proof.capability,version:approved.version},409,{},'PUT'),'EVIDENCE_INACTIVE')
        log.renew=query(t,{old:use()})
        assert.equal(log.renew.old,'CAPABILITY_INACTIVE')
        assert.equal((await read(detail)).review_count,1)
      }
      assert.equal(fixture(t,'withdraw').count,1)
      await deny(post(review,{...pause,version},403),'ACTION_DENIED')
    })
  })
  log.denied=checks
  log.state=status()
  assert.equal(log.state.contactLeak,0)
  assert.equal(log.state.marketIds[0].id,1)
  assert.equal(log.state.open[0].flagged,1)
  assert.equal(log.state.decisions.filter(x=>x.action==='pause').length,1)
  if (cn) {
    assert.deepEqual(log.state.legacy,[{status:'pending_shipment',contract_status:'signed'}])
    assert.equal(log.state.intents,1)
  } else {
    assert.equal(log.state.marketIds[1].market_id,2)
    assert.equal(log.state.marketIds[1].status,'pending')
    assert.equal(log.state.intents,0)
    assert.ok(log.state.capacities.every(x=>x.market_id===1))
  }
  return ref
}

await withLab(async ([cn,intl])=>{
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const old=prepareLegacy(cn)
    report.legacy.before=await legacy(cn,old)
    const first=bootstrap(cn,old.password)
    const second=bootstrap(intl,old.password)
    const id=await exercise(cn,old,first)
    await exercise(intl,old,second,id)
    assert.deepEqual(observe(cn),report.cn.state)
    await takeOffline(intl)
    report.legacy.rollback=await legacy(cn,old)
    assert.deepEqual(report.legacy.rollback,report.legacy.before)
    fs.writeFileSync(path.join(dir,'partners.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.cn.denied.length,report.intl.denied.length,report.intl.race.map(x=>x.status))
  } catch (e) {
    console.log('stopped',e.name,e.message.slice(0,480).replace(/[a-f0-9]{40,}/g,'[digest]'),
      e.stack.split('\n').filter(x=>/partners\.mjs|staff\.mjs|workspace\.mjs|catalog-tools\.mjs/.test(x)).map(x=>x.split('/').at(-1)).slice(0,6))
    throw new Error('PARTNER_QA')
  }
})
