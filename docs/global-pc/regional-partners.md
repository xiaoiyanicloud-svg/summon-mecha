# 区域伙伴和覆盖审核

[P04-A.1](./evidence/P04-A.1.md) · [接口](./03-API-CONTRACT.md) · [上游映射](./regional-catalog.md) · [进度](./06-ACCEPTANCE-PROGRESS.md)

## 本区登记

国内保留合作申请、邀请码、入驻、实名和签约原链路。旧申请的 approved 不授予新供给权。国内运营人员登记已知的本地店铺时，要核对本区生效卖方、活跃店铺、活跃商家主体、实名已通过和已有签约时间。业务范围按原店铺的 sale_robot、rental_robot、accessory 判定。其他业务缺少明确的国内店铺授权映射时拒绝。国际使用自己的签约主体，不能向国内申请表补造手机或商家。真实城市、伙伴、模型范围、资源分别待 F01、F07、F08，价格和财务条件待 F10、F11。

依次验证本区身份、基础表、admin.access、admin.transfers，再由独立 deploy 进程按原有 region-schema.php 流程添加模块。每个进程只绑定本区实例。安装顺序如下。

| 模块 | 迁移尾号 | 表和约束 |
| --- | --- | --- |
| market.coverage | 000013 | partner_evidence 按市场、主体、类型、有效期读取，加密保存核准原件。partner_decisions 以伙伴和版本唯一，操作证据按市场、动作去重。partner_capabilities 以市场、伙伴类型及本地 ID、服务地、业务、机型、方式唯一，外键关联本区服务地、证据和审核人。partner_obligations 为待履约编号和复核事件，按市场、主体、复核时间查询 |
| market.partners.cn | 000014 | 仅 CN 的 merchant_partner_links 关联 merchant_shops。店铺、签约主体、伙伴编号均在市场内唯一。保存审批时的卖方、主体绑定，复核时拒绝错位 |
| market.partners.intl | 000015 | 仅 INTL 的 regional_partners。主体、伙伴编号在市场内各自唯一，按市场、状态和到期时间检索。本期不绑定国内店铺 |

两个名册互斥。检查计划和实际迁移都限制运行区。仅部署进程可登记依据和已有待履约编号。专用后台只在本区名册、partner_capabilities 上新增或更新，partner_decisions 只追加，partner_obligations 只标注复核，另用原管理员审计及幂等表权限。不能给后台 partner_evidence 写权限。运行端判断仅读取本区，目录、订单、支付和设备表无新增写入。使用区域独立应用密钥，保留历史解密能力。

## 外部核验与凭据入账

沿用区域 deploy 程序和外置运行配置。只对本次已获批的原件设置 PC_PARTNER_INPUT_SHA256，校验标准输入的原始字节，含可能存在的换行，最大 16384 字节。PC_PARTNER_DESK 是受控 JSON，含 region、environment、issuer、market。运行 `php bootstrap/region-partner-record.php`，通过本区标准输入传递单条 JSON。禁止把联系方式、原件、令牌或密钥放入命令行、Git 或浏览器存储。摘要只校验输入完整性，审批材料来源和可信的部署人员由运营方另管。测试只用合成编号。

共有字段为 mode、region、market、subject、ref、legal_ref。subject 是本区已授权管理员关联主体。ref 为独立证据或既有待履约合同的外部编号，legal_ref 为签约主体编号。均使用小写 UUID v4，不能使用本地自增 ID。按 mode 单独设对应进程开关为字符串 true。未开放时拒绝。

| mode | 开关和权限 | 附加输入 |
| --- | --- | --- |
| record | PC_PARTNER_RECORD 与 partner.record | kind、valid_until、claims。时间为 UTC 整秒 ISO 8601，以 Z 结尾。不接受过期材料。再次登记要求摘要相同，撤销后不得重放恢复 |
| revoke | PC_PARTNER_REVOKE 与 partner.revoke | 按本市场、签约主体和原凭据 ref 撤销。关联生效依据被撤销时标记已有履约复核。重复操作不重复标记 |
| obligation | PC_PARTNER_OBLIGATION 与 partner.obligation | 登记已确认的存量待履约编号，必须有本市场已核准过的伙伴。重复登记只返回原编号。已暂停、已过期或当前凭据被撤销时补录直接进入复核 |

