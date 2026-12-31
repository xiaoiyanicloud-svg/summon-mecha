import assert from 'node:assert/strict'
import {qa,run,emit,save,sha,legacy,safeError} from './run.mjs'
import {server} from './http.mjs'
import {state,buyer,preview,order,store,market,pc,uuid} from './storefront.mjs'
import {office,audit,money} from './office.mjs'
import {signed} from './identities.mjs'

const access={maker:['finance.read','finance.account.record','finance.account.review','finance.record','finance.review','order.read'],
  checker:['finance.read','finance.account.review','finance.review','order.read']}
const reason='Isolated test only'
const flags={PC_ACCOUNT_ENROLL_MARKETS:market,PC_BANK_NOTICE_MARKETS:market}
const date=()=>new Date(Date.now()-60000).toISOString().replace(/\.\d+Z$/,'Z')

async function initialize(s){
  const ref=uuid()
  // 这组字符不对应金融机构或可用账号，禁止真实转账。
  const paper={...s.config,provider:'bank',credentials_ref:'intl.acceptance.'+uuid(),approval_ref:uuid(),
    beneficiary:'QA synthetic',methods:['corporate'],bank_name:'Test fixture only',account_no:'QA NO TRANSFERS'}
  delete paper.merchant
  const stamp=JSON.stringify({[market]:{[s.ref]:s.config,[ref]:paper}})
  s.flags.PC_INTL_SIGNATORIES=stamp
  await office(s,async(maker,checker)=>{
    const path='payment-accounts'
    const registration={account_ref:ref,evidence_ref:uuid(),reason}
    const item=await maker.post(path,registration,201)
    assert.equal(item.status,'submitted')
    const review=path+'/'+ref+'/review'
    await maker.post(review,audit(item.version),403)
    const ok=await checker.post(review,audit(item.version),200)
    assert.equal(ok.status,'approved')
    await checker.post(review,audit(item.version),409)
    emit('mock-counterparty',{self:403,approve:ok.status,repeat:409})
  },'pc_enroll',flags)
  const sales={...s.sales,methods:{corporate:{kind:'review',enabled:true,account_ref:ref,approval_ref:paper.approval_ref}}}
  const policy={region:'INTL',revision:'qa.1',days:1,approval_ref:uuid(),max_count:2,max_bytes:65536,upload:{corporate:true}}
  Object.assign(s.flags,{PC_SALES_POLICY:s.map(sales),PC_PROOF_POLICY:JSON.stringify({[market]:policy}),PC_BANK_NOTICE_MARKETS:market})
  s.bank=ref
}
const makePayload=(owner_ref,purpose='corporate',file)=>{
  const b='qa-'+uuid()
  const part=(name,v)=>'--'+b+'\r\nContent-Disposition: form-data; name="'+name+'"\r\n\r\n'+v+'\r\n'
  const head=part('owner_ref',owner_ref)+part('purpose',purpose)+'--'+b+'\r\nContent-Disposition: form-data; name="file"; filename="sample.png"\r\nContent-Type: image/png\r\n\r\n'
  const bytes=Buffer.concat([Buffer.from(head),file,Buffer.from('\r\n--'+b+'--\r\n')])
  return {bytes,headers:{'Content-Type':'multipart/form-data; boundary='+b}}
}
async function upload(s,a,row,rival,other){
  await server(s.t,async via=>{
    const key=uuid()
    const file=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')
    const submit=(client,bytes,status,id=uuid())=>{
      const req=makePayload(row.ref,'corporate',bytes)
      return client('attachments',status,req.bytes,{via,key:id,headers:req.headers})
    }
    assert.equal(await submit(a,Buffer.from('Synthetic invalid document'),415),'FILE_REJECTED')
    const created=await submit(a,file,202,key)
    assert.equal(created.status,'pending')
    const ref=created.attachment_ref
    assert.equal((await submit(a,file,202,key)).attachment_ref,ref)
    const browse=owner=>'attachments/'+ref+'?purpose=corporate&owner_ref='+owner
    const read=browse(row.ref)
    assert.equal((await a(read,200,undefined,{via})).status,'pending')
    await rival(read,404,undefined,{via})
    await a(browse(other.ref),404,undefined,{via})
    assert.equal(await a(read+'&download=1',403,undefined,{via}),'SCAN_REQUIRED')
    const body={...row.body,proof_ref:ref}
    assert.equal(await a(row.notice,403,body),'SCAN_REQUIRED')
    emit('locked-attachment',{status:202,sameKey:true,sha256:sha(file),scan:'pending',rival:404,otherOrder:404,
      invalidType:415,downloadBlocked:403,unsafeNotice:403,scanner:'not configured'})
  },pc(s,{account:'pc_proof'}))
}
async function next(s,a,address){
  const proof=await preview(s,a,address)
  const row=await order(a,proof)
  const current=()=>a('orders/'+row.ref)
  const o=await current()
  assert.deepEqual(o.payment_methods,['corporate'])
  const attempt=await a('orders/'+row.ref+'/payment-attempts',201,{version:o.version,method:'corporate',return_key:'order'})
  assert.equal(attempt.status,'awaiting_transfer')
  assert.equal(attempt.can_report,true)
  assert.deepEqual(attempt.amount,money(76000))
  assert.equal(attempt.next_action.account.account_no,'QA NO TRANSFERS')
  const body={version:(await current()).version,payer_name:'Synthetic buyer',bank_reference:'QA-'+uuid(),
    transferred_at:date(),amount:attempt.amount}
  const notice='orders/'+row.ref+'/corporate-notices'
  const proofRow={region:'INTL',account_ref:s.bank,payee_ref:s.config.legal_ref,attempt_ref:attempt.attempt_ref,
    contract_ref:o.contract.ref,result:'received',occurred_at:date(),bank_reference:body.bank_reference,amount:attempt.amount}
  return {current,ref:row.ref,notice,body,proof:proofRow,attempt:attempt.attempt_ref}
}

