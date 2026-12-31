import assert from 'node:assert/strict'
import {randomUUID as uuid} from 'node:crypto'
import {client,fixture,server,primary} from './http.mjs'
import {emit,sha,safeError} from './run.mjs'
import {loginData,signed,consent_rev} from './identities.mjs'
import {request,intake,project} from './lead-edges.mjs'
const makePayload=(owner_ref,purpose='corporate',file)=>{
  const b='qa-'+uuid()
  const part=(name,v)=>'--'+b+'\r\nContent-Disposition: form-data; name="'+name+'"\r\n\r\n'+v+'\r\n'
  const head=part('owner_ref',owner_ref)+part('purpose',purpose)+'--'+b+'\r\nContent-Disposition: form-data; name="file"; filename="sample.png"\r\nContent-Type: image/png\r\n\r\n'
  const bytes=Buffer.concat([Buffer.from(head),file,Buffer.from('\r\n--'+b+'--\r\n')])
  return {bytes,headers:{'Content-Type':'multipart/form-data; boundary='+b}}
}

const attachment=async(u,a,rival,ref)=>{
  const policy={region:'INTL',revision:'qa.1',days:1,approval_ref:uuid(),max_count:2,max_bytes:65536,upload:{inquiry:true}}
  const opts=intake(u,'pc_proof')
  opts.flags.PC_PROOF_POLICY=JSON.stringify({'test-a':policy})
  if(process.argv.includes('focused'))opts.flags.PC_ASSET_MARKETS='test-a'
  await server(u.t,async via=>{
    const bytes=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')
    const add=(who,owner,status,key=uuid())=>{
      const file=makePayload(owner,'inquiry',bytes)
      return who('attachments',status,file.bytes,{via,headers:file.headers,key})
    }
    await add(a,uuid(),404)
    await add(rival,ref,404)
    const key=uuid(),x=await add(a,ref,202,key)
    assert.equal(x.status,'pending')
    assert.equal((await add(a,ref,202,key)).attachment_ref,x.attachment_ref)
    const link='attachments/'+x.attachment_ref+'?purpose=inquiry&owner_ref='+ref
    const check=(who,code,url=link)=>who(url,code,undefined,{via})
    const stat=await check(a,200)
    assert.equal(stat.status,'pending')
    assert.ok(!stat.url&&!stat.content&&!stat.content_base64)
    await check(rival,404)
    assert.equal(await check(a,403,link+'&download=1'),'SCAN_REQUIRED')
    const wrong=await a(link.replace('purpose=inquiry','purpose=corporate'),null,undefined,{via,raw:true})
    emit('wrong-file-context',{status:wrong.status,code:wrong.json.error?.code})
    assert.ok([403,404].includes(wrong.status))
    assert.ok(!wrong.json.data?.content_base64&&!wrong.json.data?.url)
    fixture(u.t,'conversion','expire',{ref:x.attachment_ref})
    await check(a,404)
    emit('claim-proof',{sha256:sha(bytes),status:202,replay:true,pending:403,wrongUse:wrong.status,otherAccount:404,expired:404})
  },opts)
}

export async function claim(u,api,via,errors){
  const a=client(api,primary(u.t),'zh')
  await a('context')
  const input={...project(u),source:'pc.inquiry'}
  const receipt=await a('inquiries',202,input)
  const ref=receipt.ref,link='inquiries/'+ref
  const other=client(api,primary(u.t),'ja')
  await other('context')
  await other(link,404)
  const same=await signed(api,u)
  await same(link,404)
  assert.ok(!(await same('inquiries')).items.some(x=>x.ref===ref))
  const rival=await signed(api,{...u,email:u.linked})
  await rival(link,404)
  const prior=await a(link)
  assert.ok(!prior.claimed&&!prior.ownership_proof)
  const {version}=prior
  const intent={version,confirmation:true}
  await other(link+'/claim-intent',404,intent)
  const start=await a(link+'/claim-intent',200,intent)
  assert.equal(start.expires_in,600)
  await a('auth/login',200,loginData(u))
  await a('context')
  const after=await a(link)
  assert.ok(after.ownership_proof)
  const facts={task_goal:'合成活动现场普通咨询'}
  const contact={...input.contact,phone:'+44 0000000001',company:'Synthetic Local'}
  const body={...intent,contact,ownership_proof:after.ownership_proof,facts,area_ref:u.area,consent_rev}
  const send=(data,status,key=uuid())=>a(link+'/claim',status,data,{key,via})
  await send({...body,ownership_proof:uuid()},403)
  await send({...body,contact:input.contact},422)
  await send({...body,area_ref:null},422)
  await send({...body,facts:{}},422)
  await send({...body,confirmation:false},422)
  const key=uuid()
  const result=await send(body,200,key)
  assert.equal(result.claimed,true)
  assert.equal((await send(body,200,key)).version,result.version)
  await send(body,409)
  const claimed=await a(link)
  assert.equal(claimed.claimed,true)
  assert.ok(!claimed.ownership_proof)
  assert.equal((await same('inquiries')).items.filter(x=>x.ref===ref).length,1)
  await rival(link,404)
  await other(link,404)
  assert.equal(fixture(u.t,'conversion','read').inquiry_claims,1)
  emit('proof-of-ownership',{ref,initial:[404,404,404],intent:200,form:[403,422,422,422,422],claimed:true,replay:200,second:409,foreign:404})
  try{await attachment(u,a,rival,ref)}
  catch(e){errors.push(e);emit('failed-file',safeError(e))}
  return {a,rival,ref,contact,facts,version:claimed.version}
}
