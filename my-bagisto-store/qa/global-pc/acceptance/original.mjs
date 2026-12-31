import assert from 'node:assert/strict'
import {randomUUID as uuid} from 'node:crypto'
import {emit,qa,save,sha,safeError} from './run.mjs'
import {fixture} from './http.mjs'
const {withHttp}=await qa('backend')

export function original(t,old){
  const seen=[]
  const read=(stage='read')=>fixture(t,'original',stage,{product:old.product})
  const started=Date.now()-14000
  const thread={client_id:'qa-'+uuid(),title:'QA retail',client_updated_at:started,
    messages:[{role:'user',text:'QA local draft'},{role:'ai',text:'QA local rule result'}]}
  const normalized=thread.messages.map(data=>({...data,scene:null,machines:[],skills:[],accessories:[],followUps:[]}))
  let token='',origin=''
  async function post(path,body,status,auth=false,headers={}){
    assert.match(origin,/^http:\/\/127\.0\.0\.1:\d+$/)
    const r=await fetch(origin+'/api/'+path,{method:'POST',body:JSON.stringify(body),redirect:'manual',signal:AbortSignal.timeout(22000),
      headers:{Accept:'application/json','Content-Type':'application/json','X-Guest-Key':old.guest,...auth?{Authorization:'Bearer '+token}:{},...headers}})
    const mime=r.headers.get('content-type')?.split(';')[0]
    const text=await r.text()
    let result={}
    if(mime==='application/json')result=JSON.parse(text)
    const row={path,mime,status:r.status,auth,code:result.code,keys:Object.keys(result).sort()}
    seen.push(row)
    save('phone-http-'+seen.length,row)
    if(status!==null&&r.status!==status)emit('phone-unexpected',{...row,expected:status})
    if(status!==null)assert.equal(r.status,status)
    if(mime==='text/event-stream')return {text}
    assert.equal(mime,'application/json')
    return result
  }
  const sync=async(rows,auth=true)=>(await post('ai/conversations/sync',{conversations:rows},auth?200:401,auth)).data?.conversations
  const sample={q:'合成测试机型'}
  async function protocol(label){
    assert.equal((await post('summon-ai',{},422)).code,'SUMMON_QUERY_REQUIRED')
    const ai=await post('summon-ai',sample,200)
    assert.equal(ai.engine,'rule-v1-fallback')
    const {text}=await post('summon-stream',sample,200)
    assert.match(text,/^event: error\ndata: \{[^\n]+\}\n\n$/)
    const event=JSON.parse(text.split('\n')[1].slice(6))
    assert.match(event.message,/未配置/)
    const tts=await post('tts',{text:'合成服务咨询'},200)
    assert.equal(tts.code,'TTS_NOT_CONFIGURED')
    const stop=new AbortController()
    const r=await fetch(origin+'/api/summon-stream',{method:'POST',redirect:'manual',body:JSON.stringify(sample),
      headers:{Accept:'text/event-stream','Content-Type':'application/json'},signal:AbortSignal.any([stop.signal,AbortSignal.timeout(20000)])})
    assert.equal(r.status,200)
    assert.match(r.headers.get('content-type'),/^text\/event-stream/)
    const reader=r.body.getReader()
    const chunk=await reader.read()
    assert.ok(!chunk.done&&chunk.value.length)
    stop.abort()
    await reader.cancel().catch(e=>assert.equal(e.name,'AbortError'))
    const item={offline:ai.engine,keys:Object.keys(ai).sort(),stream:'error',digest:sha(text),tts:tts.code,stopped:stop.signal.aborted}
    emit('legacy-'+label,item)
    return item
  }
  let first,before
  async function initial(){
    before=read()
    token=(await post('customer/login',{email:'case01@example.invalid',password:old.password},200)).data.token
    assert.ok(token)
    await sync([],false)
    assert.deepEqual(await sync([]),[])
    const write=await sync([thread])
    assert.equal(write.length,1)
    assert.equal(write[0].client_id,thread.client_id)
    assert.deepEqual(write[0].messages,normalized)
    const same=await sync([{...thread,title:'old',client_updated_at:started-1}])
    assert.deepEqual(same,write)
    emit('phone-ownership',{guest:401,synced:1,staleRejected:true})
    first=await protocol('off')
  }
  async function after(){
    const second=await protocol('active')
    assert.deepEqual(first,second)
    const pull=await sync([])
    assert.equal(pull.length,1)
    assert.equal(pull[0].client_id,thread.client_id)
    assert.deepEqual(pull[0].messages,normalized)
    await sync([],false)
    const same=await sync([{...thread,deleted:true,messages:[],client_updated_at:started+500}])
    assert.equal(same.length,1)
    assert.ok(same[0].deleted_at)
    assert.deepEqual(same[0].messages,[])
    const retained=await sync([thread])
    assert.deepEqual(retained,same)
    emit('legacy-sync',{before:0,created:1,afterPC:pull.length,foreignReadable:false,tombstone:true,restored:false})
  }
  async function ordinary(){
    const order={product_id:old.product,type:'buy',qty:1,name:'合成甲',city:'合成城市',address:'合成地址',phone:'10000000001'}
    const preview=(values,status=409,auth=true)=>post('tob-order/preview',{...order,...values},status,auth)
    const create=(values,status=409,headers)=>post('tob-order',{...order,submission_key:uuid(),...values},status,true,headers)
    const ref={approval_ref:'qa-sale-approval'}
    const original=await preview({},200)
    assert.equal(original.data.grand_total,125)
    await preview(ref)
    await create(ref)
    read('price')
    const success=await preview(ref,200)
    assert.equal(success.data.grand_total,107.35)
    await preview({...ref,qty:2})
    await preview(ref,409,false)
    read('expire')
    await preview(ref)
    await create(ref)
    emit('negotiation',{ordinary:125,approved:10735,missing:409,quantity:409,guest:409,expired:409})
    await create({scene_quote_id:1})
    await create({additional:{scene:{quote_id:1}}})
    await preview({type:'custom'},422)
    const body={type:'custom',demand:'QA 合成场地咨询，禁止真实受理',facts:[]}
    const disabled=await create(body,503,{'X-Scene-Access':uuid().replaceAll('-','').repeat(2)})
    assert.equal(disabled.code,'SCENE_WRITES_DISABLED')
    emit('legacy-custom',{forged:409,customPreview:422,create:503,code:disabled.code})
  }
  async function partner(){
    const start=read()
    const data={coop_type:'manufacturer',coop_direction:'合成申请',org_name:'合成合作主体',contact_name:'合成测试',contact_phone:'10000000001',meta:{robot_models:'QA-BASE-501'}}
    for(const contact_phone of ['1000000000','100000000012','00000000000','+8610000000001','11111A11111']){
      const invalid=await post('cooperations',{...data,contact_phone},422,true)
      assert.ok(invalid.errors?.contact_phone||invalid.data?.errors?.contact_phone)
    }
    const {coop_direction,...missing}=data
    const invalid=await post('cooperations',missing,422,true)
    assert.ok(invalid.errors?.coop_direction||invalid.data?.errors?.coop_direction)
    const unchanged=read()
    assert.equal(unchanged.cooperation_applications,start.cooperation_applications)
    await post('cooperations',data,201,true)
    await post('cooperations',data,409,true)
    const end=read()
    assert.equal(end.cooperation_applications,start.cooperation_applications+1)
    emit('phone-cooperation',{missingDirection:422,invalid:5,valid:201,duplicate:409,before:start.cooperation_applications,after:end.cooperation_applications,newApplications:1})
  }
  async function service(){
    read('service')
    const v={product_id:old.product,type:'buy',qty:1,name:'合成甲',city:'合成城市',address:'合成地址',phone:'10000000001'}
    for(const route of ['tob-order/preview','tob-order']){
      const denied=await post(route,{...v,submission_key:uuid()},409,true)
      assert.equal(denied.code,'SCENE_QUOTE_REQUIRED')
    }
    const end=read()
    for(const k of ['orders','scene_requests','zero','payment_transaction','claimed'])assert.equal(end[k],before[k])
    emit('service-barrier',{preview:409,write:409,before,after:end})
  }
  return async (check,stage)=>withHttp(t,async base=>{
    origin=base
    if(stage==='off')await check('mobile-before',initial)
    else if(stage==='active')await check('mobile-after',after)
    else if(stage==='application'){
      token=(await post('customer/login',{email:'case01@example.invalid',password:old.password},200)).data.token
      assert.ok(token)
      await check('cooperation',partner)
    }else if(stage==='commerce'){
      assert.ok(token&&before)
      await check('negotiation',ordinary)
      await check('cooperation',partner)
      await check('service',service)
    }else throw Error('invalid legacy step')
  })
}
