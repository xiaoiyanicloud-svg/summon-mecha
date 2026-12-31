# 双区 PC 隔离复验工具

此目录记录本机复验实现。入口命令、原始退出码、程序版本和副本摘要见 [执行清单](../../../../docs/global-pc/evidence/local-pc-review/runs.json)。保留整轮失败和当时的输出摘要。当前脚本已经包含后续用例修正。

## 安全边界

- 仅限 P00-C 合成夹具。两个不同的临时 MySQL 5.7 实例分别持有独立随机账号和同名测试库 summon_mecha_step10_test。禁止将脚本指向既有数据库或业务环境。不得关闭原 guard.php、child.mjs、出网限制或服务级权限。
- 测试中涉及的商务款项、身份、证明、库存号、许可与文件均为临时合成材料。没有真实收付款、模型服务、短信、设备连接或操作。真实外部通道、真机和生产条件保留单独状态。
- Node、PHP、MySQL、Playwright 和 Chrome 必须先满足上游检查。PC_QA_MYSQLD、PC_QA_PLAYWRIGHT、PC_QA_CHROME 指向已核实的本地安装。使用本机对应版本的依赖，读入配置和凭据的来源限原隔离工具。
- 一次只运行一轮，保存失败输出，未清理或预检失败时先检查原因。每轮都用新的输出目录，禁止覆盖上一次回执。不要提交临时目录、凭据、原始会话或业务日志。

## 本地复现

在核心 my-bagisto-store/qa/global-pc 下运行。$w 必须是已核对的官网绝对路径，$b 是已核对的 my-bagisto-store 绝对路径。先对照两个分支与版本，执行下列准备命令。每条命令单独检查退出码，出现非零退出码即停止排查。

```powershell
node acceptance/prepare-local.mjs $w
node preflight.test.mjs
node "$w\_tools\global-pc-lab.mjs" $w
node outbound.test.mjs $w
```

准备命令只创建新的临时脚本目录，不启动服务。将返回的 work 记为 $r，保留其中的构建锁。若业务源码、原 QA、分支或工作区不一致，必须重新核实版本，不可直接绕开检查。以下以专岗 specialist 为例，每个角色只在独立的空目录创建一次。

```powershell
$q = (Get-Location).Path
node "$r\stage.mjs" $q specialist
node "$r\qa\preflight.test.mjs"
```

其它专岗把最后的 specialist 换成 test-roles.mjs 中对应的配置名，预检目录为 qa-配置名。stage.mjs 仅对具有固定摘要的受检 QA 创建测试副本并添加专岗，不修改上游或现有数据库。没有专岗的入口沿用原脚本。所有角色都要核对双实例、实际权限及错误配置拒绝时的数据写入差值。

下例在上述门槛通过后执行 T04.6 与 T08.3 的第二轮复抽。常规运行可以省略本机可选的临时 vendor-slot。其它入口和参数见清单。每次运行应用前均校验版本，并比对隔离副本的受检文件。

```powershell
$dest = (New-Item -ItemType Directory -Path (Join-Path $r 'audit-ac2')).FullName
node "$r\accounts.mjs" $b $w $dest specialist second
```

## 单地址与国际补记定向复验

先执行上方的准备、预检和出网检查。Windows 使用准备命令返回的完整路径，避免 PHP 解析 8.3 短名时截断自动加载的防护脚本。下面只建 finance 专岗，已有此专岗的同一临时目录不要重复创建。

```powershell
node "$r\stage.mjs" $q finance
node "$r\qa-finance\preflight.test.mjs"
$dest = (New-Item -ItemType Directory -Path (Join-Path $r 'audit-address-finance')).FullName
node "$r\settle.mjs" $b $w $dest finance address-recovery
```

各命令退出 0 才能执行下一条。定向参数只运行 T01.2 的旧端地址对照与 T11.6 的财务恢复路径。默认 settle 入口保留其他价格、提交条件和供应变化检查。核对双区隔离、旧端对照、独立复核、收件失败回滚、重放后资金与库存变化及清理标志。证据归档前移除临时账号和认证信息。

## 查证

每个入口可从 observations.ndjson 定位步骤和断言。出现失败时结合原始退出码、请求返回、数据库变化和后续修复复测判断。ledger.mjs 与 package-review.mjs 仅为归档工具，需要执行记录、阶段看板和脱敏说明作为输入。不要把历史回执转换成新一轮的通过结论。
