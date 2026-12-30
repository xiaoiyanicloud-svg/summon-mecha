# 国际金额与既有国内代码边界

基准为 P08-C.2 本地提交 `7168cb0b68bc0039e2900b52594a705b36bcbf63`，下表文件相对 `my-bagisto-store/packages/Webkul/`。本轮核对 Core 渠道、Shop 国内交易、商家、支付、场景、技能与 Admin 报表中的币种字面量、分字段、百倍换算、两位舍入、默认渠道、原报表合计等。列出的 307 个源码匹配位置包含百分比等非金额命中，不能当作实际缺陷数或运行验证。

| 位置 | 行 | 对应处理 |
| --- | --- | --- |
| `Core/src/Core.php` | 133、167、169、177、203、205、213、229、246、356、376、378、388、557、572、642 | 默认渠道或本位币，不参与国际金额推断 |
| `Shop/src/Services/Merchant/MerchantLineTerms.php` | 35、36、46、47 | 分字段、百倍换算或两位舍入，仅原路径保留 |
| `Shop/src/Services/Merchant/MerchantTenantService.php` | 513、514、515、549、550、551、552、553、554、574、575、576、577、578、579、595、596、664、665、666、668、669、761、762、763、784、785、786、802、808、824、828、829、866、903、904、906、907、909、910、926、927、929、941、1024、1025、1026、1046、1047、1048、1120、1142、1146、1147、1709、1710、1711、1712、1713、1714、1749、1750、1969、1970、1971、1972、1973、1981、1982、1992、2026、2074、2075、2142、2143、2374、2375、2376、2479、2480、2502、2503、2504、2505、2506、2507、2508、2509、2510、2511、2512、2513、2581、2582、2583、2584、2585、2651、2652、2698、2709、2710、2712、2713、2715、2722、2814、2845、2846、2847、2848、2849、2850、2851、2852、2853、2854、2855、2861、2862、2863、2864、2865、2866、2867、2912、2913、2921、2922、2923、2926、2934、2935、2936、2937、2938、2963、3027、3028、3074、3091、3163、3174、3177、3185、3186、3190、3202、3208、3214、3284、3326、3327、3329、3331、3342 | 分字段、百倍换算或两位舍入，仅原路径保留 |
| `Shop/src/Services/Merchant/MerchantTenantService.php` | 716 | 默认渠道或币种，国际必须显式绑定 |
| `Shop/src/Services/Merchant/MerchantTenantService.php` | 2440、2441 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Services/Merchant/OrderFunds.php` | 32、38、49、58、63、73、82、91、119、147、169、178、196、198、201、205、208、209、216、225、243、245、247、256、257、258、259、260、269、270、271、272、273、287、288、291 | 分字段、百倍换算或两位舍入，仅原路径保留 |
| `Shop/src/Services/Merchant/OrderFunds.php` | 80、165、166 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Services/Payment/WechatGateway.php` | 83、226、246、247 | 分字段、百倍换算或两位舍入，仅原路径保留 |
| `Shop/src/Services/Payment/WechatGateway.php` | 99、258 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Services/Scenes/SceneAiDraftService.php` | 99 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Services/Scenes/SceneFinancialMetrics.php` | 21 | 原场景两位金额或分字段，只能走已适配报价 |
| `Shop/src/Services/Scenes/SceneOrderWriter.php` | 23、34 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Services/Scenes/SceneOrderWriter.php` | 70、114 | 原场景两位金额或分字段，只能走已适配报价 |
| `Shop/src/Services/Scenes/SceneProposalService.php` | 77 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Services/Scenes/SceneSupplyService.php` | 20 | 固定 CNY，只适用于国内原服务 |
| `Shop/src/Services/Scenes/SceneSupplyService.php` | 54、56、57 | 载荷、路线和人数的上限，不是金额 |
| `Shop/src/Services/SkillDelivery/AfterSaleService.php` | 158、385 | 原技能货币逻辑，未适配成交保持关闭 |
| `Shop/src/Services/SkillDelivery/SkillDeliveryCompensator.php` | 352 | 原技能货币逻辑，未适配成交保持关闭 |
| `Shop/src/Services/SkillDelivery/SkillMarketService.php` | 43 | 默认渠道或币种，国际必须显式绑定 |
| `Shop/src/Http/Controllers/API/TobOrderController.php` | 70、71、72、73、512、513、515、516、520、527、530、531、588、604、614、705、721、722、723、750、751、803、804、805、852、882、1017、1018、1019、1020、1021、1022、1023、1050 | 分字段、百倍换算或两位舍入，仅原路径保留 |
| `Shop/src/Http/Controllers/API/TobOrderController.php` | 316、317 | 默认渠道或币种，国际必须显式绑定 |
| `Shop/src/Http/Controllers/API/TobOrderController.php` | 602、617、897、900 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Http/Controllers/API/PaymentController.php` | 150 | 固定币种、默认地址或人民币展示，仅原域 |
| `Shop/src/Http/Controllers/API/PaymentController.php` | 167、182、196 | 分字段、百倍换算或两位舍入，仅原路径保留 |
| `Admin/src/Helpers/Reporting/AbstractReporting.php` | 174 | 百分比，保留原公式 |
| `Admin/src/Helpers/Reporting/Cart.php` | 138 | 百分比，保留原公式 |
| `Admin/src/Helpers/Reporting/Cart.php` | 154 | 默认报表按原币汇总，国际另分市场、币种和精度 |
| `Admin/src/Helpers/Reporting/Customer.php` | 131 | 默认报表按原币汇总，国际另分市场、币种和精度 |
| `Admin/src/Helpers/Reporting/Product.php` | 82、176、195、199、231、235 | 默认报表按原币汇总，国际另分市场、币种和精度 |
| `Admin/src/Helpers/Reporting/Sale.php` | 175、190、228、259、297、328、366、397、435、454、489、527、542、564 | 默认报表按原币汇总，国际另分市场、币种和精度 |

## 接入规则

- 地区、渠道、币种与精度均取本区目录、独立部署字典和获批价格政策。F01、F10、F11 未核准项不开放。禁止套用默认域名、渠道、原 CNY 地址或隐含汇率。
- 计价以十进制小单位字符串进入。本区价目可能有 0–6 位小数，复用 DECIMAL(12,4) 原订单存储时只允许 0–4 位且整数部分最多 8 位。旧引擎未适配的币种只能询价。禁止先转 float 或用旧 _cents 字段代存国际金额。
- 逐行用 PricingTerms 计算，税价内含或免税不重复收税。另计税只允许已批准的 half_up 或 down，以万分比计税。运费、安装费、押金分别核算。LocalMoney 在组合时复核每行应付、总资金和所有上限，部分退款按件顺序分配余数。未批准的精度、舍入、单价及对账口径不得借其他市场兜底。
- 原仓储可在当地订单上使用时明确填写三个币种、渠道与地址。商户账单、场景报价、技能退款、支付通知和报表中仅适用国内的路径继续隔离。国际结算以原确认收款与各退款分项为准，未适配的技能与项目成交维持关闭。
- 合成边界用例保存在 `qa/global-pc/local-money-cases.php`，覆盖 0、2、4 位精度、原订单上限、额外小数、溢出、混币种、余数分配。仅供负责人确认后的独立环境使用。
