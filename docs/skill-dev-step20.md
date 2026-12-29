# 第 20 步 · 普通租售订单 P0 交付与验收

2026-12-27 · [原优化计划](skill-dev-step20-core-optimization-plan.md)批次 1、2 和相关基线验证。A1–A5 在隔离环境通过。生产上线、银行到账、实物交付尚未验收。

## 一笔订单在各端看到什么

两家商户各售 100 元商品一件。买家重复提交只取得原订单。录入 20,000 分的对公回单后，买家看到待复核，商家不能出库。第二名管理员核对后，主单进入处理中。第一家发货、交接、完结后，列表和详情为部分履约，进行中 1，已完成 0。第二家也完成后，主单完成，锁定库存为 0。

买家分别就两行申请售后。第二家同意退 20 元，买家看到应退 20、实退 0。财务复核后实退 20。按现有 5% 示例费率，100 − 5 − 20 = 75 元。出账后再退 5 元，原账单留存，调整 −5 元，当前应付 70 元。系统拒绝以 75 元核销。登记并复核 70 元付款凭证后，商家网页显示已核销付款。重复回执只产生一条调整。

## 逐项证据

| 项目 | 实际执行和判定 | 证据 |
|---|---|---|
| A1 完结与收款 | 未付款不能发货或完结。已付款但未签收仍不能完结。重复完结只写一次审计。取消后到账记为异常，保持已取消，不重新扣库。合同签署与收款独立 | [跨角色测试](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php)、[并发输出](../qa/core-review/mysql-race-result.txt) |
| 计价与建单 | 100 元商品传 1 元返回 409 和新价。第二行故障时主单和库存都回滚。提交号重放取原单，内容变更冲突。88 元单品议价拒绝错客户、错数量、过期、重复用。双击与超时重试复用提交号 | [后端记录](../qa/core-review/backend-tests.txt)、[页面测试](../tools/tests/core-order-ui.test.mjs) |
| A2 退款和结算 | 分行定位两家商户，拒绝不选行、数量越界和累计超退。核验上述 75 元、70 元两笔口径。三行各 111 分、每行优惠 1 分，中间行争议暂缓，其余实收 220 分，平台费分别 6、5 分，净额 209 分 | [本机断言](../qa/core-review/local-tests.json)、[跨角色测试](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php) |
| A3 归还和维保 | 同款两台重损生成两单，修一台仍有一张开放工单，重放不增库存，最终可租 2、维保 0、锁定 0。另测一台完好、一台损坏，分批归还后商品和规格库存同步变为 1/1/0、1/0/1、2/0/0，顺序为可租、锁定、维保 | [复现与断言](../qa/core-review/reproduce.php)、[逐台测试](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php) |
| 押金与阶梯价 | 2 台 × 7 天 × 85 元 = 1,190 元。押金 40 元，扣费 5 元，实退 35 元，余额 0。扣费未经核准不能登记退押。含扣费后结算 1,135.25 元。另测 2,000 元押金扣 300 退 1,700，退押前完结被拒 | [商户全流程](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/PortalAndMerchantBackendTest.php) |
| A4 多端状态 | 已完成和使用中调换顺序仍只在进行中。全取消归入已取消，部分取消按剩余有效行。双商家请求逐步核对列表、角标、详情、两行履约信息。取消失败不得改本地状态 | [本机断言](../qa/core-review/local-tests.json)、[前端记录](../qa/core-review/ui-tests.txt) |
| A5 实物与交接 | 空 SN、重复 SN、验未归还的设备、重复归还、手工释放工单占用均拒绝。逐台分配后发货保持 shipped，登记交接凭证后才到 in_use。已登记且能唯一匹配的 SN 保存设备档案 ID | [商家接口测试](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php) |
| 旁路和并发 | 两个 PHP 子进程分别争用同一主单。复核与取消、发货与完结、重复完结三组均通过。测试含普通支付和场景协议订单的 HTTP 入口，后者禁止走普通收款 | [并发脚本](../qa/core-review/mysql-race.php)、[后端记录](../qa/core-review/backend-tests.txt) |

## 代码与操作入口

- [建单](../my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/API/TobOrderController.php)和[规格计价](../my-bagisto-store/packages/Webkul/Shop/src/Services/Merchant/MerchantLineTerms.php)按商品、规格、数量、日租方案和租期计算。普通买租请求必须带 `submission_key` 或 `Idempotency-Key`，长度 12–100。客户端与后端需配套更新。一个提交号对应一个主体的一份内容。
- 后台销售订单页 → **线下收支核对**。沿用 `sales.transactions` 和 `sales.refunds.create` 两项权限。登记合同时填写商家单 ID。单品议价填写客户、规格、数量、天数、审批编号与时限，同条件仅最新版本生效，不叠加日租方案。买家在结算页填写审批编号。正式场景报价仍走项目流程。
- [资金服务](../my-bagisto-store/packages/Webkul/Shop/src/Services/Merchant/OrderFunds.php)按分记录人民币收支。商城收款填主单 ID，独立商家单、押金、扣费及退押填商家单 ID，退款填商家售后工单 ID，打款填结算单 ID。流水或凭证号全局唯一。录入、复核人员必须不同。取消后到账需财务人工追踪。页面只记账，不发起银行转账。
- [商家履约](../my-bagisto-store/packages/Webkul/Shop/src/Services/Merchant/MerchantTenantService.php)和[工作台](../my-bagisto-store/packages/Webkul/Shop/src/Resources/views/merchant/dashboard.blade.php)区分出库、交接、归还、验机、维保和完结。分批归还和验机填写本批 SN，多个用逗号分隔。留空处理本批全部可操作设备。历史无逐台档案的旧单仅支持整行处理，缺收款或交接依据不自动出账。
- [买家订单](../my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/API/OrderController.php)和[分行售后](../my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/API/AfterSaleController.php)返回汇总状态、履约行、收款复核状态与实际退款金额。历史明细无法唯一匹配时提示客服分派。

