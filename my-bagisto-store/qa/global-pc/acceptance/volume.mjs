import assert from 'node:assert/strict'
import {run,qa,emit,legacy,save,siteTest,sha,safeError} from './run.mjs'
import {flags,visible} from './visible-catalog.mjs'
import {client,server,fixture,webBridge,choose} from './http.mjs'
import {shot,open} from './entry-checks.mjs'
const {runMarket,asOperator}=await qa('market-tools')
const ids=items=>items.map(item=>item.public_id)
const digest=items=>sha([...items].sort().join('\n'))
async function walk(read,volume,limit,extra){
  const found=new Set(),cursorSet=new Set(),rows=[]
  const expected=new Set(volume.visible)
  const x=new URLSearchParams({...extra,limit})
  let rev,first,second
  const write=()=>save('pages-'+limit,{limit,extra,rows,digest:digest(found)})
  try{
    do{
      const at=Date.now()
      const reply=await read('products?'+x)
      const page=rows.length+1
      if(page===1){
        first=reply.items[0]
        second=reply.next_cursor
        rev=reply.catalog_rev
      }
      assert.ok(page<=Math.ceil(1001/limit))
      assert.equal(reply.catalog_rev,rev)
      const list=ids(reply.items)
      const n=list.length
      rows.push({page,n,first:list[0],last:list.at(-1),digest:digest(list),ms:Date.now()-at})
      for(const ref of list){
        assert.ok(!found.has(ref)&&expected.has(ref))
        found.add(ref)
      }
      if(!reply.next_cursor)break
      assert.equal(n,limit)
      assert.ok(!cursorSet.has(reply.next_cursor))
      cursorSet.add(reply.next_cursor)
      x.set('cursor',reply.next_cursor)
      if(page===1||page%10===0)emit('traversal',{limit,page,unique:found.size})
    }while(true)
    assert.deepEqual(found,expected)
    assert.equal(rows.length,limit===24?42:21)
    assert.equal(rows.at(-1).n,limit===24?17:41)
    const result={limit,pages:rows.length,last:rows.at(-1).n,unique:found.size,exclusions:volume.skipped.length,
      digest:digest(found),firstPage:rows[0].digest,first:rows[0].first,final:rows.at(-1).last}
    emit('CA03-pages',result)
    return {first,second,result,rev}
  }finally{write()}
}
async function clientReset(api,ws,old,seed,initial){
  const t=api.t
  const result=await webBridge({intl:api},{catalog:true,services:{rent:true}},async(page,base,requests)=>{
    try{
      await choose(page,base,seed.market)
      await open(page,base,'/products/?view=market')
      const next=page.locator('.pc-pager').getByText('下一页',{exact:true})
      await next.waitFor()
      const cards=()=>page.locator('#pc-content a.pc-title').evaluateAll(a=>a.map(x=>x.id.replace(/^pc-product-/,'')))
      const one=await cards()
      assert.equal(one.length,24)
      assert.equal(digest(one),initial.result.firstPage)
      await runMarket(t,old,base=>asOperator(t,base,old,'approver',async({post})=>{
        const part='listings/'+seed.listing+'/withdraw'
        const resp=await post(part,{version:3,reason:'QA withdraw original item'},200)
        assert.equal(resp.status,'withdrawn')
      }))
      const offset=requests.length
      await next.click()
      await page.getByText(/目录已更新/).first().waitFor()
      assert.equal(await page.locator('.pc-pager span').textContent(),'1')
      const rerun=await cards()
      assert.equal(rerun.length,24)
      assert.ok(!rerun.includes(seed.product_ref))
      const seen=requests.slice(offset).filter(x=>x[2]?.endsWith('/products')).map(r=>r[3])
      assert.deepEqual(seen,[409,200])
      await shot(page,'stale-first-page')
      const a=client(api)
      const follow=await a('products?limit=24')
      assert.deepEqual(rerun,ids(follow.items))
      assert.notEqual(follow.catalog_rev,initial.rev)
      assert.equal(await a('products/'+seed.product_ref,404),'NOT_FOUND')
      assert.equal(await a('products/'+seed.product_ref+'/related',404),'NOT_FOUND')
      const related=await a('products/'+rerun[0]+'/related')
      assert.ok(!ids(related.items).includes(seed.product_ref))
      emit('catalog-browser-reset',{seen,revisionChanged:true,shown:rerun.length,detail:404,siblings:404,recommendations:related.items.length})
    }catch(e){await shot(page,'stale-failure');throw e}
  },fn=>fn(ws))
  save('stale-browser',result)
}

await run(async(cn,intl)=>{
  const {prepareLegacy}=await qa('profile')
  const old=prepareLegacy(cn)
  const baseline=await legacy(cn,old)
  const seed=await visible(intl,old)
  let layoutFailure
  if(process.argv.includes('layout')){
    const {responsive}=await import('./responsive.mjs')
    try{
      await siteTest(ws=>server(intl,api=>webBridge({intl:api},{catalog:true,services:{rent:true}},
        async(page,base,log,context)=>{
          await choose(page,base,seed.market)
          await responsive(page,base,{intl:seed},log,context)
        },fn=>fn(ws)),{origin:ws.base,flags:flags(intl)}))
      emit('checked','layout')
    }catch(e){
      emit('failed-layout',safeError(e))
      layoutFailure=e
    }
  }
  const volume=fixture(intl,'volume','seed')
  assert.equal(volume.visible.length,1001)
  assert.equal(new Set(volume.visible).size,1001)
  emit('fixture-1001',{expected:digest(volume.visible),hidden:volume.skipped})
  await siteTest(ws=>server(intl,async api=>{
    const a=client(api)
    const initial=await walk(a,volume,24,{})
    const {category_refs,brand}=initial.first
    assert.ok(category_refs[0]&&brand.ref)
    const filters={sort:'newest',flow:'rent',category:category_refs[0],brand:brand.ref}
    const other=await walk(a,volume,48,filters)
    assert.equal(initial.result.digest,other.result.digest)
    const stale='products?limit=24&cursor='+encodeURIComponent(initial.second)
    for(const [k,v] of Object.entries(filters))assert.equal(await a(stale+'&'+k+'='+v,409),'CURSOR_STALE')
    assert.equal(await client(api,'test-a','ja')(stale,409),'CURSOR_STALE')
    const elsewhere=await client(api,'test-b')(stale,null,undefined,{raw:true})
    assert.ok([403,404,409,503].includes(elsewhere.status)&&!elsewhere.json.data?.items)
    for(const x of volume.skipped)assert.equal(await a('products/'+x,404),'NOT_FOUND')
    emit('filter-cursors',{sort:409,flow:409,brand:409,category:409,language:409,unpublishedMarket:elsewhere.status})
    await clientReset(api,ws,old,seed,initial)
  },{origin:ws.base,flags:flags(intl)}))
  assert.deepEqual(await legacy(cn,old),baseline)
  emit('CN-restored',baseline)
  if(layoutFailure)throw layoutFailure
})
