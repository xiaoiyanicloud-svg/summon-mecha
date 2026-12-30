import assert from 'node:assert/strict'
import {spawnSync} from 'node:child_process'
import {fileURLToPath} from 'node:url'

// 用另一种整数实现核对 PHP 单行计价。只加载四个纯类，不启动框架。
const source=String.raw`
$root='../../packages/Webkul/Shop/src/Services/';
foreach (['Region/RegionalFailure','Catalog/MasterPayload','Market/PartnerRules','Market/PricingTerms'] as $class) {
    require_once $root.$class.'.php';
}
while (($line = fgets(STDIN)) !== false) {
    [$price,$count,$days] = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
    try {
        echo json_encode(\Webkul\Shop\Services\Market\PricingTerms::totals($price,$count,$days), JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (\Webkul\Shop\Services\Region\RegionalFailure $error) {
        echo json_encode($error->reason).PHP_EOL;
    }
}
`
const max=9223372036854775807n
const inputs=[],expect=[]
for(const [currency,exponent] of [['JPY',0],['USD',2]]) {
  const money=n=>({currency,exponent,amount_minor:String(n)})
  for (const minor of [1n,5n,10n,99n,9999n,10000n,12500n,9007199254740993n,max/20n,max-1n]) {
    for (const [units,days] of [[1,1],[2,3],[7,19]]) {
      for (const [mode,rate] of [['included',815],['exempt',0],['excluded',1],['excluded',500],['excluded',775],['excluded',10000]]) {
        for (const rounding of ['down','half_up']) {
          const price={kind:'transaction',unit:'unit_day',money:money(minor),tax_mode:mode,deposit:money(700),
            scope:{tax_bps:rate,rounding,freight:money(60),installation:money(40)}}
          inputs.push(JSON.stringify([price,units,days]))
          const goods=minor*BigInt(units)*BigInt(days)
          const tax=mode==='excluded'?(goods*BigInt(rate)+(rounding==='down'?0n:5000n))/10000n:0n
          const due=goods+tax+100n,deposit=700n*BigInt(units)
          expect.push(due+deposit>max?'AMOUNT_OUT_OF_RANGE':{currency,exponent,goods_minor:String(goods),
            discount_minor:'0',tax_extra_minor:String(tax),delivery_minor:'60',service_minor:'40',
            order_due_minor:String(due),deposit_separate_minor:String(deposit),funds_required_minor:String(due+deposit)})
        }
      }
    }
  }
}
const result=spawnSync('php',['-n','-r',source],{input:inputs.join('\n')+'\n',encoding:'utf8',
  cwd:fileURLToPath(new URL('.',import.meta.url)),timeout:30000})
assert.equal(result.status,0,result.stderr)
const got=result.stdout.trim().split(/\r?\n/).map(line=>JSON.parse(line))
assert.equal(got.length,expect.length)
for(let i=0;i<got.length;i++)assert.deepEqual(got[i],expect[i],'vector '+i)
const overflow=got.filter(v=>v==='AMOUNT_OUT_OF_RANGE').length
console.log(JSON.stringify({vectors:got.length,accepted:got.length-overflow,overflow,mismatches:0}))
