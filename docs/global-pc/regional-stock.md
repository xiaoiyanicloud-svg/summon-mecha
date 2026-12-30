# 库存来源与暂停

[上架和仓源](./regional-listings.md) · [价格来源](./regional-pricing.md) · [本卡证据](./evidence/P04-B.2.md)

## 现有库存链路与锁序

本表按 B = my-bagisto-store，K = B/packages/Webkul，S = K/Shop/src，Y = K/Sales/src，P = K/Product/src 定位。以下是原有行为，不代表已完成新订单和跨路径并发验收。

| 行为 | 原有实现和约束 |
| --- | --- |
| 旧单读取 | S/Http/Controllers/API/TobOrderController.php 454–556 的普通受管实物按商品和渠道读 product_inventories，旧预览不另减已订数量，正式提交加行锁。再读商家扩展，S/Services/Merchant/MerchantLineTerms.php 14–53 按商家、店铺和商品锁定具体规格。缺规格可能选首个，PC 必须传已核验的明确规格。旧预览 8 与预占 1 的观察见 [P00-B.1](./evidence/P00-B.1.md) |
| 商家 SKU | MerchantLineTerms 56–91 的 reserve 将对应可租或可售量转为 locked_stock，递增 version。release 按原商家行及其 SKU 回退，sold 仅消耗锁定，damage 进入 maintenance_stock，repair 从维修转到可用。TobOrderController 941–1045 已调用订单仓储、reserve，更新 merchant_product_exts 汇总及版本，记录 merchant_orders 和 merchant_inventory_locks。SKU 与扩展不能相加，也不能再调用一次 reserve |
| 商家资料 | S/Services/Merchant/MerchantTenantService.php 1001–1067 的 upsertSku 重新汇总活动规格到扩展。1437–1550 的盘点、维保、手调会更新汇总和锁账，并把按商品选出的数值写到 product_inventories。仓库 ID 在锁账可空，不能由这一步推断每个仓均拥有一份实物。1650–1733 商家下单也更新规格和扩展。1999–2010 退租检验、2105–2112 售出、2185–2209 取消、2721–2750 维修释放沿原占用路径处理 |
| Bagisto 预占 | Y/Repositories/OrderRepository.php 41–97 的 createOrderIfNotThenRetry 有外层事务时只执行一次，保存行即调用 OrderItemRepository.php 81–134 的 manageInventory。仅受管商品按 product_id、channel_id 唯一键累加 product_ordered_inventories，组合按受管子件。这里只表示预占，不在 PC 试算或外层提交再做一次 |
| 实扣及取消 | Y/Repositories/ShipmentRepository.php 103–113 调 ShipmentItemRepository.php 22–59，冲减渠道预占，再按商品、vendor_id、inventory_source_id 扣 product_inventories。旧代码对负数截零，不能据此证明可承诺数量。OrderRepository 124–166 取消走 OrderItemRepository 138–196 的反向调整，按原渠道、发运、开票与行数量计算，不能靠 PC 自行恢复原始总量 |
| 索引与冲突 | P/Providers/EventServiceProvider.php 24–29 监听订单创建和取消，P/Listeners/Order.php 15–22 派发 UpdateCreateInventoryIndexJob。P/Helpers/Indexers/Inventory.php 177–197 汇总启用渠道仓后减该渠道预占。索引可滞后，也不说明具体 SKU 的可分配仓。P/Repositories/ProductInventoryRepository.php 21–36 仍由旧商品库存维护使用 |
| 设备与现场 | MerchantTenantService 1813 和 S/Services/Scenes/SceneAssetGuard.php 以 SN、绑定、占用及预约防止冲突。普通租赁到出库才分配序列号，单靠当前库存不足以证明某个日期有可交付设备。场景重叠、未返还、检修与人员核验由后续档期卡覆盖 |

### 仓源边界

S/Database/Migrations/2026_11_01_000003 第 82–119 行的商家仓只按 seller_id 和 code 唯一。原 merchant_inventory_locks 是变更流水，sku_id 和 warehouse_id 都可以为空。不能把最后一笔变更当成分仓实时余额。K/Product/src/Database/Migrations/2018_07_27_113956 的实物行由 product_id、inventory_source_id 和 vendor_id 唯一定位。2018_12_26_165327 的预占仅按 product_id、channel_id 唯一。2022_10_08_134150 的索引也仅按商品、渠道区分，既没有市场也没有仓。

S/Database/Migrations/2026_10_20_100002 的 scene_resources 记录资源编号、商品、设备绑定和地点，2026_10_21_100008 增加 identity_hash。scene_reservations 以 resource_id、state 和占用边界建索引。唯一键 quote_id、resource_id 和 hold_group 只防重复组，不能阻止另一组重叠。暂停不得改动这些预约或历史锁账。

## 资源登记与查询

