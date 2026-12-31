import assert from 'node:assert/strict'
import fs from 'node:fs'
import {createHash} from 'node:crypto'
import path from 'node:path'
import {fileURLToPath} from 'node:url'

const r=path.dirname(fileURLToPath(import.meta.url))
const id=process.argv[2]
assert.match(id,/^[a-z0-9_-]+$/)
const root=path.join(r,'review-'+id)
const sha=buf=>createHash('sha256').update(buf).digest('hex')
const read=f=>fs.readFileSync(f,'utf8').replaceAll('\r','')
const report=JSON.parse(read(path.join(r,'session-'+id+'.json')))
const rec=JSON.parse(read(path.join(root,'runs.json')))
const ids=new Set(rec.map(i=>i.id))
assert.equal(rec.length,ids.size)
assert.equal(report.rows.length,90)
assert.equal(report.priority.length,10)
assert.equal(new Set(report.rows.map(i=>i.id)).size,90)
const extra=path.join(r,'recheck-'+id+'.json')
const recheck=fs.existsSync(extra)?JSON.parse(read(extra)):{}
const table=['| 场景 | 首轮 | 证据 | 说明 |','| --- | --- | --- | --- |']
const second=['| 复抽场景 | 本轮 | 证据 | 新样本与核对结果 |','| --- | --- | --- | --- |']
const md=v=>v.replaceAll('|','｜').replace(/[\n\r]+/g,' ')
const link=k=>{assert.ok(ids.has(k),k);return '['+k+'](./'+k+'.json)'}
for(const row of report.rows){
  if(row.result==='通过')assert.ok(row.runs.length)
  table.push('| '+row.id+' | '+row.result+' | '+row.runs.map(link).join(' ')+' | '+md(row.remarks)+' |')
  if(report.priority.includes(row.id)){
    const [status,rounds,note]=recheck[row.id]||['未执行','','待独立复抽']
    second.push('| '+row.id+' | '+status+' | '+rounds.split(' ').filter(Boolean).map(link).join(' ')+' | '+md(note)+' |')
  }
}
const description=['# 双区 PC 本机隔离验收','',
'记录时间为 '+report.asOf+'。当前本机首轮共 90 项，'+Object.entries(report.progress).map(([k,n])=>k+' '+n+' 项').join('，')+'。生产仍阻塞。分项指本机合成资料、隔离 HTTP 和浏览器可验证的范围。缺少完整复验的场景在表内保留为未执行，已测子项单独列明。历史验收不并入本轮，真机、真实渠道和生产流量单列。','',
'本轮从核心 '+report.baseline+' 和官网 d02889fced7c7724980737641516811db97a26db 接手。记录时核心候选 '+report.core+'，官网候选 '+report.site+'。开发分支均为 feature/global-pc-dual-region。','',
'下一步为 '+report.next,'',
'参阅 [执行清单和退出码](./runs.json)、[本机明细](./board.json)、[变更与故障](./notes.md) 。每个编号对应独立回执。非零退出保留原失败，仅将有单独断言、明确结束标记和可追溯数据的子项作为该子项的证据。回执中的开始版本和副本摘要优先于归档提交号。','',
'## 十项独立复抽','',...second,'','## 逐项记录','',...table,'',
'## 复现边界','',
'命令中的 $b 指核心 my-bagisto-store，$w 指官网，$r 为工作区之外的独立验收临时目录，$dest 为该轮全新空目录。仅限通过 00 和 P00-C 全部安全检查的专用临时实例。专岗使用 stage.mjs 生成的隔离脚本，保留上游 guard.php 和 child.mjs。运行前校验构建和角色，绝不沿用原经营配置。','',
'本目录只保存脱敏观察、命令、退出码和原始证据摘要。完整临时目录中的用户态材料、环境、日志、数据库、模拟凭据和会话均不入库。文件摘要针对该轮实际产物，运行时动态生成的编号与时间戳不会在下一轮重复。',''].join('\n')
for(const [name,val] of [['README.md',description],['board.json',JSON.stringify(report,null,2)+'\n'],['notes.md',read(path.join(r,'scope-notes.md')).trimEnd()+'\n']])
  fs.writeFileSync(path.join(root,name),val,{flag:'wx'})
const index={}
for(const name of fs.readdirSync(root).sort()){
  assert.match(name,/^[a-zA-Z0-9_.-]+\.(?:md|json)$/)
  const buf=fs.readFileSync(path.join(root,name))
  const content=buf.toString('utf8')
  assert.doesNotMatch(content,/(?:[A-Z]:[\\/]Users|-----BEGIN .*PRIVATE KEY|[\w.+-]+@[\w.-]+\.\w{2,}|Bearer\s+[a-z0-9._-]{15,}|[?&](?:code|token|sig|ticket|secret|password)=[a-z0-9_.-]{6,})/i)
  if(name.endsWith('.json'))JSON.parse(content)
  index[name]=sha(buf)
}
const raw=JSON.stringify(index,null,2)+'\n'
fs.writeFileSync(path.join(r,'package-'+id+'.json'),raw,{flag:'wx'})
console.log(JSON.stringify({runs:rec.length,files:Object.keys(index).length,sha:sha(raw)}))
