import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import { setTimeout as delay } from 'node:timers/promises'
import fs from 'node:fs'
import path from 'node:path'
import { here, takeOffline, withLab } from './lab.mjs'
import { preparePair } from './pair.mjs'
import { prepareLegacy } from './profile.mjs'
import { deploy, legacy, regionalRuntime, registration, resourcePin } from './regional.mjs'
import { local, region } from './staff.mjs'
import { actors, digest, failure, observe, proposal, publisher } from './catalog-tools.mjs'

const [source, output, ...manifest] = process.argv.slice(2)
const dir = fs.mkdtempSync(path.join(fs.realpathSync(output),'assets-'))
console.log('evidence',path.basename(dir))
const users = actors()
const report = { denied:{}, before:{}, after:{}, accepted:[] }
const bytes = Buffer.from('synthetic inert approved file')
const raw = Buffer.from('synthetic inert source')
const image = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')
const canonical = v => v === null || typeof v !== 'object' ? v : Array.isArray(v) ? v.map(canonical)
  : Object.fromEntries(Object.keys(v).sort().map(k=>[k,canonical(v[k])]))
function row(body,withdraw=false) {
  const payload=JSON.stringify(canonical(withdraw ? { master_uuid:body.master_uuid,version:2 } : body))
  return {uuid:body.master_uuid,version:withdraw?2:1,action:withdraw?'withdraw':'publish',event:randomUUID(),
    payload, digest:digest(payload),actor:randomUUID(),expiry:withdraw?null:body.valid_until.slice(0,-1).replace('T',' ')}
}
const permitted = {CN:['display','delivery'], INTL:['display','delivery']}
const model = {...proposal(users.localuser).data,master_uuid:randomUUID(),kind:'model',version:1,schema:1,scope:permitted}
function asset(kind,changes={},overrides={}) {
  const tech = kind==='skill' ? {role:'finished_package',skill_version:'2.0',channel:'stable',license_mode:'per_device',
    model_ref:model.master_uuid,compatibility_sha256:digest('test-compatibility'),content_sha256:digest(bytes)}
    : {role:'public_media',mime:'image/png',content_sha256:digest(image)}
  return {...model,kind,master_uuid:randomUUID(),technical:{...tech,asset_ref:randomUUID(),license_ref:randomUUID(),...changes},...overrides}
}

function input(t,body,mode='accept',extra={}) {
  return {market:local(t),region:region(t),subject:users.approver,mode,master_uuid:body.master_uuid,version:1,
    digest:row(body).digest,asset_ref:body.technical.asset_ref,license_ref:body.technical.license_ref,
    purpose:body.kind==='skill'?'delivery':'display',skill_asset_id:body.kind==='skill'?561:null,...extra}
}
function run(t,command,expected=null,env={}) {
  const {pin} = registration(t)
  const setup = regionalRuntime(t,{...pin,role:'deploy',user:t.accounts.deploy.name},'deploy','deploy')
  const input=JSON.stringify(command)
  Object.assign(setup.options.env,{
    PC_CATALOG_LOCAL_DESK:JSON.stringify({region:region(t),market:local(t),issuer:'qa-staff',environment:'testing'}),
    PC_CATALOG_ASSET_ACCEPT:'true',PC_CATALOG_ASSET_VERIFY:'true',PC_CATALOG_ASSET_FREEZE:'true',
    PC_CATALOG_INPUT_SHA256:digest(input),PC_CATALOG_ASSET_MAX_BYTES:'1048576',...env
  })
  const proc=spawnSync('php',[...setup.args,path.join(here,'catalog-asset.php')],{...setup.options,input,timeout:45000})
  let value
  try { value=JSON.parse(proc.stdout) } catch { throw new Error('ASSET_FORMAT '+proc.status) }
  if (expected) {
    assert.equal(proc.status,1,expected)
    assert.equal(value.code,expected,expected+' got '+value.code+' '+value.at)
    return value.code
  }
  assert.ok(proc.status===0 && value.ok,'asset '+String(value.code)+' '+String(value.at))
  assert.doesNotMatch(JSON.stringify(value.result),/file|path|url|source|token|sha|secret|customer|device|version|subject|market|region/i)
  return value.result
}

