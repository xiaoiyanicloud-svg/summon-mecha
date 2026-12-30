import assert from 'node:assert/strict'
import {execFileSync} from 'node:child_process'
import {createHash} from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import {fileURLToPath} from 'node:url'
import {browserSession} from './browser.mjs'
import {cleanEnv} from './lab.mjs'

// 单独运行工作台真实的价目渲染函数。这里不启动应用，不加载 .env，也不访问网络。
const root=fileURLToPath(new URL('../../packages/Webkul/Admin/src/Resources/',import.meta.url))
const blade=fs.readFileSync(path.join(root,'views/regional/listings.blade.php'),'utf8')
const extract=(start,end)=>{
  const i=blade.indexOf(start),j=blade.indexOf(end,i)
  assert.ok(i>=0 && j>i)
  return blade.slice(i,j)
}
const render=extract('const add=','const tell=')+extract('function amount(','function reviewPrice(')
const report={blade:createHash('sha256').update(blade).digest('hex'),locales:{}}
const result=await browserSession({allowed:[],width:1024,height:720},async page=>{
  for(const lang of ['zh_CN','en','ja']){
    const file=path.join(root,'lang',lang,'regional.php')
    const t=JSON.parse(execFileSync('php',['-n','-r','echo json_encode(require $argv[1],JSON_THROW_ON_ERROR);',file],
      {env:cleanEnv(),encoding:'utf8',windowsHide:true}))
    await page.addScriptTag({content:'{const t='+JSON.stringify(t)+';'+render+';window.qaPrice=showRate;}'})
    const labels=await page.evaluate(()=>{
      const card=document.createElement('article')
      document.body.replaceChildren(card)
      const items=[]
      for(const pending of [true,false])for(const kind of ['transaction','reference','inquiry']){
        const line=window.qaPrice(card,{kind,unit:'unit_day',money:kind==='inquiry'?null:
          {amount_minor:'12345',exponent:2,currency:'USD'},price_version:1},pending)
        items.push({title:line.querySelector('b').textContent,amount:line.innerText.includes('USD 123.45')})
      }
      return items
    })
    assert.deepEqual(labels.map(x=>x.amount),[true,true,false,true,true,false])
    assert.deepEqual(labels.map(x=>x.title),[t.rate_pending,t.rate_pending+' · '+t.rate_reference,t.rate_pending+' · '+t.rate_inquiry,
      t.rate_live+' · '+t.rate_transaction,t.rate_live+' · '+t.rate_reference,t.rate_live+' · '+t.rate_inquiry])
    assert.ok(!labels[0].title.includes(t.rate_transaction))
    report.locales[lang]=labels
  }
})
assert.deepEqual(result.errors,[])
assert.equal(result.blocked,0)
console.log(JSON.stringify(report))