## 本地验证

- MySQL 5.7.26，独立库 `summon_mecha_step10_test`。Laravel 定向回归 **63 项、714 断言**，另跑三组多进程竞争。29 个 PHP 文件语法检查通过，契约检查和只读数据预检通过。
- SQLite 内存库跑通 A1–A5 六组断言、订单列表 6 组、仓储事务 30 项、SC3 36 项。SC3 旧脚本的可选商户分支依赖其夹具表，商户流程以 MySQL 用例为依据。
- Node 运行页面方法和存根接口，57 项通过。HBuilderX 编译 H5 218 个文件、微信小程序 358 个文件，四个改动页面均有产物。[构建摘要和源码散列](../qa/core-review/builds.json)
- [五类只读检查](../qa/core-review/mysql-history.php)覆盖完结缺证、已退缺证、结算总分差异、维保与开放工单差异、适配证据来源。[独立库结果](../qa/core-review/history-result.jsonl)五类均为 0。测试事务回滚、并发夹具清理后，受查业务表为空，**生产历史数量和金额未知**。

### 复跑

从仓库根目录执行。MySQL 需使用已隔离的本机测试实例，示例端口为本次临时实例所用端口。该测试库应已具备基础迁移和管理员夹具。不得在业务库运行测试。三个增量迁移本次已仅在测试库执行。

```powershell
php -d extension=pdo_sqlite qa/core-review/reproduce.php --verify
php -d extension=pdo_sqlite tools/tests/order-list-api.php
php -d extension=pdo_sqlite tools/tests/order-transaction.php
php -d extension=pdo_sqlite tools/tests/scene-sc3.php
node --test tools/tests/core-order-ui.test.mjs tools/tests/scene-catalog.test.mjs tools/tests/scene-request.test.mjs tools/tests/product-catalog.test.mjs tools/tests/skill-market.test.mjs
$env:SCENE_BUILD_NODE = 'D:\HBuilderX\plugins\node\node.exe'
node tools/tests/scene-uni-build.mjs D:/HBuilderX

$env:APP_ENV = 'testing'
$env:DB_DATABASE = 'summon_mecha_step10_test'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '33427'
Set-Location D:\main\my-bagisto-store
php artisan migrate --path=packages/Webkul/Shop/src/Database/Migrations/2026_12_27_000001_add_order_proofs.php
php artisan migrate --path=packages/Webkul/Shop/src/Database/Migrations/2026_12_27_000002_track_order_units.php
php artisan migrate --path=packages/Webkul/Shop/src/Database/Migrations/2026_12_27_000003_record_order_terms.php
php artisan test packages/Webkul/Shop/tests/Feature/P0ClosureFixesTest.php packages/Webkul/Shop/tests/Feature/P1ClosureFixesTest.php packages/Webkul/Shop/tests/Feature/Payment packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php packages/Webkul/Shop/tests/Feature/PortalAndMerchantBackendTest.php packages/Webkul/Shop/tests/Feature/Merchant/MerchantOrderFulfillmentDeepTest.php
php ../qa/core-review/mysql-race.php
php ../qa/core-review/mysql-history.php
php artisan ecosystem:contract-check
php artisan ecosystem:data-preflight
```

### 回退

修改前的已有文件备份在 `.claude/backup/p0-20261227/`。保留测试证据和增量表。先暂停受影响入口，核对后续编辑，按需逐文件恢复。新增的资金、规格服务、视图和迁移无历史版本，不能拿中途备份当作旧版。以下为恢复已有文件的示例。

```powershell
Set-Location D:\main
$file = 'my-bagisto-store/packages/Webkul/Shop/src/Services/Merchant/MerchantTenantService.php'
$before = Join-Path '.claude/backup/p0-20261227' $file
git diff --no-index -- $before $file
# 仅在确认没有需要保留的新修改后，按文件恢复并同步回退对应路由、模型、控制器和前端
Copy-Item -LiteralPath $before -Destination $file
```

已有资金、设备、议价或提交记录时保留数据库扩展，先对账再决定迁移。恢复旧代码会重新引入旧版完结与退款风险，核对前保持相关写入口停用。

## 尚未验证与业务假设

- 没有操作生产库、发布客户端、接入外部银行或微信支付、真实打款、核验实体机身、验收客户现场签字。后端 HTTP 测试及页面逻辑测试未覆盖实机微信客户端、真实银行回单和完整浏览器人工操作。
- 当前使用人民币、整笔核销、既有 5% 示例费率、单品一次性议价。合同登记不替代到账。押金扣费也须复核。无设备档案的 SN 依赖仓库人员核对。银行凭证、合同和签收引用的真实性需要业务人员对原件负责。
- 出账后退款保留调整记录，实际已打款后的追回或负净额需人工对账。旧单补证和异常款处置不自动改写历史。A6、A7 的业务改造、真实技能交付与冻结中的运动编译、跨机型 HIL 不在本次范围。
