import assert from 'node:assert/strict'
import {once} from 'node:events'
import {createServer} from 'node:http'
import {emit} from './run.mjs'
import {server,client,primary} from './http.mjs'
import {uuid} from './storefront.mjs'
import {inspect,ask,rules,turn,next} from './advisor-access.mjs'

// 空白计数端只监听本机，不记录请求内容，不模拟模型成功。guard.php 的网络限制保持原样。
export async function boundary(t,area,flags,caps){
  let calls=0
  const monitor=createServer((req,res)=>{calls++;req.resume();res.writeHead(503);res.end()})
  monitor.listen(0,'127.0.0.1')
  await once(monitor,'listening')
  const zone=t.region.toUpperCase()
  const rev='QA.no.external.v1'
  const m=primary(t)
  const provider={zone,processing:'local_extract',port:monitor.address().port,credential:uuid(),consent_rev:rev,
    until:Math.floor(Date.now()/1000)+1200,approval_ref:uuid()}
  const before=inspect(t)
  const results=[]
  try{
    for(const model of [false,true]){
      const scoped=rules(t,flags,caps,true)
      const policy=JSON.parse(scoped.flags.PC_ADVISOR_POLICY)
      policy[m].model=model
      Object.assign(scoped.flags,{PC_ADVISOR_POLICY:JSON.stringify(policy),PC_ADVISOR_MODELS:JSON.stringify({[m]:provider})})
      await server(t,async api=>{
        const guest=client(api)
        const context=await guest('context?area_ref='+area)
        const announced=context.advisor.model_consent_rev
        if(announced!==null)assert.equal(announced,model?rev:null)
        const data=ask(area)
        const q=await guest(turn,200,{...data,model_consent:{given:true,revision:rev}})
        const after=await guest(turn,200,next(q,{utterance:'QA buy 2 units',model_consent:{given:false}}))
        assert.equal(after.mode,'local')
        if(zone==='INTL'||!model||!announced)assert.equal(q.mode,'local')
        else assert.equal(q.mode,'degraded')
        assert.equal(q.draft.customer_confirmed,false)
        assert.equal(after.draft.customer_confirmed,false)
        assert.equal(calls,0)
        results.push({model,announced,first:q.mode,revoked:after.mode,calls})
      },scoped)
    }
    const end=inspect(t)
    for(const field of ['pc_inquiries','orders','payment_transaction'])assert.equal(end[field],before[field])
    emit('model-boundary-'+zone,{zone,results,policyVersion:1,observedRequests:calls,changes:0})
  }finally{
    monitor.closeAllConnections()
    await new Promise((resolve,reject)=>monitor.close(err=>err?reject(err):resolve()))
  }
}
