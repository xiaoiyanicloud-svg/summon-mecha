import assert from 'node:assert/strict'
import {randomUUID as uuid} from 'node:crypto'
import {emit} from './run.mjs'
import {server,diagnosis} from './http.mjs'
import {signed} from './identities.mjs'
import {intake} from './lead-edges.mjs'

// 只用不存在的模拟权益编号观察框架路由。成功到达业务端也不发放任何许可。
export async function proveRedirect(u,api){
  const a=await signed(api,u)
  const policy=intake(u,'pc_receipt')
  policy.flags.PC_ASSET_MARKETS='test-a'
  const route='entitlements/'+uuid()+'/'
  await server(u.t,async via=>{
    const ordinary=await a(route+'delivery',null,{}, {via,raw:true})
    const report=await a(route+'installation-report',null,{}, {via,raw:true})
    const observed=diagnosis(u.t).reports.http??[]
    const data={control:ordinary.status,report:report.status,trace:observed.flat().filter(x=>x[0]==='ReceiptRoute')}
    emit('report-path',data)
    assert.equal(ordinary.status,404)
    assert.ok([404,503].includes(report.status))
    assert.ok(data.trace.length)
    if(report.status===503)assert.deepEqual(data.trace[0].slice(1,4),[302,'admin',false])
    else assert.equal(data.trace[0][1],404)
  },{...policy,inspect:true})
}
