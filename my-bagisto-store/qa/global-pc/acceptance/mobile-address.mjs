import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {emit,php,qa,save,source} from './run.mjs'
import {fixture} from './http.mjs'

// 使用原始 P00 样本和原始比较器。三个分支另走旧客户 HTTP，不改样本、不豁免字段。
export async function mobileAddress(cn) {
  const {mobile}=await qa('mobile')
  const {compareMobile}=await qa('compare-mobile')
  const expected=JSON.parse(fs.readFileSync(path.resolve(source,'../docs/global-pc/evidence/mobile/http.json')))
  let old
  const now=await mobile(cn,async({credentials,guest,guestOrder,product})=>{
    const {password}=credentials
    const {prefix}=php(cn,'app','admin.php',[],{password,guestOrder})
    old={password,prefix,product,guest,guestOrder}
  })
  save('mobile',now)
  const delta=compareMobile(expected,now)
  emit('mobile-comparison',{count:now.results.length,delta})
  assert.deepEqual(delta,[])
  const {withHttp}=await qa('backend')
  const step=action=>fixture(cn,'mobile-address',action)
  const {order}=step('inspect')
  await withHttp(cn,async origin=>{
    const headers={Accept:'application/json','Content-Type':'application/json','X-Guest-Key':old.guest}
    const login=await fetch(origin+'/api/customer/login',{headers,method:'POST',redirect:'error',
      body:JSON.stringify({email:'case01@example.invalid',password:old.password}),signal:AbortSignal.timeout(15000)})
    assert.equal(login.status,200)
    const token=(await login.json()).data.token
    assert.ok(token)
    const read=async()=>{
      const res=await fetch(origin+'/api/customer/orders/'+order,{headers:{...headers,Authorization:'Bearer '+token},
        redirect:'error',signal:AbortSignal.timeout(15000)})
      assert.equal(res.status,200)
      const view=(await res.json()).data
      assert.equal(view.billing_address.city,'合成城市')
      return view.shipping_address
    }
    assert.equal(await read(),null)
    step('different')
    const changed=await read()
    assert.equal(changed.city,'另一合成城市')
    assert.equal(changed.additional,null)
    step('unmarked')
    assert.equal((await read()).city,'合成城市')
    step('restore')
    assert.equal(await read(),null)
    assert.equal(step('inspect').order,order)
  })
  emit('address-contract',{storedShipping:1,single:null,different:'visible',unmarked:'visible',restored:true})
  return old
}
