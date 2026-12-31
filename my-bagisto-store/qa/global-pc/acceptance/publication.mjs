import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {randomUUID as uuid} from 'node:crypto'
import {createRequire} from 'node:module'
import {siteTest,save,emit,safeError,sha,website} from './run.mjs'

const {PUBLIC_HTML}=createRequire(import.meta.url)(path.join(website,'server/public.js'))
const labels={zh:'合成样品',en:'Synthetic sample',ja:'合成サンプル'}
const prefixes={zh:'',en:'/en',ja:'/ja'}
const langs=Object.keys(prefixes)
const services=['rent','buy','skills','develop','parts','support']
const bytes=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')
const digest=sha(bytes)
const media='/media/pc/'+digest
const expiry=ms=>new Date(Date.now()+ms).toISOString()
const fields={type:'image',sha256:digest,width:1,height:1}
function item(code,withImage=false){
  const translations=Object.fromEntries(langs.map(l=>[l,{title:labels[l]+' '+code,description:labels[l]+' 2026 '+code,
    specs:[{label:'QA',value:'XYZ'}],compatibility:[],media:withImage?[{...fields,alt:labels[l]}]:[]}]))
  return {ref:uuid(),approval_ref:uuid(),revision:3,status:'public',model:uuid(),version:1,previous:[uuid()],
    expires:expiry(900000),browse:{category:'accessory',brand:'QA',brand_en:'QA',flows:['parts']},
    translations,assets:withImage?{[digest]:'image/png'}:{}}
}
const primary=item('ALPHA',true),other=item('BETA'),hidden=item('GAMMA'),lapsed=item('DELTA'),reference=item('EPSILON')
hidden.status='withdrawn';lapsed.expires=expiry(-1000);reference.browse.reference_only=true
const doc={schema:1,revision:3,items:[primary,other,hidden,lapsed,reference]}
const input=JSON.stringify(doc)
const pin={revision:3,sha256:sha(input)}
const details=ref=>'/products/'+ref+'/'
const locs=xml=>[...xml.matchAll(/<loc>([^<]*)<\/loc>/g)].map(x=>new URL(x[1]))
const one=(s,re)=>{const found=s.match(re);assert.ok(found,'missing '+re.source.slice(0,56));return found[1]}
const results=[],errors=[]
async function check(section,work){
  try{await work();emit('checked',section)}
  catch(e){emit('failed-'+section,safeError(e));errors.push(e)}
}