market.resources 依赖 market.listings。使用本区受控部署进程 region-schema.php 增量安装 2026_12_30_000018_create_market_resource_pauses。新表 market_resource_pauses 只追加，存 ref、market_id、source_id、sku_kind、sku_id、version、reason、until_at、paused_by、review_count 和时间。ref 唯一，market_id、sku_kind、sku_id、version 联合唯一。外键分别约束市场、供应来源和管理员，关联对象禁止级联删除。新增后台表级写权限仅为 INSERT，原商品库存表不授予写入。Web 经营读取仅需 SELECT。

- 面向业务的只读进程必须显式将本区市场码加入 PC_STOCK_MARKETS 的逗号分隔清单。伙伴和上架的开关、市场和服务地限制独立有效。未安装模块、区域不匹配、进程不在本区事务内或未批准目标市场均拒绝。
- 后台用本地核准的 market_policy.resources 下各市场 read 和 pause 布尔项，另核对身份、权限、路由动作、X-Admin-Market 及 X-Admin-Scope。无授权默认关闭。权限 resource.read 可查询，resource.pause 还要求前者。只有额外具备 offer.read 的人员才获得通过供给复核的数量。U03 在已有上架详情中展示，沿用原顶栏，未增常用菜单。
- SU09 的 GET A1/resources 支持按本区供给来源 UUID 精确筛选 q、limit 1–48、oldest 顺序及绑定市场和权限的 cursor。ref 为来源外部编号。SU07 的 GET A1/offers 对有权的已关联记录附带同一 stock 观察，包含 ref、暂停版本、状态、期限、理由和有充分依据时的余额。它不代表已确认租期、服务地、所有权或可结算。
- POST A1/resources/{ref}/pause 只接收 version、reason 及可选 until。原因需 1–200 字，不写客户信息。时间严格为 UTC 整秒 Z，且必须晚于当前时点。省略或 null 为持续暂停。需要原会话的同源 CSRF 和独立 Idempotency-Key。首个版本从 0 开始。先做本地授权和幂等检查，再按本市场同种 SKU 的最小来源行加锁并重查版本。并发或旧版本返回 409，同键同内容重放原结果，重复命令不会延长到期时间。
- 暂停针对本市场下同一个实际 SKU 的全部供应别名，只阻止新承诺，不下架原商品，不改既有锁定、预约、合同或订单。Ack 中 review_count 是保守待查数。单一国内市场且单一渠道归属清楚时，按商品统计未返还的已确认预约和仍有效的临时占用。国内单渠道商品无预约时为 0，已有预约的市场归属不清或国际旧场景无法确认时为 null，需要人工复核，不能显示为零。没有通过语言或城市猜测旧场景的市场。新增场景映射由后续档期流程核验。

## 库存决策及下一步锁序

1. 在正确运行区的事务中按市场取得实际商品、渠道、上架批次和供给，复核 SupplySource、伙伴能力和数量。StockSource::inspect 只读，不更改库存。先查本市场同一种类和物理 SKU 的最新暂停版本。非实物服务只给出需要核对服务档期的结果。
2. 仅简单单品、无父项、渠道归属唯一、库存管理属性明确才进入数量计算。复杂商品或套件、共享市场、未核准配额、选仓不唯一、库存为负、过量预占、归属错误均不能给出成交承诺。当前没有真实分仓配额政策，不创建 offer_stock_allocations，不把不同卖家或不同市场共用一个余额。不得使用这种读取给旧索引重新赋值。
3. 普通商品仓要求唯一的受管实物行、vendor_id 为 0、与核准的启用仓及渠道匹配。余额为实物数量减同一商品及渠道的尚未发运预占。商家路径要求本店唯一启用仓、明确的活动规格、卖方归属正确。租售分别使用对应的 SKU 字段，汇总只用于比对。原商家安全库存用于预警，不当第二份占用扣除。若同时受 Bagisto 管理，仓库余额不得小于对应扩展可用总数。已锁和维修台账不符时转人工核实。
4. 后续 P08 正式提交仍须按旧端顺序锁商品、仓储、扩展、SKU、价目及批准，按稳定键顺序重验版本、暂停、资源身份和余额。在途任务不能拿本次观察结果当扣减凭证。不能只锁新表、只读索引或把预览缓存当作原子提交。持锁期间禁止等待远程调用。

## 关闭与恢复

先停新交易判定，必要时暂停受影响的 SKU。移除相应经营进程的 PC_STOCK_MARKETS 及后台 read/pause 后，新读取会拒绝，SU07 不再包含该观察。不得将读取失败解释为无库存约束。到期后重新核验供给、实际库存和档期才能恢复。持续暂停不因重启、换来源编号或回退代码解除，当前接口不提供直接强制解禁。不得用删除记录、恢复旧量或取消既有预约来恢复。保留旧订单、回款、释放和账务核对通道。