async function record(s,a,accepted,rejected,short){
  const refs=[uuid(),uuid(),uuid(),uuid()]
  const proofs={
    [refs[0]]:accepted.proof,
    [refs[1]]:{...rejected.proof,result:'no_transfer'},
    [refs[2]]:{...short.proof,amount:money(75000)},
    [refs[3]]:{...accepted.proof,occurred_at:'2025-02-01T01:05:00Z'}
  }
  await office(s,async(maker,checker)=>{
    const before=state(s.t)
    assert.equal(before.facts.length,0)
    assert.equal(before.dispatch.length,0)
    assert.ok(before.attempts.every(row=>row.status==='submitted'))
    const act=(who,row,action,status,payload)=>who.post('payments/'+row.attempt+'/'+action,payload,status)
    const note=(row,i)=>({reason,evidence_ref:refs[i],version:before.attempts.find(r=>r.ref===row.attempt).version})
    const payload=note(accepted,0)
    await act(checker,accepted,'record',403,payload)
    const one=await act(maker,accepted,'record',200,payload)
    assert.equal(one.status,'recorded')
    assert.equal((await accepted.current()).payment_state,'reviewing')
    const confirm={...payload,version:one.version,decision:'approve'}
    await act(maker,accepted,'review',403,confirm)
    assert.equal(await act(checker,accepted,'review',409,{...confirm,evidence_ref:refs[3]}),'EVIDENCE_CHANGED')
    assert.equal(state(s.t).facts.length,0)
    const ok=await act(checker,accepted,'review',200,confirm)
    assert.equal(ok.status,'confirmed')
    assert.equal(await act(checker,accepted,'review',409,confirm),'VERSION_CONFLICT')
    const paid=await accepted.current()
    assert.equal(paid.payment_state,'confirmed')
    assert.equal(paid.status,'processing')
    const refused=note(rejected,1)
    const rr=await act(maker,rejected,'record',200,refused)
    const cancel=await act(checker,rejected,'review',200,{...refused,version:rr.version,decision:'reject'})
    assert.equal(cancel.status,'rejected')
    assert.equal((await rejected.current()).payment_state,'unconfirmed')
    const conflict=await act(maker,short,'record',200,note(short,2))
    assert.equal(conflict.reason,'BANK_MISMATCH')
    assert.equal((await short.current()).payment_state,'reconciling')
    const after=state(s.t)
    save('bank-review',{before,after})
    assert.deepEqual(after.facts.map(r=>[r.kind,r.signed_minor,r.currency]),[['payment',76000,'USD']])
    assert.deepEqual(after.cases.map(r=>r.reason),['BANK_MISMATCH'])
    assert.equal(after.shipments,0)
    assert.equal(after.fulfillments,0)
    assert.equal(after.dispatch.length,0)
    emit('bank-review',{before:before.facts.length,after:after.facts.length,amount:76000,
      self:403,changedProof:409,repeated:409,reject:cancel.status,short:conflict.reason,dispatched:0})
  },'pc_bank',{...flags,PC_FINANCE_EVIDENCE:JSON.stringify({[market]:proofs})})
}
await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const s=await store(intl,{access,extra:['pc.proofs']})
  let attachmentError
  try{
    await initialize(s)
    await server(intl,async api=>{
      const {a,address_ref}=await buyer(s,api)
      const rival=await signed(api,{...s.u,email:s.u.linked})
      const accepted=await next(s,a,address_ref)
      const rejected=await next(s,a,address_ref)
      const short=await next(s,a,address_ref)
      const before=state(intl)
      try{await upload(s,a,accepted,rival,rejected)}
      catch(e){emit('failed-upload',safeError(e));attachmentError=e}
      assert.equal(await a(accepted.notice,422,{...accepted.body,amount:money(75999)}),'AMOUNT_MISMATCH')
      assert.deepEqual(state(intl),before)
      const key=uuid()
      const first=await a(accepted.notice,202,accepted.body,{key})
      assert.equal(first.status,'submitted')
      assert.equal((await a(accepted.notice,202,accepted.body,{key})).notice_ref,first.notice_ref)
      const copied={...rejected.body,bank_reference:accepted.body.bank_reference.toLowerCase()}
      assert.equal(await a(rejected.notice,409,copied),'REFERENCE_UNAVAILABLE')
      for(const row of [rejected,short])assert.equal((await a(row.notice,202,row.body)).status,'submitted')
      assert.equal((await accepted.current()).payment_state,'reviewing')
      emit('notices',{status:202,amountMismatch:422,referenceReuse:409,accepted:3,receiptReplay:true,attachmentRequired:false})
      await record(s,a,accepted,rejected,short)
    },pc(s))
    if(attachmentError)throw attachmentError
  }finally{
    assert.deepEqual(await legacy(cn,old),baseline)
    emit('bank-closed',baseline)
  }
})
