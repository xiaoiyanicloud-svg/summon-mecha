import assert from 'node:assert/strict'
import {spawnSync} from 'node:child_process'
import path from 'node:path'
import {qa,runtime,emit,save,registration,sha} from './run.mjs'
import {fixture} from './http.mjs'
import {uuid,state,store,market} from './storefront.mjs'
import {money,access,office} from './office.mjs'

const {here}=await qa('lab')
const {command,record}=await qa('market-tools')
const {regionalRuntime}=await qa('regional')
export const iso=date=>new Date(date).toISOString().split('.')[0]+'Z'
export const inspect=t=>fixture(t,'delivery','state')
export const day=days=>iso(Date.now()+days*86400000).slice(0,10)
export const permissions={
  maker:[...access.maker,'resource.bind','resource.read','fulfillment.read','fulfillment.assign','fulfillment.ship',
    'fulfillment.handover','fulfillment.return','fulfillment.inspect','fulfillment.complete','settlement.read','settlement.prepare'],
  checker:[...access.checker,'fulfillment.read','settlement.read','settlement.review','settlement.ack']
}
async function prepare({t,users,item}){
  const {args,options}=runtime(t,'schema')
  assert.equal(t.region,'intl')
  const source_ref=item.source.source_ref
  Object.assign(options.env,{SCENE_RESERVATIONS_ENABLED:'true',PC_CALENDAR_MARKETS:market})
  // 使用项目原有的纯合成档期夹具，仅生成两条库存编号及配套排期。
  const seed=spawnSync('php',[...args,path.join(here,'calendar.php'),'seed'],
    {...options,input:JSON.stringify({market,source_ref}),timeout:35000})
  assert.equal(seed.status,0,'calendar fixture')
  const result=JSON.parse(seed.stdout)
  assert.ok(result.ok)
  const {members,until}=result.data
  const calendar={source_ref,approval_ref:uuid(),version:0,valid_until:until,before_minutes:0,after_minutes:0,members}
  const version=record(t,command(t,users.localuser,'calendar',calendar)).version
  assert.equal(version,1)
  emit('calendar-linked',{version,count:members.length,source_ref})
}
export async function rental(t){
  const s=await store(t,{flow:'rent',amount:19000,deposit:10000,access:permissions,prepare})
  const {sources}=inspect(t)
  const {partner_ref,agreement_ref,timezone}=sources.find(x=>x.ref===s.item.source.source_ref)
  const terms={partner_ref,agreement_ref,timezone,currency:'USD',basis:'net_collected_ex_deposit',rounding:'floor',
    approval_ref:uuid(),share_bps:6250}
  assert.ok(partner_ref&&agreement_ref&&timezone)
  const clause_ref=uuid()
  s.settings={...s.settings,partner_terms:terms,deduction_policy:{clause_ref,unit_cap:money(5000)}}
  s.flags={...s.flags,PC_INTL_CHECKOUT:s.map(s.settings),PC_CALENDAR_MARKETS:market,
    PC_INTL_CLAIM_MARKETS:market,
    PC_RENTAL_LINKS:JSON.stringify({region:'INTL',instance_tag:t.uuid,approval_ref:uuid(),markets:{[market]:true}})}
  const window={start_on:day(7),duration_days:2}
  emit('terms',{timezone,partner_ref,agreement_ref,share_bps:6250,window,clause_ref})
  return {...s,terms,clause_ref,window}
}
export function dispatch(s,work,evidence={},extra={}){
  return office(s,work,'pc_dispatch',{PC_FULFILLMENT_MARKETS:market,PC_FULFILLMENT_START_MARKETS:market,
    PC_FULFILLMENT_FOLLOW_MARKETS:market,PC_FINANCE_EVIDENCE:JSON.stringify({[market]:evidence}),
    PC_CALENDAR_MARKETS:market,SCENE_RESERVATIONS_ENABLED:'true',PC_RENTAL_LINKS:s.flags.PC_RENTAL_LINKS,...extra})
}
export function bills(s,work,evidence={}){
  return office(s,work,'pc_bill',{PC_SETTLEMENT_READ_MARKETS:market,PC_SETTLEMENT_PREPARE_MARKETS:market,
    PC_SETTLEMENT_REVIEW_MARKETS:market,PC_FINANCE_EVIDENCE:JSON.stringify({[market]:evidence})})
}
export function statement(s,events){
  const t=s.t
  const {pin}=registration(t)
  const {args,options}=regionalRuntime(t,{...pin,role:'import',user:t.accounts.pc_match.name},'import','pc_match')
  const rows=events.map(({tx,merchant_order_no,operation,amount,occurred_at})=>({provider_tx:tx,merchant_order_no,
    kind:operation==='charge'?'payment':operation==='charge_deposit'?'deposit':operation,amount,occurred_at}))
  const until=iso(Date.now())
  assert.ok(rows.every(r=>r.occurred_at<until))
  const manifest={region:'INTL',market,batch_ref:uuid(),account_ref:s.ref,currency:'USD',from:iso(Date.now()-3600000),until,rows}
  const input=JSON.stringify(manifest)
  Object.assign(options.env,{PC_STATEMENT_IMPORT:'true',PC_STATEMENT_SHA256:sha(input),
    PC_INTL_SIGNATORIES:s.flags.PC_INTL_SIGNATORIES})
  const results=[]
  for(let i=0;i<2;i++){
    const cmd=spawnSync('php',[...args,path.join(t.app,'bootstrap/region-reconcile.php')],{...options,input,timeout:35000})
    const reason=cmd.stderr.toString().trim()
    assert.equal(cmd.status,0,'region-reconcile '+(/^[A-Z_]+$/.test(reason)?reason:'runtime'))
    const reply=JSON.parse(cmd.stdout)
    results.push(reply)
    assert.equal(reply.matched,rows.length)
    assert.equal(reply.differences,0)
  }
  assert.deepEqual(results[1],results[0])
  const status=inspect(t).statements
  assert.equal(status.length,1)
  assert.equal(status[0].differences,0)
  save('statement',{sha256:sha(input),kinds:rows.map(r=>[r.kind,r.amount]),results,status})
  emit('statement-import',{results,repeat:1,posted:status.length})
}