- application 的 claims 由 type、display_name、contact_ref、shop_code 组成。国内 type 为 merchant 且必须有本地店铺编码。国际 type 为 provider，shop_code 为 null。一个主体同时存在多个有效申请时拒绝自动选择。
- agreement 的 claims 包含不同的 application_ref、contract_ref、verification_ref，分别关联申请、合同和核验材料。凭据有效期取申请和协议两者的较早值。
- capacity 的 claims 包含 agreement_ref，以及 SU04 的 area_ref、flow、mode、scope_key、limits、valid_from、valid_to。scope_key 为机型外部 UUID。limits 包含正整数 max_units、非空人员编号数组 staff_refs 和备件编号数组 parts_refs。编号需逐项核实，备件无要求时显式传空数组。引用本市场已发布且城市明确的服务地。方式与服务地匹配，取 onsite、remote 或 shipping。核准不开放任何远程设备操作。

## 管理端和供给端

在 PC_ADMIN_DEPLOYMENT 的 market_policy.partners 下按已授权市场代码分别配置布尔 read、register，默认均关闭。保留原区域、环境、主机、权限与会话复核。只有获授 partner.read 且登记路由齐备的岗位在顶栏看到入口。操作另需 partner.create、partner.review 或 partner.capability。A1 为原后台前缀下的 regional/v1。全部请求带 X-Admin-Market 和 X-Admin-Scope。写入采用同源 JSON、X-CSRF-TOKEN 和 Idempotency-Key，丢失响应时先按原键、原内容重试或核查详情。作用域或版本变化后重新读取。

| 接口 | 行为 |
| --- | --- |
| SU03 GET partners | 可按 q 搜索名称或完整伙伴编号。limit 1–50，默认 25。sort 仅 oldest。next_cursor 绑定主体、区域、市场、查询和路径 |
| SU03 POST partners | 传 market、legal_ref、contact_ref、display_name、type。与本地申请核对后返回 201，状态 pending。不会创建商家、授予库存或转为已审批 |
| SU10 GET partners/{ref} | 按市场和外部编号读取。列出申请、签约依据、能力状态与原因、待履约及复核数。合同列表以 next_cursor 分页。只有获准核验能力时才提供候选范围 |
| SU10 POST partners/{ref}/review | 传 version、decision、reason、evidence_ref。approve 使用独立签约证明，禁止提报人或材料登记人自审。reject 和 pause 记录本次本地审核依据编号与加密理由，允许在停止登记时执行。暂停同时冻结现有能力并标记待复核，不写合同状态 |
| SU04 PUT partners/{ref}/capabilities | 传 version、evidence_ref 和上述七项范围字段。对照未过期的能力证明及当前协议，审核者与登记者分离。伙伴和同一范围变更共同推进版本。冲突先刷新，不做最后写入覆盖 |

PC_PARTNER_MARKETS 是本区供给进程获准的市场代码白名单，以逗号分隔，默认空。调用 PartnerCoverage::requireFor 时必须已绑定本区运行身份并处于数据库事务中，传入本区市场、伙伴及能力外部编号，以及含 area_ref、flow、mode、scope_key、units 的计划。事务内重新读取并锁定本区事实。生效区间含起点、不含终点。返回值仅说明当前覆盖及上限，不能替代实际服务时段、人员占用、备件库存、商品映射、市场授权、报价和交易判定。

## 暂停与回退

1. 单个伙伴在 SU10 暂停。复核审批版本、受影响的覆盖范围和每个待履约编号。先前能力保留为 suspended，合同保持原状态。改变协议或重新批准不能恢复旧能力。
2. 需要停止整个市场时，从各供给进程 PC_PARTNER_MARKETS 移除该市场，确认旧进程退出。后台该市场 register 设为 false，保留 read 和受权的暂停、查询、驳回。停止新增材料，保留受控撤销及存量补录。重新验证 SU03、SU04、SU10 写入拒绝和安全动作。
3. 核对本地审计、幂等回执及未结编号。停用所有新增入口时先完成独立复核交接，再切回原后台，复验旧接口。不得删表、清除撤销、恢复旧权限或批量取消合同。
4. 当前待履约清单依赖受控登记的既有编号。没有可靠归属或未对齐的历史资料不能按同名、电话或 IP 猜测匹配。后续订单及项目合同需在确认时接入同一清单、核对新增与完结，正式放量前须证明清单完整。