function slot(t) {
  const dir=path.join(resourcePin(t).root,'files')
  assert.equal(fs.realpathSync.native(dir),dir)
  assert.equal(fs.lstatSync(dir).isSymbolicLink(),false)
  return dir
}
const staged=(t,body,content)=>fs.writeFileSync(path.join(slot(t),'catalog-in-'+body.technical.asset_ref),content,{flag:'wx'})
const objects=t=>fs.readdirSync(slot(t)).filter(x=>x.startsWith('catalog-object-')).length
const importRows=(t,rows)=>observe(t,'asset-release',{rows:rows.map(b=>row(b))})
const deny=(name,t,cmd,reason='ACTION_DENIED',env={})=>{
  report.denied[name]=run(t,cmd,reason,env)
}
function receive(t,body) {
  const accepted=run(t,input(t,body))
  assert.equal(accepted.status,'accepted')
  assert.equal(accepted.replayed,false)
  assert.deepEqual(run(t,input(t,body)),{...accepted,replayed:true})
  const verified=run(t,input(t,body,'verify'))
  assert.equal(verified.status,'verified')
  assert.equal(accepted.ref,verified.ref)
  report.accepted.push({region:region(t),kind:body.kind,bytes:accepted.bytes,verified:true})
  return accepted.ref
}

