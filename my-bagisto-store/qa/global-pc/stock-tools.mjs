import assert from 'node:assert/strict'
import {spawnSync} from 'node:child_process'
import path from 'node:path'
import {here} from './lab.mjs'
import {registration,regionalRuntime} from './regional.mjs'
import {local} from './staff.mjs'

export const resources=(t,pause=true)=>({resources:{[local(t)]:{read:true,pause}}})
export function checkStock(t,checks,open=true) {
  const run=regionalRuntime(t,registration(t).pin)
  Object.assign(run.options.env,{PC_STOCK_MARKETS:open?local(t):'',PC_PARTNER_MARKETS:t.region==='cn'?'test-cn':'test-a,test-b'})
  const proc=spawnSync('php',[...run.args,path.join(here,'stock-access.php')],{
    ...run.options,input:JSON.stringify(checks),timeout:30000})
  const answer=JSON.parse(proc.stdout)
  assert.ok(proc.status===0 && answer.ok,JSON.stringify(answer))
  return answer.checks
}
