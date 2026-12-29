# 第 21 步 · P1 需求到项目验收

2026-12-28 · [优化计划批次 3](skill-dev-step20-core-optimization-plan.md#批次-3让小召交出一张可以承接的需求单)

**隔离环境下五项均有实际执行记录，生产交付仍待验证。** 本次未改部署配置，未调用银行、外部商家或机器人。未新增数据库迁移。文件和摘要见[改动清单](../qa/scene-p1/changes.json)。

## 验收记录

| 项目 | 已修改和已验证 | 证据 |
|---|---|---|
| 1 · 小召与技能预约 | A6 从仅有任务原文变为上海、2027-01-15 10:00 +08:00、室内、100 人、2 台、8000 元等 8 个非空建议，正式事实为空。保留两轮原话，“第二天改成两台”写入分日条件。缺日期、结束时间、场次、设备来源、验收人时提示补充。试过拒绝、手改、恢复本机草稿和再次补充。技能入口带商品、可选版本和目标机型 | [A6 原输出](../qa/scene-p1/reproduce.json)、[页面方法和存储测试](../qa/scene-p1/frontend.log)、[服务断言](../tools/tests/scene-p1-cases.php) |
| 2 · 分派和首联 | 去掉固定 30 分钟或 1 小时承诺。实测无日历进入待办、分派、转派不重置首联、负责人停用、节假日、超时去重、联系事实、失单原因、客户下一步。客户侧不返回内部承接成本和失单备注 | [Laravel 真实路由与后台页面](../qa/scene-p1/http.log)、[工作日历和访问控制](../qa/scene-p1/scene-workflow.log) |
| 3 · 人工承接 | 在原后台需求页按版本追加内部回执。自带设备核对机型、固件、接口、技能评估，租用核对 SN、人员、运输、彩排和备用。缺依据、档期不足、机型不符均待确认。拒绝缺替代安排返回 422，旧版本回执返回 409。未承接时跟进待办指向负责人，承接后关闭。无有效回执禁止报价 | [后台表单](../my-bagisto-store/packages/Webkul/Admin/src/Resources/views/catalog/scene-workflow/supply-response.blade.php)、[HTTP 用例](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/SceneP1HttpTest.php)、[两条分支](../tools/tests/scene-p1-cases.php) |
| 4 · 报价和实机排期 | 从普通发货和场景预留两侧按同一 SN 索引加锁。两轮 MySQL 竞争各只有一条有效占用。普通出库后逾期、维修均阻断场景预留。无唯一档案、实机与回执不同、台数不符均拒绝。改时间、机型、任务分别验证旧报价作废、旧预留释放、旧回执失效 | [普通先占](../qa/scene-p1/race.log)、[场景先占](../qa/scene-p1/race-reverse.log)、[测试边界与实现](../qa/scene-p1/mysql-race.php) |
| 5 · 转单、履约和运维 | 同一需求改期并增加操作员后重做勘察、评估、方案审批、核价、客户确认、商务复核与预留。验证新金额增加、指纹变化、转单后两项资源确认。沿同一项目完成出库、运输、布置、彩排、服务、整改复验、售后处理和客户回读。另验附件扫描缺失、恶意测试样本和扫描后篡改 | [同单测试](../tools/tests/scene-sc3-cases.php)、[转单结果](../qa/scene-p1/scene-sc3.log)、[附件与验收](../qa/scene-p1/scene-workflow.log) |

场景消费由 Scheduler 周期性启动短进程。演练只运行已注册的场景任务。首轮退出后暂停触发，积压 1 条，待办 0 条。恢复并重复投递后，仍只有 1 条待办和 1 条消费回执。注入 schema 99 触发 `OUTBOX_SCHEMA_UNSUPPORTED`，确认租约释放和失败信号，修正隔离事件后调用管理员重放服务，恢复消费且无重复待办。[演练脚本](../qa/scene-p1/operations.php) · [执行结果](../qa/scene-p1/operations.log)

## 适用范围和未验收项

- [只读检查](../qa/scene-p1/readiness.json)显示独立库仅开放受理，报价、预留、转单、项目操作和运营消费默认关闭。无生效工作日历、商务政策或扫描命令，已核验候选机器人 0 台。未替运营批准政策或生成真实供给。演练只在测试进程启用相应能力。`readiness` 心跳依赖同一个缓存，最近 180 秒内有信号才显示近期运行，不能证明生产常驻或真实履约。
- 小召采用有限中文规则，显式时间按中国时区建议。对话仅回溯连续修改语句，未实现任意自由对话推理。已发布场景继续按冻结表单收件。商品和机型为预约意向。人工回执以内部活动保存，最近一条为本版选择，历史可查。自带设备分支验证到回执，未做真实安装、实机能力或客户签收。
- 普通订单在出库选择 SN 时跨入口排他，创建订单时仍按商品数量管理。归期未核实时保守拒绝跨渠道再承诺。分日变化按峰值整段预留，不自动拆段计费。MySQL 竞争用真实发货方法、场景实机检查和测试预留写入。完整 `hold()`、转单和后续任务在 SQLite 内存库验证。维修占用负例使用隔离标记，另有 MySQL 普通双机分批退回和维修测试。
- 未运行需要新建其他数据库的 SC3 独立 HTTP 脚本，仅同步其前置夹具并检查语法。HTTP 测试通过 Laravel 内核发起。前端验证为页面方法、存储及 H5 和微信小程序编译，未做真机点击。工作日历、商务复核、扫描器、现场记录均为测试资料。正式启用前需核准实际日历、收费政策、扫描程序、可用实机和人员，检查部署端调度日志及持续心跳，用真实项目核对签收、返库与结算。

## 复跑

从仓库根目录执行。场景 155 项、SC3 37 项、Node 60 项、MySQL Laravel 6 项 171 个断言均通过。两组 PHP 场景集共享部分前置用例，不加总为独立业务数。[构建](../qa/scene-p1/build.log) · [PHP 语法](../qa/scene-p1/lint.log) · [契约](../qa/scene-p1/contract.log) · [数据预检](../qa/scene-p1/preflight.log) · [清理后计数](../qa/scene-p1/cleanup.log)

```powershell
php -d extension=pdo_sqlite qa/core-review/reproduce.php
php -d extension=pdo_sqlite tools/tests/scene-workflow.php
php -d extension=pdo_sqlite tools/tests/scene-sc3.php
node --test tools/tests/scene-request.test.mjs tools/tests/scene-catalog.test.mjs tools/tests/scene-project-recovery.test.mjs tools/tests/skill-market.test.mjs tools/tests/config-consistency.test.mjs tools/tests/core-order-ui.test.mjs
$env:SCENE_BUILD_NODE='D:\HBuilderX\plugins\node\node.exe'
node tools/tests/scene-uni-build.mjs D:/HBuilderX
```

MySQL 需先确认本机 33427 对应指定的独立库，且场景测试表为空。以下环境变量只在单独的测试终端设置。

```powershell
$env:APP_ENV='testing'
$env:DB_DATABASE='summon_mecha_step10_test'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='33427'
Set-Location D:\main\my-bagisto-store
php artisan test packages/Webkul/Shop/tests/Feature/SceneP1HttpTest.php packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php
php artisan ecosystem:contract-check
php artisan ecosystem:data-preflight
php artisan scenes:operations
$env:P1_SCENE_FIRST='0'
php ../qa/scene-p1/mysql-race.php
$env:P1_SCENE_FIRST='1'
php ../qa/scene-p1/mysql-race.php
$env:SCENE_OPERATIONS_ENABLED='true'
$env:CACHE_STORE='file'
php ../qa/scene-p1/operations.php
```

## 回退

暂停报价、预留、转单及运营写入，保留客户查询。先按需求号核对有效回执、报价和预留。旧版本不识别新增回执事件，需在当前版本处理积压后再回退。无库表回滚，不删除历史活动或财务记录。以下本机命令在当前文件摘要全部匹配时恢复改动前的已有文件，并把新增源码移至备份目录。保留本次证据及报告。

```powershell
Set-Location D:\main
$backup = 'D:\main\.claude\backup\p1-20261227'
$files = Get-Content -Encoding utf8 -Raw qa/scene-p1/changes.json | ConvertFrom-Json
foreach ($f in $files) {
    if ((Get-FileHash -LiteralPath $f.path).Hash -ne $f.sha256) { throw $f.path }
    if (!$f.new -and !(Test-Path -LiteralPath (Join-Path $backup $f.path))) { throw $f.path }
}
foreach ($f in $files) {
    if (!$f.new) { Copy-Item -LiteralPath (Join-Path $backup $f.path) -Destination $f.path }
    elseif (!$f.path.StartsWith('qa/')) {
        $target = Join-Path $backup ('withdrawn/' + $f.path)
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $target) | Out-Null
        Move-Item -LiteralPath $f.path -Destination $target
    }
}
```
