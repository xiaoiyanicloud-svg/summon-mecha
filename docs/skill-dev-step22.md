# 第 22 步　P2 技能交易、交付与验收

2026-12-29 · [原计划批次 4](skill-dev-step20-core-optimization-plan.md#批次-4把适配安装可用验收分别举证) · [单机型验收单](../qa/skill-p2/single-device.md)

## 结论

本机的软件验收以独立库和临时文件为限。实体设备仍为 **HARDWARE_UNVERIFIED**，真实客户未签收，生产交付未放行。未接入微信商户、外部传输环境或真实机器人。保留现有直购、设备工作台、支付和场景开关。未启用冻结的通用运动编译器或多机型验证。本次没有发版、推送、真实核销或资金变动。

## 逐项验收

| 项目 | 本轮改变及验证 | 证据 |
|---|---|---|
| A7 证据分级 | 同一条开发者无 DID 材料，原先返回 verified_match，现为 needs_confirmation。换包后为 unverified。开发者网页和 API 共用登记规则，错误文件 ID 不再回退到其他文件。内部接口拒绝填报验证人。 | [修改前](../qa/skill-p2/before.json) · [修改后](../qa/skill-p2/after.json) · [验证门禁](../qa/skill-p2/verify.log) |
| 独立复核 | 内部登记、后台审核、客户查询分别走鉴权路由。签署分发权和安装复核、任务号、材料索引、范围、有效期齐备才接受。文件实际字节、绑定、固件、SDK 或来源变化、复核过期均会取消已验证判定。开发者材料需附自测步骤和限制，复核时查原始需求号并记录修订号，改版后重核。 | [平台回归](../qa/skill-p2/full.log) · [场景资格](../qa/skill-p2/scene-workflow.log) |
| 历史重核 | skills:evidence-recheck 输出待核记录 ID 和缺项。用缺 DID、来源不明的历史安装匹配记录验证上榜，不自动改写。隔离库的空清单仅反映测试事务回滚后的数据。 | [开发者用例](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/Dev/DeveloperPortalDeepClosedLoopTest.php) · [只读结果](../qa/skill-p2/recheck.json) |
| 下单与到账 | 真实客户路由同提交号返回原单，改数量冲突。待核销时授权码不外发，不允许下载、绑定、确认、执行、已购评价或退款。仅写 processing 或模拟支付回调不足以放行。两名测试管理员登记与复核人民币收款，同人复核被拒，重复复核仅发放一条授权。另验目录零价与缺价。 | [下单测试](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/API/SkillMarketClosureStep12Test.php) |
| 交付与撤销 | 实际上传测试包，购买、设备登记、获取签名任务、下载比对 SHA-256、安装、签名回执、卸载。退款后重试原下载 URL 被拒。另验熔断级别、解禁、换绑、支付凭证、失败补偿、冷却和重复回执。 | [全链路测试](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/Deploy/SkillFullChainEndToEndTest.php) · [场景转单](../qa/skill-p2/scene-sc3.log) |
| 设备执行 | 带授权号的执行命令在占用资源前按版本和授权号实时回源。不能借用另一笔有效授权，也不能以过期本地缓存放行。Python AgentClient 通过回环 TCP 访问 Laravel 的同一鉴权路由，实测允许、错版、到期、撤销。 | [HTTP 记录](../qa/skill-p2/agent-http.log) · [Agent 回归](../qa/skill-p2/agent-host.log) |
| 20 分钟试用 | 使用真实 ZIP 文件和测试时钟。第 1199 秒仍可用，第 1200 秒被拒。离线回收保持 pending_online，重连不能取过期安装任务，回收完成事件重复提交仍只终结一次。缺文件或损坏不会创建试用。未进行现场设备断电或物理卸载。 | [试用用例](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/API/TrialFlowB3Test.php) |
| 人工安装、验收与售后 | 安装保留 user_reported、本人与设备、时间、版本及已下载文件指纹。重复确认不重复计数。后台向本单购买人分配验收项。漏项、旧进度覆盖和失效授权被拒。整改后可复验，拒收不会自动退款。客户另行申请售后进入人工审核，再次申请被拦截。 | [客户及后台入口](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/API/SkillDownloadStep10Test.php) · [前端交互](../qa/skill-p2/frontend.log) |

## 运行条件与边界

- 仅在 summon_mecha_step10_test 应用新增的两个可空 JSON 字段。开发者自测主体、审核人员、客户签收人分别留痕。独立复核属于人工核验，材料按索引留档，系统不会替审核人员判定厂商许可或现场记录的真实性。
- 客户验收以订单购买人为验收人。通过或拒收后不可覆盖，整改允许追加。缺少精确文件指纹的历史自报安装无法直接发起本流程。人工通道仍需人工跟进。正式试点需补齐单机型验收单。
- 真实 HTTP 校验使用测试共享凭证，订单及签名设备回执使用隔离测试数据。页面方法测试和双端构建不等同于微信真机点击或客户现场签收。带授权的新增下载链接在领包时复核，既有未携带授权号的短期签名链接继续按旧规则到期，正式切换前应待其失效。旧式无授权号的执行仍沿用原有策略，不能据此放行真机。
- 保留排障日志。run1 至 run4、extra、audit、aftersale、agent 等记录了修复过程中出现过的失败或局部复跑。最终结果以本页链接的完整回归为准。修改历史测试时补入真实外键、订单行、收款记录与包字节，并保留无凭证、错误归属、文件变动和重复请求等反向断言。

## 本次结果

| 验证入口 | 结果 |
|---|---|
| Laravel 独立 MySQL，29 个测试文件 | 264 项通过，1,610 个断言 |
| 双组 SQLite 场景工作流与转单 | 156 项及 37 项通过，均无失败 |
| 设备端 unittest | 157 项中 156 通过，1 跳过。未提供独立满盘测试卷，未执行 ENOSPC。沙箱内本地下载和进程树回收失败，随后在本机临时目录复跑。 |
| Python Agent 到 Laravel 真实本地 HTTP | 4 个断言通过，覆盖同一授权的正确版本、错误版本、到期与撤销。另测共享凭证以外的签名回执时使用平台测试套件。原有 test_live_http_integration.py 未计入设备端运行数。 |
| 前端逻辑、页面方法及编译 | 62 项通过，H5 和 mp-weixin 编译成功。未做微信客户端人工演练。 |
| 语法、契约、数据 | 65 个 PHP 文件通过语法检查，两个 Blade 模板编译通过，契约及数据 preflight 均通过。测试后授权、资产、版本、证据、核销表为零，设备绑定与设备任务表各 40 条。 |

其他环境部署前需单独评审 [增量迁移](../my-bagisto-store/packages/Webkul/Shop/src/Database/Migrations/2026_12_28_000001_add_skill_evidence_review.php)。本轮未读取生产历史数据，尚未完成生产记录逐条复核。

## 复验与回滚

[改动与 SHA-256 清单](../qa/skill-p2/changes.json) · [PHP 语法](../qa/skill-p2/lint.log) · [平台测试清单](../qa/skill-p2/platform-tests.txt) · [数据库与 Blade](../qa/skill-p2/database.log) · [契约](../qa/skill-p2/contract.log) · [数据检查](../qa/skill-p2/preflight.log) · [双端构建](../qa/skill-p2/build.log)

从 D:\main 执行，需已准备独立库、测试迁移、PHP 扩展和 HBuilderX。下列端口用于本次临时测试实例。Agent 的常规测试与专用回环 HTTP 测试分开运行。

~~~powershell
$env:APP_ENV = 'testing'
$env:DB_DATABASE = 'summon_mecha_step10_test'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '33427'
$env:PYTHONUTF8 = '1'
$tests = Get-Content qa/skill-p2/platform-tests.txt | ForEach-Object { "packages/Webkul/Shop/tests/Feature/$($_).php" }
Push-Location my-bagisto-store
php artisan test @tests
php artisan skills:evidence-recheck
php artisan ecosystem:contract-check
php artisan ecosystem:data-preflight
Pop-Location
php -d extension=pdo_sqlite qa/core-review/reproduce.php --verify
php -d extension=pdo_sqlite tools/tests/scene-workflow.php
php -d extension=pdo_sqlite tools/tests/scene-sc3.php
python -X utf8 qa/skill-p2/agent-http.py
Push-Location agent
python -c "import unittest,sys,pathlib; suite=unittest.TestSuite(unittest.defaultTestLoader.discover('tests',p.name) for p in pathlib.Path('tests').glob('test*.py') if p.name!='test_live_http_integration.py'); sys.exit(not unittest.TextTestRunner(verbosity=2).run(suite).wasSuccessful())"
Pop-Location
node --test tools/tests/skill-p2.test.mjs tools/tests/scene-request.test.mjs tools/tests/scene-catalog.test.mjs tools/tests/scene-project-recovery.test.mjs tools/tests/skill-market.test.mjs tools/tests/config-consistency.test.mjs tools/tests/core-order-ui.test.mjs
$env:SCENE_BUILD_NODE='D:\HBuilderX\plugins\node\node.exe'; node tools/tests/scene-uni-build.mjs D:/HBuilderX
~~~

本地备份目录为 .claude/backup/p2-20261228。回滚代码前先停止测试写入，核对清单与现有文件。下面的命令只还原本批次文件并保留副本。新文件移至隔离目录。遇后续编辑立即中止，单独合并。保留两个可空字段及其数据，避免删除复核记录。生产未迁移。回退代码将恢复旧资格判定，应保持直购与真机入口关闭。

~~~powershell
$root = (Resolve-Path D:\main).Path
$manifest = Get-Content -Raw -Encoding utf8 "$root/qa/skill-p2/changes.json" | ConvertFrom-Json
$backup = "$root/.claude/backup/p2-20261228"
$save = "$root/.claude/backup/p2-revert-$(Get-Date -Format yyyyMMddHHmmss)"
foreach ($item in $manifest) {
    $file = [IO.Path]::GetFullPath((Join-Path $root $item.path))
    if (!$file.StartsWith("$root\") -or (Get-FileHash -LiteralPath $file).Hash -ne $item.sha256) { throw $file }
    if (!$item.new -and (Get-FileHash -LiteralPath "$backup/$($item.path)").Hash -ne $item.before_sha256) { throw $item.path }
}
foreach ($item in $manifest) {
    $file = Join-Path $root $item.path
    $copy = Join-Path $save $item.path
    New-Item -ItemType Directory -Force -Path (Split-Path $copy) | Out-Null
    if ($item.new) {
        Move-Item -LiteralPath $file -Destination $copy
    } else {
        Copy-Item -LiteralPath $file -Destination $copy
        Copy-Item -LiteralPath "$backup/$($item.path)" -Destination $file
    }
}
~~~
