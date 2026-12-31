import assert from 'node:assert/strict'
import {run,qa,deploy,registration,emit,save,safeError,legacy} from './run.mjs'
import {server,client} from './http.mjs'
import {store,state,market,uuid} from './storefront.mjs'
import {signed} from './identities.mjs'
import {flags,visible} from './visible-catalog.mjs'
import {inspect,turn,session,rules,choice,ask,sweep} from './advisor-access.mjs'
import {changes} from './answer-changes.mjs'
import {office} from './office.mjs'

const modules=['pc.advisor','pc.advisor.events','advisor.tools','advisor.receipts','advisor.knowledge']
const access={maker:['finance.read','order.read','advisor.read','advisor.draft','advisor.publish'],
  checker:['finance.read','order.read','advisor.read','advisor.publish','advisor.withdraw','advisor.reindex']}

async function publication(s,a,left,api){
  const path='advisor/knowledge/'
  const ref=uuid()
  const base={domain:'business',version:1,valid_from:'2021-01-01T00:00:00Z',valid_to:'2098-01-01T00:00:00Z',evidence_refs:[ref]}
  const guide={zh:'合成审阅甲',en:'Synthetic review alpha',ja:'試験審査甲'}
  const item={ref:uuid(),flow:'buy',keywords:['retail'],evidence_ref:ref,topic:'manual_quote',guide}
  const before=state(s.t)
  const fresh=(locale='zh')=>a(turn,200,ask(s.u.area,choice(s),locale))
  function empty(q){
    assert.deepEqual(q.knowledge,[])
    assert.equal(q.knowledge_version,null)
    for(const line of Object.values(guide))assert.ok(!JSON.stringify(q).includes(line))
  }
  const trace=[]
  await office(s,async(maker,checker)=>{
    await maker.post(path+'drafts',{...base,items:[{...item,guide:{...guide,en:'stock 100'}}]},422)
    const draft=await maker.post(path+'drafts',{...base,items:[item]},201)
    assert.equal(draft.status,'draft')
    const accept={...base,draft_ref:draft.ref,approved_digest:draft.digest}
    assert.equal(await maker.post(path+'publish',accept,403),'INDEPENDENT_REVIEW_REQUIRED')
    assert.equal(await checker.post(path+'publish',{...accept,approved_digest:'0'.repeat(64)},409),'VERSION_CONFLICT')
    empty(await fresh())
    const accepted=await checker.post(path+'publish',accept,200)
    assert.equal(accepted.status,'published')
    assert.equal(accepted.indexed,1)
    const review=path+draft.ref
    const rebuild=await checker.post(review+'/reindex',{version:1},200)
    assert.equal(rebuild.indexed,1)
    emit('knowledge-approval',{rejectedText:422,self:403,wrongDigest:409,indexed:accepted.indexed,reindex:rebuild.indexed})
    for(const lang of Object.keys(guide)){
      const q=await fresh(lang)
      assert.equal(q.knowledge_version,1)
      assert.equal(q.knowledge.length,1)
      assert.equal(q.knowledge[0].guide,guide[lang])
      assert.equal(q.knowledge[0].release_ref,draft.ref)
      assert.equal(q.knowledge[0].ref,item.ref)
      assert.equal(q.knowledge[0].domain,'business')
      assert.equal(q.verification.cards[0].public_id,s.item.product_ref)
      trace.push(q)
    }
    const denied=[]
    for(const other of [client(left),client(api,'test-b'),client(api,'test-a')]){
      await other('context')
      const code=await other(session(trace[0]),404)
      assert.equal(code,'SESSION_UNAVAILABLE')
      denied.push(code)
      if(denied.length<=2)empty(await other(turn,200,ask(undefined,undefined,'en')))
    }
    emit('knowledge-isolation',{languages:trace.map(q=>q.locale),foreignReplays:denied,foreignGuide:0})
    const ok=await checker.post(review+'/withdraw',{version:1,reason:'QA withdrawal'},200)
    assert.equal(ok.status,'withdrawn')
    assert.equal(await checker.post(review+'/reindex',{version:1},409),'EVIDENCE_INACTIVE')
    for(const q of trace){
      const old=await a(session(q))
      empty(old)
      empty(await fresh(q.locale))
      assert.equal(old.verification.cards[0].public_id,s.item.product_ref)
    }
    emit('knowledge-recall',{old:trace.length,fresh:trace.length,remainingGuides:0,independentListings:1,rebuild:409})
    save('knowledge-flow',{draft,accepted,rebuild,withdrawal:ok,denied,results:trace.map(q=>({locale:q.locale,items:q.knowledge}))})
  },'pc_knowledge',{PC_KNOWLEDGE_ADMIN_MARKETS:market,PC_KNOWLEDGE_WRITE_MARKETS:market})
  const after=state(s.t)
  for(const k of ['orders','inventory','facts','reserved','shipments','rights'])assert.deepEqual(after[k],before[k],k)
}
await run(async(cn,t)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const errors=[]
  const check=async(label,work)=>{
    try{await work();emit('verified',label)}
    catch(e){emit('failed-'+label,safeError(e));errors.push(e)}
  }
  const local=await visible(cn,old)
  deploy(cn,{...registration(cn).pin,modules:['pc.identity','pc.assets','pc.inquiries',...modules]})
  const home=inspect(cn,'knowledge')
  const s=await store(t,{access,extra:modules})
  const global=inspect(t,'knowledge')
  assert.equal(home.areas['test-cn'],local.area_ref)
  assert.equal(global.areas[market],s.u.area)
  await server(cn,left=>server(t,async api=>{
    if(process.argv.includes('areas')){
      await check('cn',()=>sweep(left,'test-cn',local.area_ref,choice(s)))
      await check('a',()=>sweep(api,'test-a',s.u.area,choice(s),true))
      await check('b',()=>sweep(api,'test-b',global.areas['test-b'],choice(s)))
      await check('untrusted-area',async()=>{
        const guest=client(api,'test-b')
        await guest('context')
        const initial=inspect(t)
        const issued=global.areas['test-b']
        assert.equal(issued.charAt(14),'1')
        for(const value of [issued+'x',issued.toUpperCase(),issued.slice(0,14)+'7'+issued.slice(15),[issued]]){
          assert.equal(await guest(turn,422,ask(value,choice(s))),'VALIDATION_FAILED')
        }
        for(const value of [s.u.area,local.area_ref,uuid()]){
          assert.equal(await guest(turn,403,ask(value,choice(s))),'MARKET_DENIED')
        }
        const after=inspect(t)
        for(const name of ['advisor_sessions','advisor_decisions','advisor_turn_keys','pc_inquiries','orders'])assert.equal(after[name],initial[name])
        emit('invalid-areas',{malformed:4,unknownOrOther:3,sessionsAdded:0})
      })
    }
    const a=await signed(api,s.u)
    if(!process.argv.includes('skip-changes'))await changes(s,a,check)
    await check('publication',()=>publication(s,a,left,api))
  },rules(t,s.flags,s.caps,true)),rules(cn,flags(cn),undefined,true))
  if(!process.argv.includes('skip-boundary')){
    const {boundary}=await import('./advisor-egress.mjs')
    await check('egress-home',()=>boundary(cn,local.area_ref,flags(cn)))
    await check('egress-away',()=>boundary(t,s.u.area,s.flags,s.caps))
  }
  assert.deepEqual(await legacy(cn,old),baseline)
  if(!process.argv.includes('skip-mobile'))await (await import('./original.mjs')).original(cn,old)(check,'application')
  if(errors.length)throw new AggregateError(errors,'knowledge checks')
})
