# 本区上架、译文和仓源

[任务回执](./evidence/P04-A.2.md) · [本地商品](./regional-catalog.md) · [伙伴和覆盖](./regional-partners.md) · [接口](./03-API-CONTRACT.md)

## 顺序和持久化

保留原商品维护页。发布入口在现有区域工作台及获授权的顶部区域面板。后台在国内与国际各自的管理进程中读取本地市场、渠道、商品和名册。新增配置缺失时关闭入口，旧商品编辑不会自动生成区域上架。技术资料的展示权限也不会自动授予销售和交付资格。

在核验了进程和数据库的本区部署岗，完成 admin.access、admin.transfers、catalog.versions、catalog.local、market.coverage 和本区的 market.partners.cn 或 market.partners.intl 后，按 region-schema.php 原流程选装 market.listings (000016)。国际共享机型还要先安装并验证 catalog.consumer，核对 PC_CATALOG_MAX_AGE_SECONDS 和完整水位。国际独有机型只在本区映射。各表的字段以迁移和 RegionalModules 双重登记为准。

| 新表 | 约束与用途 |
| --- | --- |
| catalog_localizations | 每映射、批次和语言唯一。市场、语言、状态、映射索引。三条记录关联相同审核回执，逐条核对摘要，替换仅影响本市场 |
| market_supply_sources | 仓源引用、证据引用分别唯一。按市场、映射、能力、状态和 SKU 路径查询。保存经核验的本地仓、SKU、卖方关系及失效时间 |
| site_listings | 市场、渠道、商品、业务唯一。索引含状态、排序与主键。产品编号只建索引，保留旧商品生命周期。新链路实时核对完整映射并拒绝失效商品 |
| market_offers | 上架项、能力、SKU 类型和内部编号、源类型和内部标识联合唯一。按市场、状态、上架项检索，供应项只能有一条库存路径 |
| listing_decisions | 每上架项每次行版本一条决策。保留动作、主体、版本、决策时间、原因和生效时间，并关联区域审计 |

专用后台数据库角色保留本区已有只读权限，对 site_listings 和 market_offers 另需 INSERT、UPDATE，对 listing_decisions 仅 INSERT。证据、译稿和仓源的录入在受控部署岗执行。Web 和管理进程均不接收部署凭据。

## 受控录入

使用 B/bootstrap/region-market-record.php，仅 CLI，B 为 my-bagisto-store。现有部署约束之外设置 PC_MARKET_DESK，含 region、market、issuer、environment。由受控核对渠道独立提供 PC_MARKET_INPUT_SHA256，必须对应本次标准输入的精确字节。一次只给所需开关赋 true。输入限 16 KiB JSON 对象，字段为 region、market、subject、ref、mode、data。subject 关联本区获授权人员，ref 为本次命令的唯一 UUID。重试复用相同凭据和输入，不用原键更改内容。以下材料只引用本区获批记录，不从浏览器上传或回显原件。

| mode 和开关 | 所需动作 | data |
| --- | --- | --- |
| localize · PC_MARKET_LOCALIZE | listing.localize | product_ref 为 P03 审核通过的 public_ref。translations 包含 zh、en、ja，分别有 ref、title、description、seo_title。核对标题、内容批次及商品审批。失效旧批次保留。未核准图片不进入译稿 |
| source · PC_MARKET_SOURCE | offer.source | product_ref、capability_ref、sku_ref、sku_code、source_ref、stock_kind、source_code、seller_ref、evidence_ref、valid_until。卖方取已核准的本区 legal_ref。验证供给资格、店铺、SKU 与仓源。时间用 UTC 整秒 Z |
| stop_source · PC_MARKET_STOP_SOURCE | offer.stop | ref 为仓源引用。撤销后拒绝新的资格验证 |
| stop_locale · PC_MARKET_STOP_LOCALE | listing.stop | ref 为单条译文引用。任一语言缺失均不能继续用这批译文 |

merchant 仅国内有效。必须同店、同卖方、同商品，有效 SKU、仓库和已审核上架的业务扩展一致。warehouse 使用渠道所关联的启用仓、明确的 simple 商品及 vendor_id 为 0 的库存行，存在商家扩展时拒绝按仓库再记一次。service 对应技能、定制或运维的服务能力，须绑定具体能力编号。服务绑定本身不提供库存或交付承诺。

## 后台操作与回退

在 PC_ADMIN_DEPLOYMENT 的 market_policy 中显式启用 listings 的本市场 read、write 和 partners 的本市场 read。caps 按业务限制可用动作，还须同时通过 AD07 的市场和城市开关及专用运行区的功能上限。按 display、consult、quote、order、fulfill 顺序检查，对应 display、inquiry、quote、trade、full。缺一步就在该步停止，并返回 blocked_at。缺卖方组织不能开放下单或履约。这个结果表示最高可申请等级，价格、库存、档期和交付仍须实时核对。

所有 A1 请求都要登录、当前 X-Admin-Scope 和 X-Admin-Market。写入还要原 CSRF 和 Idempotency-Key。按市场逐项检查动作，保留原有区域会话与审计约束。

1. SU05 使用 listing.read 和 listing.create。GET listings?candidates=1 核对三语全文，POST listings 交 product_ref、source、可选 link_ref、flow、channel、translation_refs。共享引用与原始主档 UUID 一致，独有项留空。只建立草稿。
2. SU07 使用 offer.read 和 offer.create。GET offers?listing_ref=…&candidates=1 列出同一映射的候选。POST offers 交 listing_ref、sku_ref、source_ref、capability_ref、stock_kind、mode。候选和已绑定项分别展示，每次读取重新验证。异常只给出受限状态。
3. SU06 使用 listing.publish 或 listing.withdraw。POST listings/{ref}/publish 或 withdraw，传 version、reason 和可选 effective_at。省略取服务端时间。原创建人和绑定人不得批准自己的发布，所有待发布供给必须有效，不能约到授权失效点。状态迁移、版本、决策、审计和幂等回执同时提交。
4. 局部回滚先把对应市场 listings.write 关闭，保留 read、listing.withdraw、撤销仓源及译稿。用最新版本办理立即下架，核对供应项同步撤回、旧商品和旧订单不变。不得清空历史记录。重开需重走草稿、绑定、审核，不自动恢复失效授权。临时完全关闭新入口时撤销区域开关，旧后台仍走原有路径。
