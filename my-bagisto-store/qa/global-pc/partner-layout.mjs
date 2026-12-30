import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {spawnSync} from 'node:child_process'
import {browserSession} from './browser.mjs'
import {cleanEnv,here} from './lab.mjs'

// 附加排版检查只使用本卡的 Blade 搜索表单、样式和翻译。完整后台交互由 partners.mjs 验证。
const admin=path.resolve(here,'../../packages/Webkul/Admin/src/Resources')
const blade=fs.readFileSync(path.join(admin,'views/regional/partners.blade.php'),'utf8')
const style=fs.readFileSync(path.join(admin,'views/regional/review-panel-style.blade.php'),'utf8').match(/<style>[\s\S]*?<\/style>/)[0]
const form=blade.match(/<form data-partner-find>[\s\S]*?<\/form>/)[0]
const results=[]
const metrics=await browserSession({allowed:[],width:1024,height:900},async page=>{
  for (const language of ['zh_CN','en','ja']) {
    const proc=spawnSync('php',['-n','-r','echo json_encode(require $argv[1]);',path.join(admin,'lang',language,'regional.php')],
      {env:cleanEnv(),encoding:'utf8',timeout:10000})
    assert.equal(proc.status,0)
    const t=JSON.parse(proc.stdout)
    const html=form.replace(/@lang\('admin::regional\.(\w+)'\)/g,(_,key)=>t[key])
    assert.ok(!/undefined|@lang/.test(html))
    await page.setContent('<style>*{box-sizing:border-box;font:inherit}body{font-family:Arial,sans-serif}</style>'+style+
      '<dialog open class="sm-partners"><div class="pd-columns"><div class="pd-directory">'+html+'</div></div></dialog>')
    for (const width of [1440,1024]) {
      await page.setViewportSize({width,height:900})
      const layout=await page.locator('input[type=search]').evaluate(input=>{
        const style=getComputedStyle(input)
        const canvas=document.createElement('canvas').getContext('2d')
        canvas.font=style.fontSize+' '+style.fontFamily
        return {text:input.placeholder,required:Math.ceil(canvas.measureText(input.placeholder).width),
          available:input.clientWidth-parseFloat(style.paddingLeft)-parseFloat(style.paddingRight)-18}
      })
      assert.ok(layout.required<=layout.available,JSON.stringify(layout))
      results.push({language,width,...layout})
    }
  }
})
assert.equal(metrics.blocked,0)
assert.deepEqual(metrics.errors,[])
console.log(JSON.stringify({browser:metrics.browser,results}))
