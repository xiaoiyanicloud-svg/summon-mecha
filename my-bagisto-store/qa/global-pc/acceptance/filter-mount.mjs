import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import http from 'node:http'
import {once} from 'node:events'
import {qa,source,emit,save,sha,out} from './run.mjs'
const {browserSession}=await qa('browser')
const dir=path.join(source,'packages/Webkul/Admin/src/Resources/views/regional')
const blade=name=>fs.readFileSync(path.join(dir,name+'.blade.php'),'utf8')
const scope=blade('scope'),desk=blade('marketdesk')
const pageScript=s=>s.match(/<script>([\s\S]*?)<\/script>/)[1]
const bar=pageScript(scope).replaceAll('@json($tableKey)','"local-test"').replaceAll('@json($scope)','"qa"')
  .replace(/@json\(route\('[^']+'\)\)/g,'"/contexts"').replace(/@json\(trans\('[^']+'\)\)/g,'"QA"')
const fields=desk.match(/<form (data-[\w-]*filter)><\/form>/)?.[1]
assert.ok(fields)
const controls=pageScript(desk).replace('@json($panel)',JSON.stringify({identity:'qa-work',endpoint:'/payments',
    columns:['status'],filters:['ref','status'],forms:[],inline:true}))
  .replace("@json(trans('admin::regional'))",'{"query":"Query","pc_no_results":"Empty"}')
  .replace('@json($scope)','"qa"').replace('@json($market)','"test-a"').replace('@json(csrf_token())','"synthetic"')
assert.ok(!(bar+controls).includes('@json'))
const server=http.createServer((req,res)=>{
  if(req.method!=='GET'||req.socket.remoteAddress!=='127.0.0.1'||req.headers.host!=='127.0.0.1:'+server.address().port){
    res.writeHead(403);res.end();return
  }
  res.setHeader('Cache-Control','no-store')
  if(req.url.startsWith('/payments')||req.url==='/contexts'){
    res.setHeader('Content-Type','application/json')
    res.setHeader('X-Admin-Scope','qa')
    return res.end(JSON.stringify({meta:{market:'test-a'},data:{items:[]}}))
  }
  if(!/^\/(current|isolated|single)$/.test(req.url)){res.writeHead(404);res.end();return}
  const table='<form data-filter><select name="enabled"><option value="all">All</option><option value="on">On</option></select></form>'+
    '<div data-setting="off">Off</div><div data-empty hidden>Empty</div>'
  const widget='<div id="qa-work" data-business-work><button data-open>Payments</button><dialog>'+
    '<button data-close>Close</button><form '+fields+'></form><div data-status></div><div data-list></div>'+
    '<div data-forms></div><button data-more>More</button><div data-detail></div></dialog></div>'
  const remount='<script>window.addEventListener("load",()=>{const app=document.querySelector("[data-workspace]"); app.replaceWith(app.cloneNode(true))})</script>'
  const html='<div data-workspace><div data-current><button data-theme><i></i>Theme</button><form data-logout></form>'+
    (req.url==='/single'?'':widget)+table+'</div><div data-stale hidden></div></div>'+
    (req.url==='/single'?'':'<script>'+controls+'</script>')+'<script>'+bar+'</script>'+remount
  res.setHeader('Content-Type','text/html; charset=utf-8')
  res.end(req.url==='/isolated'&&fields==='data-filter'?html.replace(widget,widget.replace('data-filter','data-desk-filter'))
    .replace("find('[data-filter]')","find('[data-desk-filter]')")
    .replace('(() => {','window.addEventListener("load", () => setTimeout(() => {')
    .replace('})();','}, 0), { once: true });'):html)
})
server.listen(0,'127.0.0.1')
await once(server,'listening')
const origin='http://127.0.0.1:'+server.address().port
const results=[]
try{
  const stats=await browserSession({allowed:[origin],width:1440,height:960},async page=>{
    for(const name of ['single','current','isolated']){
      const errors=[]
      const remember=error=>errors.push({type:error.name,summary:error.message.slice(0,132)})
      page.on('pageerror',remember)
      await page.goto(origin+'/'+name,{waitUntil:'networkidle'})
      await page.locator('[data-ready="1"]').waitFor()
      const info=await page.evaluate(()=>{
        const first=document.querySelector('[data-current] [data-filter]')
        document.querySelector('[data-theme]').click()
        document.querySelector('[data-open]')?.click()
        return {dialog:!!document.querySelector('dialog')?.open,businessSelected:!!first.closest('[data-business-work]'),enabled:!!first.elements.enabled,
          theme:document.documentElement.classList.contains('dark')}
      })
      await page.evaluate(()=>sessionStorage.clear())
      page.off('pageerror',remember)
      results.push({name,errors,...info})
    }
  })
  save('form-collision',{results,stats,scope:sha(scope),marketdesk:sha(desk)})
  for(const r of results)emit('selection',r)
  assert.equal(results[0].theme,true)
  assert.equal(results[2].theme,true)
  assert.equal(results[2].dialog,true)
  if(fields==='data-filter'){
    assert.equal(results[1].dialog,false)
    assert.equal(results[1].businessSelected,true)
    assert.equal(results[1].theme,false)
    assert.equal(results[1].errors.length,1)
    assert.match(results[1].errors[0].summary,/undefined|value/)
  }else assert.ok(results[1].dialog&&results.every(r=>!r.businessSelected&&r.enabled&&r.theme&&!r.errors.length))
}finally{
  server.closeAllConnections()
  await new Promise(ok=>server.close(ok))
}
