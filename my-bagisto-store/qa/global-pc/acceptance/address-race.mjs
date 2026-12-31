import assert from 'node:assert/strict'
import {randomUUID} from 'node:crypto'
import {emit,save} from './run.mjs'
import {server,fixture} from './http.mjs'
import {policy,signed} from './identities.mjs'

export async function markets(t,credentials,one,make){
  const flags={PC_ACCOUNT_POLICY:policy(t,{email_password:true,postcode:'six_digits'},['test-a','test-b']),
    PC_ASSET_WRITE_MARKETS:'test-a,test-b',PC_ASSET_MARKETS:'test-a,test-b'}
  const config={flags,account:'pc_member'}
  const two=fixture(t,'market-address','init',{ref:randomUUID()})
  assert.deepEqual([one.area[14],two.area[14]],['1','4'])
  assert.ok(two.area&&two.area!==one.area)
  const add=(a,area,tag)=>a('me/addresses',201,{...make(area,tag),default:true})
  const list=async a=>(await a('me/addresses')).items
  await server(t,async api=>server(t,async other=>{
    const a=await signed(api,credentials,'en','test-a')
    const b=await signed(other,credentials,'ja','test-b')
    const peer=await signed(other,credentials,'zh','test-a')
    assert.notEqual(a.ref,b.ref)
    assert.equal(peer.ref,a.ref)
    const seed=await add(b,two.area,'B-default')
    const prior=await list(b)
    assert.equal(prior.length,1)
    assert.ok(prior[0].default)
    assert.deepEqual(await list(a),[])
    await a('me/addresses/'+seed.ref,404,{...make(one.area,'wrong-scope'),version:seed.version,default:true},{method:'PUT'})
    await a('me/addresses',422,{...make(two.area,'wrong-area'),default:true})
    const concurrent=await Promise.all([add(a,one.area,'A-customer'),add(peer,one.area,'A-second')])
    assert.notEqual(concurrent[0].ref,concurrent[1].ref)
    const after=await list(a)
    assert.equal(after.length,2)
    assert.equal(after.filter(x=>x.default).length,1)
    assert.deepEqual(await list(peer),after)
    assert.deepEqual(await list(b),prior)
    const keep=after.find(x=>x.default)
    await peer('me/addresses/'+keep.ref,200,{...make(one.area,'A-edited'),version:keep.version,default:false},{method:'PUT'})
    assert.equal((await list(a)).find(x=>x.default).ref,keep.ref)
    const data=fixture(t,'member','read')
    assert.equal(data.addresses.filter(x=>Number(x.default_address)).length,2)
    assert.deepEqual(data.scopes.map(x=>x.market_id).sort(),[1,1,2])
    save('address-markets',data)
    emit('default-race',{localCustomer:data.id,parallel:[201,201],aAddresses:2,aDefaults:1,bAddresses:1,bDefaults:1,
      forbidden:[404,422],sameCustomer:true,otherMarketUnchanged:true})
  },config),config)
}
