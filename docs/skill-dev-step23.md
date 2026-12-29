# 第 23 步 · 内核优化联合验收与试点放行单

2026-12-29 · 对照[原计划第三节](skill-dev-step20-core-optimization-plan.md#三用一笔业务验收整个项目) · [完整联合记录](../qa/core-joint/trace.json) · [证据核对结果](../qa/core-joint/audit.json)

**批次 0–4 的本机软件验收通过，真实试点仍阻塞。** A1–A7 均有可失败的断言。两笔上海展会讲解测试需求都经过客户验收，下一笔仅到重报价和预留。没有真实成交、银行流水、商家打款、现场签收或真机运行事实。不能据此认定可上线或扩大机型。

**需要保留的例外。** 损坏分支有未裁定争议，设备维持维护，结算暂缓。另从同一签收点分叉，验证无争议返库、应退和退押实退核对成功。场景项目按合同、逐行报价、订单及复核凭证核账。普通商家结算单、确认和付款核销在独立商家订单验证。两套订单没有冒充同一笔商家付款。目前没有建立从场景承接人名称自动产生第三方应付或提现的机制，正式试点应由财务核对该项目的承接合同、供应方身份及付款依据。

## 一、同一需求的两条分支及复用

[可复跑用例](../tools/tests/scene-joint-cases.php)以“上海展会中文讲解，按审定脚本迎宾并完成现场问答”为原话。两分支同日、同地点、同任务，分别在 SQLite 独立事务执行。编号会随复跑变动，局部订单 ID 在回滚后可重复，追溯时须同时使用需求号和项目号。测试设定了内部账号、时钟、价目、供给、已扫描附件、设备、测试文件及商务政策。证据附件是隔离夹具，不能用于证明实际交接、维修、收款或签收。

| 分支 | 本次记录 | 验收结果 |
|---|---|---|
| 客户缺设备 | 需求 SR-6217425BC938444CB8178CE87AA322E7，项目 2e834b86-b2d0-4289-b40c-d9efbd03b86a，服务单 1 | 分派并联系，商家承接两台一人，勘察、能力评估、方案独立批准、报价 v1、客户接受、合同复核、三项资源确认、转单、收款双审。出库、运输、布置、彩排、服务五项留痕，初验通过。 |
| 客户已有设备 | 需求 SR-CE121B38ED9C4F50A387170A433ECA1E，项目 23833b0a-b696-4977-bdaa-41abd26d4a12，现场服务单 1、技能子单 2 | 自有设备回执核对机型、固件、接口，收费仅含现场配置和技能，没有租用设备预留。开发者 seller:7 登记自测，管理员 2 独立复核任务 QA-EXPO-OWN。合同、拆单、核销后发授权，客户绑定、流式下载比对、人工确认安装。技能验收整改再通过，项目先拒收再复验通过，售后两单均已处理。 |
| 下一笔同类需求 | 需求 SR-65A3949F7EA444BD8B5B1F2B1611193F，报价 4a85fad5-3548-4d3a-bf77-a64c3d463b72 | 复用首单设备 10 对应能力记录 2 和同一供应方，仅限内部排期。重新核对次周档期、数量、人员及价格。损坏台预留被拒且无残留，正常台和操作员预留成功。改为一台后报价 143.12 元，未收款、未转单。 |

**故障验证**

- **实物与权限。** 多台未选、选操作员、重复返库均拒绝。第一台 18:00 归还，客户只看到一台已还。20:00 过缓冲期后普通出库可使用正常台，未确认返库的第二台仍被拦截。随后补录第二台 19:55 晚归损坏，维护待办由登记人 1 转给负责人 2，留下升级原因。待办未处理时重新核验被拒。隔离分叉中处理待办仍保持维护，另行独立核验后才恢复。原故障分支保留未结状态。
- **技能证据。** 开发者自测不能直接升级，未确认分发权时审核失败。测试 DID 为 TEST-SCENE-DID，固件和 SDK 均为 1.0。下载 SHA-256 与附件实字节相符。客户安装来源保持 user_reported。逐次替换文件字节和绑定 DID，现有适配结论与验收均失效。恢复原文件和原设备后复验，保留前次整改。独立复核过期及租赁能力过期分别被拒。未将受限资料交给下一客户。未测异地真实分发许可。
- **售后与资金。** 非本人绑定、错项目、错商品、篡改 SKU 映射、越权退款均拒绝。技能工单不能直接退费。已激活技能进入 D10 人工审核，复验通过后测试审核员驳回技能退款，退款请求表未新增。现场服务延误另建工单，建议退 100 分，复核应退后再独立登记和复核实退。客户回读两张工单。
- **退押与结算。** 同类凭证换大小写、加空格重提及自审被拒。5000 分应退押不能再多退押 1 分，也不能挪作普通实退 1 分。正常返库对照组在实退前保持待核。实退后报价、逐行及订单均核平。故障组押金已全退，争议仍保留。无扣损决定，未从押金擅自扣费。

## 二、原计划批次与 A1–A7

| 批次 | 验收与判定 | 可复核依据 |
|---|---|---|
| 0 基线 | SC3 支付控制器调用已带 Request，保留 409 与未收款、原占用断言。七组结果逐字段核对。测试库只读检查五类疑点均为 0，业务样本为空。正式数据量、待核金额与历史责任人未知。 | [SC3](../qa/core-joint/sc3.json) · [历史检查](../qa/core-joint/history.jsonl) · [逐项核对脚本](../qa/core-joint/verify.py) |
| 1 P0 交易 | A1 未收款或缺交接不能完成。取消后到账不重占，重复完成只释放一次。覆盖改价拒绝、议价客户及有效期、重提和库存回滚。 | [普通订单交付](skill-dev-step20.md) · [跨角色 HTTP](../qa/core-joint/http.log) · [并发](../qa/core-review/mysql-race-result.txt) · [仓储测试](../qa/core-review/local-tests.json) |
| 2 P0 资金与实物 | A2 应退与实退分开，100−5−20=75 元，追加调整后核销 70 元，尾差分摊 209 分。A3 两台重损两工单，修复后可租 2、维保和锁定均 0。A4 调换子单顺序仍只计进行中 1 次。A5 空 SN 拒绝使用中，分批交接、归还及押金独立验证。 | [A1–A7 结果](../qa/skill-p2/after.json) · [商家套件](../qa/core-review/backend-tests.txt) · [订单断言](../my-bagisto-store/packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php) |
| 3 P1 需求与履约 | A6 城市、日期、人数、数量、预算有建议，未确认事实为空。两轮修改、客户拒绝建议、指派、承接拒绝及替代、改期重报、过期释放和消费者恢复均有验证。双向抢档均只有一方占用。 | [P1 交付](skill-dev-step21.md) · [首次受理与分派](../qa/core-joint/http.log) · [积压与重放](../qa/scene-p1/operations.log) · [普通先占](../qa/core-joint/race.log) · [场景先占](../qa/core-joint/race-reverse.log) |
| 4 P2 技能 | A7 开发者无 DID 为 needs_confirmation，换哈希降为 unverified。开发者门户、内部登记、独立审核、资格、手工交付、熔断、撤回、重复回执及 1199/1200 秒试用边界已有证据。本轮补上场景转单至技能工单。 | [P2 交付](skill-dev-step22.md) · [平台测试](../qa/skill-p2/full.log) · [回环 HTTP](../qa/skill-p2/agent-http.log) · [单机验收单](../qa/skill-p2/single-device.md) |

**复用证据的理由。** [核对程序](../qa/core-joint/verify.py)重算了 P2 的 18 份证据摘要，按 P1、P2、本轮清单核对前后版本，覆盖 121 个不同的当前文件。P0 原始结果由 A1–A5 后续断言及本次 HTTP 复跑交叉验证。既有 Laravel 264 项 1610 断言、设备端 unittest 报告 Ran 157 / skipped=1、Agent 回环 4 个判定、前端 62 项均为历史批次结果。未改动的 Agent 和整套技能平台不重复跑。批次间存在重叠，不相加。

## 三、按同一批需求核账

以下均为测试样本。上海时间 10 月 20 日受理的两条分支是同一周的两个独立场景。11 月 1 日的下一笔作为另一个样本单列。工作台提供按需求去重的当前累计数，以下周口径由本次需求号和记录时间限定。

| 负责人 | 可复核结果 | 仍需现实记录 |
|---|---|---|
| 财务与工程 | 两笔报价与逐行、报价与拆单差额均为 0 分。两笔均无重复入账，实际退款 2/2 有独立复核凭证。普通订单 A1 无依据完结被拒，A2 总分一致。 | 银行、支付网关、真实退押、资金出账与生产历史均未测。 |
| 履约与客服 | 双向抢占重复占用 0/2。两台重损无孤立维保，混合订单无重复主状态。晚归损坏 1/1 有责任人与升级记录。项目初验 1/2，复验后 2/2，服务和技能工单处理 2/2，设备争议待办另有 1 项未结。 | 物流、实体 SN、维修结果、责任裁定与真实签收未测。 |
| 运营 | 两笔有效需求 2 → 联系 2 → 报价 2 → 收款 2 → 验收 2。每笔模拟首联 5 分钟，报价和收款同一测试时刻，验收在 11 月 1 日 18:00。下一笔为 1 → 1 → 1 → 0 → 0，只演练到预留。另有拒绝承接案例，固件不兼容转候选替换，未计入这两笔。 | 冻结时钟不能推算实际 SLA 与转化率。无付费客户样本。 |
| 项目负责人 | 缺设备实收 288.53 元含押金 50 元，退押 50 元，现金净额 238.53 元。自带设备实收 18.91 元，实退 1 元，净额 17.91 元。 | 设备供应、开发、运输、现场人工及售后实际成本逐项待补。承接报价不能直接计作成本，利润未测。复用按 30 分钟与 10 分钟演示记录，差 20 分钟仅为模拟输入，实际节省工时未测。 |

## 四、本轮改动与测试边界

[22 个文件及改前改后摘要](../qa/core-joint/changes.json) · [语法检查](../qa/core-joint/lint.log) · [后台路由](../qa/core-joint/routes.log)

- 项目服务和管理端表单改为选择同批实物。保留逐批时间、附件、操作人、争议与客户可见返库时间。两套排期守卫分别检查缓冲、单台归还和维护状态。新增[返库字段](../qa/core-joint/migration.log)与[退款中押金分项](../qa/core-joint/deposit-migration.log)，均可空，未重写历史数据。
- 同项目同类凭证写入去重，普通退款与退押分开核对。财务区展示项目现金、逐行与订单差额、争议及待核状态。技能售后对实际 simple/virtual 拆单核对原报价行、映射、版本和归属，兼容历史 downloadable 记录。运营台以实际联系活动和时钟去重，过期临时占用不再算在有效预留中。
- [联合演练](../qa/core-joint/trace.json)为 4 个初始化用例及 2 条联合用例，使用实际业务服务、订单仓储、技能控制器和文件流。主体来自隔离测试身份，承接由运营代录。没有在浏览器连续点击全流程。自有设备采用测试专用费用政策，沿用现场服务模板，任务记录不能证明运输过客户设备。
- [HTTP 路由](../qa/core-joint/http.log)7 项 195 断言，含客户、商家、管理员和财务。返库路由从已签收夹具开始，单独验证后台页面、剩余设备、错误重提、同人复核拒绝。[最终复测](../qa/core-joint/http-final.log)1 项 24 断言与前者重叠。最初将商城访客请求和后台渲染放在同一个测试容器导致主题资源清单串用。改为后台独立初始化，访客入口由 SceneP1HttpTest 验证。
- [场景工作流](../qa/core-joint/workflow.json)156 项和 [SC3](../qa/core-joint/sc3.json)37 项通过。旧售后夹具缺少订单模型映射与收款关系，本轮补齐，保留未核销拒绝及双人复核后受理断言。两组 SQLite 事务层级均回到 0。独立 MySQL 的抢档使用真实普通出库和场景保护方法加隔离预留写入，完整预留和转单由 SQLite 验证。
- [前端逻辑](../qa/core-joint/frontend.log)11 项及 [H5、微信小程序编译](../qa/core-joint/build.log)通过。未做微信真机、完整浏览器人工走查或现场网络测试。[契约](../qa/core-joint/contract.log)和[数据检查](../qa/core-joint/preflight.log)通过。[清理记录](../qa/core-joint/cleanup.log)按项目、需求、预留、商务凭证顺序均为零。临时实例已关闭，测试库保留增量结构。

## 五、正式试点放行清单

[测试库准入快照](../qa/core-joint/readiness.json)显示仅受理开启，报价、预留、转单、项目操作和消费未开启。日历与商务政策未生效，扫描器未配置，已核实设备为 0，两个心跳未知。历史消费演练不能替代持续在线证明。生产环境未读取。

- [ ] 运营签署一笔民用场景需求，记录联系人、验收人、站点、电源与安全边界。核准日历、商务政策、押金和争议处理规则，确认供给、责任人、替代方案、设备与人员班次。
- [ ] 工程先只读核查生产五类异常，记录单据、金额或数量、责任人与处理结果。评审各批次迁移和回退，核对扫描、私有附件、调度、消费者、失败重放、角色隔离。准备独立满盘测试卷补验 ENOSPC，当前仍跳过。
- [ ] 交付负责人获取单机使用许可、原生静态回播包与分发许可。冻结具体设备 DID、SN、包哈希、版本、SDK 和固件。分别留开发者自测、独立复核、真机 Agent 回执、异常恢复与客户签字。真机状态 HARDWARE_UNVERIFIED。遵守 ADR-0002 冻结边界。
- [ ] 财务按真实流水双人复核，核对逐行收入、退押、扣费、退款回执、商家确认和付款。争议未清先暂缓，实际成本缺项不报利润。微信商户、真实支付及外部传输均待授权和环境。
- [ ] 在真实客户端按获批开关小范围复验。验收后对同批需求按周列分子、分母、耗时及逐单失单原因。下一单重核授权和档期，记录实际工时，再决定是否扩展。

## 六、复验和回退

仓库根目录可直接运行。核对程序只读归档结果，重新执行的用例输出到终端，不覆盖本次证据。

~~~powershell
python -X utf8 qa/core-joint/verify.py
php -d extension=pdo_sqlite tools/tests/scene-sc3.php --joint
php -d extension=pdo_sqlite tools/tests/scene-workflow.php
php -d extension=pdo_sqlite tools/tests/scene-sc3.php
node --test tools/tests/scene-project-recovery.test.mjs tools/tests/config-consistency.test.mjs
~~~

以下依赖已准备的回环独立测试库。必须先核实实际连接为 summon_mecha_step10_test。禁止对业务库初始化、清表或填充。

~~~powershell
$env:APP_ENV='testing'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='33427'
$env:DB_DATABASE='summon_mecha_step10_test'
Push-Location my-bagisto-store
php artisan migrate:status
php artisan scenes:operations --metrics
php artisan test packages/Webkul/Shop/tests/Feature/SceneJointHttpTest.php packages/Webkul/Shop/tests/Feature/SceneP1HttpTest.php packages/Webkul/Shop/tests/Feature/CoreOrderProofTest.php
php ../qa/scene-p1/mysql-race.php
$env:P1_SCENE_FIRST='1'
php ../qa/scene-p1/mysql-race.php
Remove-Item Env:P1_SCENE_FIRST
php artisan ecosystem:contract-check
php artisan ecosystem:data-preflight
Pop-Location
~~~

**暂停与回退。** 若发生重复收退、错放设备、错误完结或验证升级，先停相关写入口与消费，保留查询和人工工单。核对项目、实物、凭证及任务号，使用冲正或补偿记录。历史逐台返库和退押分项应永久保留。旧版本无法识别部分返库，回退后不能直接恢复写入。沿用各批次交付文档的开关和备份，本轮未改部署开关、未执行生产迁移、未提交或推送。

本机代码回退示例仅在独立核对变更后执行。先验证所有路径及摘要，遇后续编辑立即停止。新增文件需按清单另行隔离，保留两份迁移和数据库事实。不得整树覆盖。

~~~powershell
$items = Get-Content qa/core-joint/changes.json -Raw -Encoding utf8 | ConvertFrom-Json
foreach ($item in $items) {
    if ((Get-FileHash -LiteralPath $item.path).Hash -ne $item.sha256) { throw $item.path }
    if (!$item.new) {
        $before = Join-Path '.claude/backup/joint-20261229' $item.path
        if ((Get-FileHash -LiteralPath $before).Hash -ne $item.before_sha256) { throw $before }
    }
}
foreach ($item in $items | Where-Object { !$_.new }) {
    Copy-Item -LiteralPath (Join-Path '.claude/backup/joint-20261229' $item.path) -Destination $item.path
}
~~~