await siteTest(async ws=>{
  const cfg={enabled:true,origin:ws.base,targets:[{origin:ws.mockURL,host:'pc-intl.example.invalid',markets:['test-a']}],
    pages:{account:true,inquiries:true,checkout:true,orders:true,projects:true,catalog:true,
      services:Object.fromEntries(services.map(flow=>[flow,true])),publication:pin}}
  const write=(name,obj)=>fs.writeFileSync(path.join(ws.data,name),JSON.stringify(obj),{flag:'wx'})
  write('pc-gateway.json',cfg)
  write('pc-public.json',doc)
  const directory=path.join(ws.data,'pc-media')
  fs.mkdirSync(directory)
  fs.writeFileSync(path.join(directory,digest),bytes,{flag:'wx'})
  const gate=patch=>fs.writeFileSync(path.join(ws.data,'pc-public-status.json'),JSON.stringify({...pin,expires:expiry(270000),
    withdrawn:[],blocked_media:[],...patch}))
  gate({})
  await ws.start()
  const get=async(route,expected=200)=>{
    assert.match(route,/^\/(?!\/)/)
    const r=await fetch(ws.base+route,{redirect:'manual',signal:AbortSignal.timeout(12000)})
    const body=Buffer.from(await r.arrayBuffer())
    const text=body.toString('utf8')
    const robots=r.headers.get('x-robots-tag')
    const entry={route,status:r.status,robots,hash:sha(body)}
    results.push(entry)
    assert.equal(r.status,expected,route+' HTTP '+r.status)
    return {text,robots,body,entry,headers:r.headers}
  }
  await check('legacy',async()=>{
    const old=locs((await get('/sitemap.xml')).text)
    const routes=PUBLIC_HTML.map(p=>p.replace(/index\.html$/,''))
    assert.deepEqual(old.map(u=>u.pathname).sort(),routes.sort())
    for(const url of old){
      const {entry,text}=await get(url.pathname)
      entry.canonical=one(text,/<link rel="canonical" href="([^"]+)"/)
      entry.og=one(text,/<meta property="og:url" content="([^"]+)"/)
      entry.lang=one(text,/<html\b[^>]*?\slang="([^"]+)"/)
      entry.alternates=(text.match(/hreflang=/g)||[]).length
      assert.equal(entry.canonical,url.href)
      assert.equal(entry.og,url.href)
      assert.ok(entry.alternates>=3)
      assert.equal(entry.lang,url.pathname.startsWith('/en/')?'en':url.pathname.startsWith('/ja/')?'ja':'zh-CN')
    }
    emit('legacy-pages',{total:old.length,canonical:old.length,bidirectional:true})
  })
  const map=async()=>{
    const urls=locs((await get('/products-sitemap.xml')).text)
    assert.ok(urls.every(u=>u.origin===ws.base))
    return urls.map(u=>u.pathname+u.search)
  }
  const expected=items=>Object.values(prefixes).flatMap(p=>['/products/',...services.map(flow=>'/services/'+flow+'/'),
    ...items.map(x=>details(x.ref))].map(r=>p+r))
  await check('metadata',async()=>{
    for(const route of expected([primary,other])){
      const {entry,text,robots}=await get(route)
      const lang=route.startsWith('/en/')?'en':route.startsWith('/ja/')?'ja':'zh'
      const variant=route.slice(prefixes[lang].length)
      entry.canonical=one(text,/<link rel="canonical" href="([^"]+)"/)
      entry.og=one(text,/<meta property="og:url" content="([^"]+)"/)
      entry.lang=one(text,/<html lang="([^"]+)"/)
      entry.alternates=Object.fromEntries([...text.matchAll(/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)"/g)].map(x=>[x[1],x[2]]))
      const schema=JSON.parse(one(text,/<script type="application\/ld\+json">([\s\S]*?)<\/script>/))
      entry.schema=schema['@type']
      const url=ws.base+route
      assert.equal(robots,'index, follow')
      for(const value of [entry.canonical,entry.og,schema.url])assert.equal(value,url)
      assert.equal(entry.lang,lang==='zh'?'zh-CN':lang)
      assert.deepEqual(entry.alternates,{'zh-CN':ws.base+variant,en:ws.base+'/en'+variant,ja:ws.base+'/ja'+variant,'x-default':ws.base+variant})
      assert.equal(entry.schema,variant==='/products/'?'CollectionPage':variant.startsWith('/services/')?'WebPage':'Product')
      if(entry.schema==='Product'){
        const target=route.includes(primary.ref)?primary:other
        assert.equal(schema.name,target.translations[lang].title)
        assert.ok(text.includes(target.translations[lang].description))
        assert.equal(schema.offers,undefined)
      }
      assert.doesNotMatch(text,/csrf_token|amount_minor|session_id|customer_id|approval_ref/)
    }
    emit('localized',{routes:expected([primary,other]).length,alternateCount:4,privateFacts:0})
  })
  await check('private',async()=>{
    for(const p of Object.values(prefixes)){
      for(const label of ['account/','account/login/','account/quotes/'+uuid()+'/','account/inquiries/'+uuid()+'/',
        'account/orders/'+uuid()+'/','checkout/','inquiries/new/']){
        const {robots,text}=await get(p+'/'+label)
        assert.equal(robots,'noindex, nofollow')
        assert.match(text,/name="robots" content="noindex,nofollow"/)
      }
    }
    for(const path of ['/robots.txt','/llms.txt','/llms-full.txt']){
      assert.ok((await get(path)).text.includes(ws.base+'/products-sitemap.xml'))
    }
    const index=await map()
    assert.ok(index.every(path=>!/(?:account|checkout|inquiries|orders|payments|quotes|receipt)/.test(path)))
    emit('private-noindex',{pages:21,advertised:0})
  })
  await check('index',async()=>{
    const actual=await map()
    const wanted=expected([primary,other])
    const previous=await get(details(reference.ref))
    emit('index-set',{returned:actual.length,desired:wanted.length,reference:previous.robots,referenceListed:actual.filter(p=>p.includes(reference.ref)).length})
    assert.equal(previous.robots,'noindex, nofollow')
    assert.deepEqual(actual.sort(),wanted.sort())
  })
  await check('alias',async()=>{
    for(const p of Object.values(prefixes)){
      const original=await get(p+details(primary.previous[0]),301)
      assert.equal(original.headers.get('location'),p+details(primary.ref))
      await get(p+details(lapsed.ref),410)
      await get(p+details(hidden.ref),410)
    }
    assert.equal(sha((await get(media)).body),digest)
    gate({blocked_media:[digest]})
    await get(media,404)
    assert.ok(!(await get(details(primary.ref))).text.includes(digest))
    gate({withdrawn:[primary.ref]})
    await get(media,404)
    for(const p of Object.values(prefixes)){
      await get(p+details(primary.ref),410)
      await get(p+details(primary.previous[0]),404)
      const visible=await get(p+'/products/')
      assert.ok(!visible.text.includes(primary.ref))
      assert.ok(visible.text.includes(other.ref))
      await get(p+details(other.ref))
    }
    assert.ok((await map()).every(p=>!p.includes(primary.ref)))
    emit('withdrawal',{initialAlias:301,withdrawn:410,unknownAlias:404,image:404,remaining:other.ref})
  })
  gate({expires:expiry(-5000)})
  await check('stale',async()=>{
    await get('/products-sitemap.xml',503)
    const lost=await get(details(other.ref),503)
    assert.doesNotMatch(lost.text,/BETA/)
    await get(media,404)
    await get('/account/')
  })
  save('public-requests',{source:pin,items:doc.items.map(x=>[x.ref,x.status]),results})
  emit('web-requests',{requests:results.length,failures:errors.length})
})
emit('closed',{stopped:true,clean:true})
if(errors.length)throw errors[0]