await withLab(async ([cn,intl])=>{
  try {
    await preparePair([cn,intl],source,manifest,['intl'])
    const old=prepareLegacy(cn)
    report.closed=await legacy(cn,old)
    const skill=asset('skill'),media=asset('media')
    for (const t of [cn,intl]) {
      publisher(t,old.password,users,false,false,true)
      const modules=[...(t===cn?[]:['catalog.versions']),'catalog.local','catalog.assets']
      for(const step of ['installed','verified']) {
        assert.equal(deploy(t,{...registration(t).pin,modules}).modules['catalog.assets'],step)
      }
      report.before[t.region]=observe(t,'asset-seed',{package:digest(bytes),source:digest(raw)})
      importRows(t,[model,skill,media])
    }
    console.log('prepared assets')
    staged(cn,skill,bytes)
    staged(cn,media,image)
    const cnReceipt=receive(cn,skill)
    receive(cn,media)
    assert.equal(objects(cn),2)
    deny('zone',intl,input(cn,skill))
    deny('noFallback',intl,input(intl,skill),'ASSET_MISSING')
    assert.equal(objects(intl),0)
    staged(intl,skill,bytes)
    staged(intl,media,image)
    const basic = input(intl,skill)
    deny('role',intl,{...basic,subject:users.localuser})
    deny('market',intl,{...basic,market:'test-b'})
    deny('license',intl,{...basic,license_ref:randomUUID()},'VERSION_CONFLICT')
    deny('wrongVersion',intl,{...basic,version:2},'VERSION_CONFLICT')
    deny('wrongReference',intl,{...basic,asset_ref:randomUUID()},'VERSION_CONFLICT')
    deny('rejected',intl,{...basic,skill_asset_id:563})
    deny('unapprovedBuild',intl,{...basic,skill_asset_id:564})
    deny('wrongModel',intl,{...basic,skill_asset_id:565})
    deny('mediaUsedForPackage',intl,input(intl,media,'accept',{purpose:'delivery'}))
    deny('packageUsedForMedia',intl,{...basic,purpose:'display'})
    deny('size',intl,basic,'ASSET_SIZE',{PC_CATALOG_ASSET_MAX_BYTES:'2'})
    const mismatched=asset('media'),invalid=asset('media',{mime:'image/webp'}),sourceFile=asset('skill',{content_sha256:digest(raw)})
    const beta=asset('skill',{channel:'beta'}),display=asset('skill',{},{scope:{INTL:['display']}})
    const wrongScope=asset('media',{},{scope:{CN:['display']}})
    importRows(intl,[mismatched,invalid,sourceFile,beta,display,wrongScope])
    staged(intl,mismatched,raw)
    staged(intl,invalid,image)
    staged(intl,sourceFile,raw)
    deny('digest',intl,input(intl,mismatched),'ASSET_DIGEST')
    deny('mime',intl,input(intl,invalid),'ASSET_FORMAT')
    deny('source',intl,input(intl,sourceFile,'accept',{skill_asset_id:562}),'SOURCE_DENIED')
    deny('beta',intl,input(intl,beta))
    deny('displayOnly',intl,input(intl,display))
    deny('scope',intl,input(intl,wrongScope))
    assert.equal(objects(intl),0)
    assert.notEqual(receive(intl,skill),cnReceipt)
    const ref=receive(intl,media)
    console.log('region receipts verified')
    const short=asset('media',{},{valid_until:new Date(Date.now()+8500).toISOString().slice(0,19)+'Z'})
    importRows(intl,[short])
    staged(intl,short,image)
    receive(intl,short)
    const stop={PC_CATALOG_ASSET_ACCEPT:'false',PC_CATALOG_ASSET_VERIFY:'false'}
    deny('intakeOff',intl,basic,'ACTION_DENIED',stop)
    deny('verifyOff',intl,input(intl,skill,'verify'),'ACTION_DENIED',stop)
    const freeze={mode:'freeze',subject:users.approver,market:local(intl),region:region(intl),
      master_uuid:media.master_uuid,version:1,ref}
    const frozen=run(intl,freeze,null,stop)
    assert.equal(frozen.status,'frozen')
    assert.deepEqual(run(intl,freeze,null,stop),{...frozen,replayed:true})
    deny('frozen',intl,input(intl,media,'verify'),'ASSET_FROZEN')
    deny('frozenImport',intl,input(intl,media),'ASSET_FROZEN')
    assert.equal(run(intl,input(intl,skill,'verify')).status,'verified')
    observe(intl,'asset-block')
    deny('blocked',intl,input(intl,skill,'verify'))
    const key=digest(local(cn)+'|'+row(media).digest)
    const file=path.join(slot(cn),'catalog-object-'+key)
    assert.equal(fs.realpathSync.native(file),file)
    assert.deepEqual(fs.readFileSync(file),image)
    fs.appendFileSync(file,Buffer.from([0]))
    deny('tamperedAfterReceipt',cn,input(cn,media,'verify'),'ASSET_DIGEST')
    assert.equal(run(cn,input(cn,skill,'verify')).status,'verified')
    observe(cn,'asset-release',{rows:[row(skill,true)]})
    deny('withdrawn',cn,input(cn,skill,'verify'),'RELEASE_INACTIVE')
    deny('withdrawnImport',cn,input(cn,skill),'RELEASE_INACTIVE')
    await delay(Math.max(0,Date.parse(short.valid_until)-Date.now()+1100))
    deny('expired',intl,input(intl,short,'verify'))
    deny('expiredImport',intl,input(intl,short))
    for(const t of [cn,intl]) {
      const data=report.after[t.region]=observe(t,'asset-proof')
      assert.deepEqual(data.counts,report.before[t.region].counts)
      assert.equal(data.receipts.length,t===cn?2:3)
      assert.equal(data.audit['catalog.asset.accept'],data.receipts.length)
      assert.equal(data.audit['catalog.asset.verify'],data.receipts.length+1)
      assert.equal(data.audit['catalog.asset.freeze']??0,t===cn?0:1)
      assert.equal(objects(t),data.receipts.length)
    }
    await takeOffline(intl)
    deny('cnStopped',cn,input(cn,media),'ACTION_DENIED',stop)
    assert.deepEqual(observe(cn,'asset-proof'),report.after.cn)
    report.rollback=await legacy(cn,old)
    assert.deepEqual(report.closed,report.rollback)
    fs.writeFileSync(path.join(dir,'assets.json'),JSON.stringify(report,null,2)+'\n',{flag:'wx'})
    console.log('passed',report.accepted.length,Object.keys(report.denied).length)
  } catch(e) { failure(e) }
})
