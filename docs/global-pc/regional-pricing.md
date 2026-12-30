# 区域价目和标准单价

[上架前置](./regional-listings.md) · [本卡证据](./evidence/P04-B.1.md) · [金额与接口](./03-API-CONTRACT.md)

## 部署与权限

在本地已验证的隔离区域内操作。国内不安装价格审批模块。国际在 market.listings 和 market.partners.intl 已经验证后，通过现有部署岗的 region-schema.php 添加 market.prices（000017）。保持 admin、deploy、只读 Web 各自独立的本区数据库身份。模块缺失不提供国际成交价格。

- offer_price_reviews 保存本地市场、供应项、仓源、上架批次、制单主体、规范化全文和摘要、状态及时间。ref 唯一，按市场、供应项、状态和主键检索。仅允许同一上架批次及供应项有一条待核记录。
- offer_prices 保存批准版本、单位、币种与精度、金额、押金、税费和运装口径、有效期、条款、审核和状态，关联 offer、review、source 和本区审核人。ref、review_id 分别唯一，offer_id、tier、version 联合唯一。时段索引按供应项、级别、状态、有效起止检索。
- 国际专用后台需对 offer_price_reviews 有 UPDATE 权限，对 offer_prices 有 INSERT 权限。撤销使用独立部署岗，后台不能覆盖历史价目。国内专岗不增加任何价目表写入。
- 按 F10 核对条款，并分别在管理端 PC_ADMIN_DEPLOYMENT 的 market_policy.prices、本区受控录入及 Web 的 PC_PRICE_MARKETS 提供同一批准清单。键为本区域市场代码，值含 read、write、currency、exponent、terms_ref。国内只读，另有 all_inclusive。每个市场和权限显式启用，未知市场不取其他条款。核对部署允许的币种和精度、本市场及渠道实际币种。条款不一致即不取原价格。每次改条款同时更新引用。
- 除现有市场、上架与供给权限，SU07 单价需要 pricing.read。SU08 还需 pricing.write、价格写开关和国际审批模块。旧 all 角色没有自动授权。提交人无权确认自己的材料。

## 国内原价

按已核准仓源中的唯一 SKU 调用 MerchantLineTerms，沿用日数边界、阶梯价和押金规则。新增供给只接受已确认租用口径，不能以非零售价补缺失日租。兼容原商家扩展的 rent 和 rental。原商品仓仅对匹配渠道的明确 simple 单件出售核对 Bagisto 最低价或商品原价。无法确认原单位、本区渠道或精度时不作成交承诺。

只有 F10 已明确原价包含所需税费、运费与安装费，且旧引擎无额外收费时才可按市场启用 all_inclusive。其余有金额的仅作参考，缺价按询价。议价不进入公开价格，P08 提交时再走原登录客户和同一批准记录验证。原 PC 扩展关闭不影响已有手机订单与原后台。

## 国际制单和审批

1. 通过现有 region-market-record.php 在本区部署岗登记。沿用 PC_MARKET_DESK、独立核准的原始输入 PC_MARKET_INPUT_SHA256、一次性业务 ref、受控 subject 和本区身份。仅在制单时启用 PC_MARKET_PREPARE_PRICE，需 pricing.prepare。mode 为 prepare_price，data 包含 offer_ref 和 document。挂到当前市场已有的待上架或已生效供应项。原始资料只在批准的渠道保管。
2. document 是拟议 SU08 正文。version 是当前 tier 最近版本，首次为 0，撤回后继续递增。price.price_version 必须是下一版本。tier 为核准分层代码，公开标准层只选 standard。terms_ref 指向本市场条款，approval_ref 唯一标识本次待审材料。valid_from 和 valid_to 采用 UTC 整秒，左闭右开，valid_until 与结束时间一致。审核必须发生在结束前。单一上架批次的同一层不接受重叠有效期。
3. 在本区后台顶栏上架面板，另一名获授权人员对照市场、仓源、条款、期间、单价与运装费。GET A1/offers 对有权人员显示本区标准价及其可审核的待审资料。POST A1/offers/{ref}/prices 使用原审批正文、CSRF、Idempotency-Key、X-Admin-Market、X-Admin-Scope。写入时锁定本地供应项，核验原文摘要、适用版本与在架条件。同键同意图返回原回执，换键重复审核不会再生成一条价目。改变申请内容后必须重核。下架再建草稿会变更绑定批次，原审批不可沿用。

## 金额和回退

price 采用 03 中的 Price。当前受控审批表单各键都须明确提供，未知项填 null。租赁为 unit_day，购买、配件、技能为 unit，定制与运维为 project。价格性质是 inquiry、reference 或 transaction。inquiry 未知金额与押金必须为 null。reference 不可结算。transaction 要求单价为正，押金、运费、安装费都要有明确的同币种 Money。明确免收才能填 0。免税 tax_mode 为 exempt 且 tax_bps 为 0。含税 included 不重复加税。另税 excluded 按货款和税率基点另算，四舍五入 half_up 或向下取整 down 必须已核准。unknown 不转成交。

price.scope 包含 tax_bps、rounding、freight 和 installation。当前实现只支持按单行一次收取的已含相关税运装费用。运装、押金、日数及报价范围不同的项目需独立核准，不能直接套用。Money 的 amount_minor 只接收规范十进制非负整数字符串。不隐式换算币种。整数乘加溢出即拒绝。单行金额计算使用按单位数计的另付押金。日租按天数乘台数，其他单位不得传多个日数。整项目一次一件。当前试算只接受无折扣的已验证单行标准价，不自动产生订单或支付。

出现问题时先关闭目标市场的制单与审核 write。如须立即阻止新取价，一并关闭 read 并复查返回询价。以原市场和主体授权、独立核准的输入摘要、PC_MARKET_STOP_PRICE 和 pricing.stop 执行 mode 为 stop_price 的命令。data 仅含 approval_ref。允许撤销待审和已批准版本，即便已移除该市场的 PC_PRICE_MARKETS 条款。不得重启旧版本、回填 0、删除审批记录或覆盖既有订单。重新开放前应复验受影响市场、同商品的另一市场、旧单与授权。未确认 F10、F11 及真实收款条件之前正式报价和交易保持关闭。
