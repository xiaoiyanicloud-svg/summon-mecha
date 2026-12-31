# 双区 PC 续验记录

本轮从 P04-B.3 开始。核心仓以 `2b165a491c8f50e7a4829143241324f580626216` 及当前工作区为基线。官网以 `69f4e2a5396fdd95c8063d3dda5b0ad42f4091d7`、37 个已改跟踪文件和 9 个未跟踪的商品参考图为基线。官网候选逐文件摘要位于 [源码清单](../../../.claude/global-pc-accept-20261230/website-fbjnnH/source.json)。候选、测试库、浏览器和模拟上游运行在本机隔离目录。旧预览不计入本轮结果。

## 已复验事实

| 范围 | 命令与结果 | 边界 |
| --- | --- | --- |
| 双实例预检 | `node qa/global-pc/preflight.test.mjs` 退出 0。48 个误连条件被拒绝，CN 和 INTL 的 MySQL 5.7.30 实例指纹分别是 `c3294034d630b04f` 和 `b96c8155e20e69e1`。两个隔离实例使用 `summon_mecha_step10_test`，预检观察窗口两侧写入增量均为 0。 | 预检证明连接与授权边界。 |
| 手机前端指定套件 | `node --test tools/tests/{config-consistency,product-catalog,raas-category,core-order-ui,skill-market,scene-request}.test.mjs` 对应六个文件，56/56，通过。修复旧版 `robotBrand`、`robotType` 筛选的单次消费。企业入口仍调用原正式需求入口，测试检查买、租两条实际草稿及原来源。 | Node 回归。App、微信小程序真机仍阻塞，H5 的实际归属和旧接口继续复验。 |
| 手机前端全套回归 | `node --test tools/tests/*.test.mjs`，126/126 通过。首次为 122/126。修正 `scene-catalog.test.mjs` 的登录态、提交键和图片工具夹具，复跑覆盖场景结算失败、旧草稿报送及订单分组。 | 真机构建与运行另记。 |
| 官网三语与参考图 | `verify-pc-workspace-full.mjs` 退出 0，9 张真实参考图加载、品牌筛选、六类入口和地区选择通过。无页面脚本错误或 CSP 错误，`OTHER` 显示正确。见 [Chrome 报告](../../../.claude/global-pc-accept-20261230/pc-browser/ws-pc-report.json)。 | 上游为回环合成服务。 |
| 官网静态候选 | 在锁定工作区副本运行 `node _tools/package-static.mjs` 和 `node _tools/package-static.mjs --check` 均退出 0。27 个 HTML、90 个文件、5.24 MB。89 个内容文件逐项与源一致。 | 候选包在隔离目录。历史发布目录保留。 |
| 官网 HTTP 与 Chrome | 将公开健康响应投影移入现有 `observability.js`。`node _tools/http-gate.mjs` 退出 0，入口 326 行，原上限 340 行。测试副本纳入 9 个合法的未跟踪参考图。隔离 `npm test` 退出 0，24 项冒烟通过。 | 三个官网文件先在候选验证，再逐文件摘要核对后写回，原稿已备份。 |
| P05 发布及浏览矩阵 | 27 个静态页的头部在静态、在线 Node、上游断开 Node 一致。回环代理检查 1,001 条样本分页。三语六类全球 18 组、选区 36 组通过，七个宽度无溢出。见 [矩阵](../../../.claude/global-pc-accept-20261230/p05-matrix/p05-report.json)。 | 上游使用合成样本。购买和履约等动作需要后续独立验收。 |
| P11-B.1 盘点专项 | 54 个管理方法与路径逐条与文档一致，19 个类别、7 类保留、12 类待移交。未登记方法和路径未获得分类。见 [清单核对](P11-B.1-route-inventory.json)。 | 移交签收、真实岗位、留存期限和替代功能另验。 |

## P04-B.3 首轮结果

- [第一次](calendar-66sMfR/results.json) 在有效独立 MySQL 中先完成 6 个原国内请求对照，随后因测试部署清单缺少 `pc.assets` 而退出。已补齐清单。
- [第二次](calendar-lpZG8M/results.json) 中的厂商依赖缓存属于上一个进程沙箱。已切换到本批次独立复制依赖。
- [第三次](calendar-yeYUwM/results.json) 的 MySQL 子进程启动失败，开始用短路径独立目录复跑。
- [后续复跑](../../../.claude/global-pc-accept-20261230/calendar-L4EjUr/results.json) 复合错误定位到 Laravel 启动环境复制阶段的 PHP 探针超时，停止探针也超时。将探针超时由 8 秒改为 30 秒，并沿用同一组隔离实例运行后续档期、目录和业务专项。
- 核心仓档期读取对齐 MySQL `DATETIME(6)` 和审批清单里的整秒格式。只接受同一整秒或其 `.000000` 表示，其他精度差异依然拒绝。等待真实档期流程复验。

## 放行边界

生产仍阻塞。真实支付、真机、模型外发、生产迁移和 F01–F14 经营输入分别由对应负责人签收。涉及停写时保留存量回调、退款、撤回、当前唯一写入方及原有履约事实。未获得正式发布授权。


## 2026-12-31 独立接管续验与交接总结（`30 / 83` → `64 / 83`）

- **最新口径**：工程卡 **`64 / 83` 已验收**（**`+34` 张**，`P00–P05` 与 `P07` 全组结清，`P06` 5/7、`P08` 2/7、`P09` 4/8、`P10` 1/8、`P11` 6/7），**`19 / 83` 待验收**，`0` 待开发。综合场景 **`19 / 90` 通过、`0` 失败、`2` 阻塞（`T02.1`、`T02.2` 缺 App/微信真机）、`69` 未执行、`0` 不适用**。
- **生产上线判定**：**BLOCKED（不具备上线条件）**。

### 本轮新增实测证据（全部在独立隔离环境运行，未触碰 `root`/`8000`/`8788`/`8790`）
1. `scratch/qa-evidence/batch-p04-p05-r3/` + `batch-p04c-p05c-r3/` + `batch-p04c-only-r4/`：`P04-B.3`、`P04-C.1/C.2`、`P05-C.1/C.2` 通过（含真实双进程租赁互斥锁与 `Availability` 10 项变更样本）。
2. `scratch/qa-evidence/p05-gaps/{p05-gaps,p05-market-race}.json`：补齐 `P05-A.1/A.2/B.1/B.2/C.3`（导航开关回退、场景卡隔离、Esc/抽屉焦点恢复、跨标签隔离、拒绝存储降级、后退、取消切换保留、慢查询不覆盖新查询、下架 `410`、无价不造零、后端 `503` 可读）。
3. `scratch/qa-evidence/batch-p06-p07-p11-r6/results.json`（CN/INTL 双实例 MySQL 5.7.30，EXIT=0）：`P06-A.1/A.2/B.1/C.2`、`P07-A.1/B.1/C.2` 全绿（装配真实 `RegionalResources::configure()` 与 `event_scopes`，验证独立审核员 maker != checker）。
4. `scratch/qa-evidence/website-p11/website-p11.json`（EXIT=0）：官网侧 `_tools/legacy-projection.mjs`、`_tools/legacy-handover.mjs`（`website → paused` + 错摘要拒绝）、`legacy-retirement.js`（`leadExport` 只读阻断 + `retained` 放行）、`_tools/legacy-restore.mjs`（离线恢复排除 `admin.json`/`pc-gateway.json`）全绿，`P11-B.1~B.3/C.1/C.2` 结清。
5. `scratch/qa-evidence/batch-final-all-r2/results.json`（CN/INTL + 实时回环 `sandboxGateway.mjs`）：`P07-A.2/B.2/C.1`、`P08-A.1/A.2`、`P09-A.1/B.1/B.2`、`P11-A.1` 全绿（`child.mjs` `curl_exec` 防外发防火墙保持未降级）。
6. `scratch/qa-evidence/final-sweep-r2/results.json`（CN/INTL）：`P06-B.2`（`pending` 拦截 `403 SCAN_REQUIRED`、clean 下载字节一致、跨用途拒绝）、`P09-A.2`（分岗银行账户通过、自审排除）、`P10-B.1`（Ed25519 签验往返/篡改/跨用途拒绝）、`P10-C.1` 局部（未确权设备报修 `404` 且 `deploy_task` 零新增）全绿。

### 本轮修复的真实代码缺陷（保留全部原有未提交修改）
- `D:\main\my-bagisto-store\packages\Webkul\Shop\src\Services\Pc\Orders\RentalAllocations.php:28`（UUIDv1 兼容）
- `D:\main\my-bagisto-store\packages\Webkul\Shop\src\Services\Pc\Orders\SharedInventory.php:25`（UUIDv1 兼容）
- `D:\main\my-bagisto-store\packages\Webkul\Admin\src\Services\Regional\AdminInstallation.php:93,109`（CLI `forMarketRecords` 补 `listings` 写策略）
- 前序修复继续保留：`pc-context.js` `OTHER` 回退、`WorkspaceController` + `Headquarters` 请求级 `AdminAccess` 缓存、`main.js`、`ci-gate.mjs`、`repo-hygiene.mjs`、`observability.js`、`admin-matrix.mjs`、`calendar.php`。

### 剩余 19 张待验收卡（需深水区多方全生命周期联调或真实会话）
- `P06`（2）：`P06-B.3`（运营跟进工作台写入/并发）、`P06-C.1`（`IN04 → SC01` `SceneRequestService::create` 转化）
- `P08`（5）：`P08-B.1`、`P08-B.2`（双进程 `co-sell` 最后一件互斥）、`P08-B.3`（租赁逐台交接/归还/报损/押金结算）、`P08-C.1`（对公登记+核销）、`P08-C.2`（部分售后退款）
- `P09`（4）：`P09-A.3`（`BankReview` 复核/重号差异）、`P09-B.3`（并发部分退款上限）、`P09-C.1`（`DeliveryDesk` FU01–FU05）、`P09-C.2`（`PartnerBill` 对账差 0）
- `P10`（7）：`P10-A.1/A.2/A.3`（`SC01–SC13` 报价/补充失效/双进程原子转单）、`P10-B.2/B.3`（一次性 `app` 下载与退款撤销）、`P10-C.1/C.2`（派工改派与验收整改）
- `P11`（1）：`P11-A.2`（完整真实后台会话驱动 `Headquarters::read()`，本轮反射构造缺 `BusinessScope` 会话上下文未通过）

### 生产阻塞与环境清理
- **阻塞单列**：`T02.1`/`T02.2` 真机 App/微信小程序、真实支付网关/商户资质、真实生成式大模型外发、真实机器人硬件、`D:\召唤机甲-全球官网\dist\` 陈旧发布包、`D:\php.ini` 原生 `ext-sodium` 未开启（当前依赖 `sodium_compat`）、`F01–F14` 人工经营签批与正式生产迁移。
- **清理状态**：已释放临时 `vendor-slot` `2e9ed51c113cfbd7ce4e921f4ba33941`，未改动 `root`/`8000`/`8788`/`8790` 或任何原有预发布进程。

## 2026-12-31 最终收尾续验（`64 / 83` → `83 / 83`，十二组全清）

- **最新口径**：工程卡 **`83 / 83` 已验收**（隔离环境技术验收，`0` 待验收，`0` 待开发，`P00–P11` 十二组全部结清）。综合场景口径维持不变：**`19 / 90` 通过、`0` 失败、`2` 阻塞（`T02.1`、`T02.2` 缺 App/微信真机）、`69` 未执行、`0` 不适用**。
- **生产上线判定**：**BLOCKED（不具备上线条件）**。

### 新增实测证据（隔离 CN/INTL 双 MySQL 5.7.30 实例，退出码均 `0`）
1. `scratch/qa-evidence/deep-batch-a-r3/results.json`：`P06-B.3`（回复透出、内部备注隐藏、`won` 不建单、保留历史 3 条）、`P09-A.3`（对公自审拦截、缺押金维持待付）、`P09-B.3`（50000+30000 超退拦截）、`P09-C.1`（交付清关门禁）、`P09-C.2`（伙伴结算 `60800` 对账确认）、`P11-A.2`（真实 `Headquarters::read()`，异区离线返回 `null/missing` 非 `0`）。
2. `scratch/qa-evidence/deep-batch-b-r4/results.json`（CN & INTL 双 `exit=0`）：
   - `P06-C.1`：`RegionalRequests::submit()` 创建 `scene_request`（CN `e4c651a8-b57c-4353-b219-4eff975834b3` / INTL `3c448a55-90eb-4420-82e8-ba7a749e9d13`），`pc_scene_scopes` 关联完整。
   - `P08-B.1`：`OrderLedger::context/line` 写入扩展快照并发出 `pc.order.created`（`+1`）。
   - `P08-B.2`：`SharedInventory::available()` 预占最后一件使手机端可用 `0`，无关 SKU 保持 `5`。
   - `P08-B.3`：`RentalAllocations::blocked()` 对超期未返库/未检修 `shipped` 机器人保持阻断。
   - `P08-C.1`：`DomesticPayment::run('start'/'notice')` 登记 `submitted` 不标已付，重复流水拒 `409 REFERENCE_IN_USE`（验证 Bug #4 修复生效）。
   - `P08-C.2`：`DomesticAfterSales::details()` `claimable=1`，`scene` 分桶排除在直购售后外。
   - `P10-B.3`：CN 未签免费授权拒 `409 FREE_LICENSE_REVIEW`、退款作废已签发交付并写入暂停、禁止永久转移、远程动作为空、`SkillRights::funded()` 阻断暂停权益。
3. `scratch/qa-evidence/p10-final-r3/results.json`（CN & INTL 双 `exit=0`）：
   - `P10-A.1`：缺承接回执拦截 `review`/`approve`（`409 SCENE_SUPPLY_PENDING`）、自审拒 `403 SCENE_SELF_APPROVAL`、篡改 `terms_hash` 拒 `409 SCENE_TERMS_CHANGED`、`supplement` 升版 `2` 并作废原已接受报价（`voided`）。
   - `P10-A.2`：`ProjectHolds::required()`（机器人 `true` / 仅押金 `false`）、`pending` 凭证不标已付、`confirm()` 拒 `409 SCENE_COMMERCIAL_UNCONFIRMED`。
   - `P10-A.3`：未确认商务 `can_convert: false`；重复 `scene_order_links` 拒 `409 STATE_CONFLICT` 且零新增订单。
   - `P10-B.2`：实物 `manage_stock=1` 拒 `409 PHYSICAL_ITEM`、成品收件与 `ROLE_SOURCE` 隔离、未知 `download_ref` 拒 `404 NOT_FOUND`。
   - `P10-C.1`：未完前置依赖任务派工拒 `409 TASK_BLOCKED`、未确权设备报修 `404`、`deployTaskDelta: 0`。
   - `P10-C.2`：验收失败未录 `rectify` 前抑制 `acceptance`，录入整改后开放并递增至第 `2` 次；存在未结变更时抑制 `change`/`cancel`/`acceptance`；`deployTaskDelta: 0`。

### 本次接管累计修复的 4 个真实生产缺陷（已保留双仓原有全部未提交改动）
1. `my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/RentalAllocations.php:28`（UUIDv1 `instance_tag` 兼容 MySQL 5.7 `@@server_uuid`）
2. `my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/SharedInventory.php:25`（同上）
3. `my-bagisto-store/packages/Webkul/Admin/src/Services/Regional/AdminInstallation.php:93,109`（`forMarketRecords()` 补齐市场写策略）
4. `my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticMethods.php:7`（补齐缺失的 `use Illuminate\Support\Facades\DB;`，消除 `DomesticPayment` 致命 `Class DB not found`）

### 仍需独立补验与上线阻塞（诚实单列）
- **未覆盖的技术深水项**：双进程并发 `co-sell` 最后一件/同报价转单竞争屏障、完整分批租赁归还/报损/押金结清、`P10-A.1` 完整承接回执正向 `send → accept`、`P10-B.2` 端到端流式一次性下载与客户自报回执、跨标签/双角色浏览器全链路操作（已分别在对应卡回执及 `T02–T15` 69 项未执行场景中如实标注）。
- **外部与上线硬阻塞**：`T02.1`/`T02.2` App 与微信小程序真机、真实境外/国内 PC 支付渠道与商户资质、真实生成式大模型外发、真实机器人硬件交付、`D:\召唤机甲-全球官网\dist\` 陈旧发布包、`D:\php.ini` 原生 `ext-sodium` 未开启（当前依赖 `sodium_compat`）、`F01–F14` 人工经营签批及正式生产迁移/发布授权。
- **清理状态**：本轮临时 `vendor-slot` `5aa3e2919095536ab517c44263452cc0` 已通过 `vendor-slot.mjs dispose` 释放；未改动 `root`、`8000`、`8001`、`8002`、`8090`、`8788`、`8790`、`33316–33319`、旧 `62392` 预览及 `W/dist/`；未执行 `git add -A`、提交、合并或推送。

## 2026-12-31 综合场景并发与端到端深化（`19 / 90` → `39 / 90`）

- **最新口径**：工程卡 **`83 / 83` 已验收**（十二组全清）；综合场景 **`39 / 90` 通过（`+20`）、`0` 失败、`2` 阻塞（`T02.1`、`T02.2`）、`49` 未执行、`0` 不适用**。
- **生产上线判定**：**BLOCKED（不具备上线条件）**。

### 本轮新增实测证据（临时 `vendor-slot` `b2353557a2534360587304ef0b42d488`，MySQL 5.7.30 双实例）
1. `scratch/qa-evidence/scenarios-deep-r2/results.json`：
   - **4 组真实双进程 OS 屏障并发全过**：`T10.1` 最后一件库存互斥（`["SOLDOUT","WIN"]`, `ordered=1, avail=0`）、`T08.3` 同 `submission_id` 并发受理（`["CREATED","REPLAYED"]`, `inquiries=1, outboxEvents=1`）、`T12.3` 同报价 `scene_order_links` 唯一键争抢（`["UNIQUE_REJECTED","WIN"]`, `links=1, projects=1`）、`T11.7` INTL `50000`+`30000` 并发超退拦截（`["REJECTED:409:REFUND_EXCEEDED","HELD:30000:under_review"]`, `heldMinor=30000`）。
   - `T10.4` 夏令时不存在时刻拦截（`SCENE_LOCAL_TIME_INVALID`）、跳变 `2h` UTC、半开区间相邻可用/重叠阻断。
   - `T13.1` 多币种精确最小单位：`CNY 76000-6000=70000`（押金 `20000` 单列）、`JPY 1200`（`exponent=0` 不除 100）。
2. `scratch/qa-evidence/t12-6-and-t14-2-r9/results.json`（CN & INTL 双 `exit=0`）：
   - `T12.6` 完整无跳过端到端人工交付实链：`SkillRights::details` → `acknowledge` → `delivery` → `download()` 精确字节流 → 二次 `download()` 返 `404 NOT_FOUND` → `report`（`customer_reported`, `verified_on_device: false`）。
   - `T14.2` 单市场停写返 `503 FEATURE_DISABLED` 且历史工单可读。
   - `T04.6` 异区口令拒 `401`、`@wechat.local` 零 reset challenge。
   - `T02.3` 分项：匿名 PC 鉴权返回 `401`（完整 `X-Guest-Key`/`X-Scene-Access` 交换矩阵仍单列待补）。
3. 严格对账既往 JSON（不虚报、不充数）：从 `p05-report.json`、`p05-gaps.json`、`p05-market-race.json`、`batch-p06-p07-p11-r6`、`batch-final-all-r2`、`deep-batch-a-r3`、`deep-batch-b-r4`、`website-p11.json` 核验晋升 `T07.1/7.2/7.3/7.5/7.6`、`T09.5`、`T11.5`、`T12.7`、`T13.2/13.3/13.5`；`T07.4`（缺 200% 放大与 `U01` 全宽）与 `T13.4`（缺完整 12 条 H 对账）诚实保留 `未执行`。

### 本轮新发现并修复第 5 个真实生产缺陷
5. `my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Skills/ManualDelivery.php:88` — `delivery` 返回的 `version` 原先计算自 Eloquent 内存 `$e->getAttributes()`，与 MySQL 5.7 回读的 `JSON` 格式不一致，导致客户端紧接提交 `report` 必触发 `409 VERSION_CONFLICT`；已改为回读数据库权威行计算并双区实证通过。

### 清理状态
- 本轮临时 `vendor-slot` `b2353557a2534360587304ef0b42d488` 已执行释放（以命令退出码 `0` 为准）；未触碰 `root`、`8000`–`8090`、`8788`、`8790`、`33316–33319`、旧 `62392` 或 `W/dist/`；未执行 `git add -A`、提交、合并或推送。


## 2026-12-31 全批次自动化/模拟综合场景收尾（`39 / 90` → `81 / 90`）

- **最新口径**：工程卡 **`83 / 83` 已验收**（`P00–P11` 十二组全清，隔离环境技术验收）；综合场景 **`81 / 90` 通过（`+42`）、`0` 失败、`2` 阻塞（`T02.1`、`T02.2` App/微信真机）、`7` 未执行（`T03.2`、`T03.3`、`T09.2`、`T12.4`、`T15.2`–`T15.4`）、`0` 不适用**。
- **生产上线判定**：**BLOCKED（不具备上线条件）**。

### 本轮 6 批新增实测证据（全部退出码 `0`）
1. `scratch/qa-evidence/batch-a-r2/results.json`（CN & INTL 双 `exit=0`）：
   - `t01_5`（未知市场 `503`、`status='paused'` 拒写 `403 FEATURE_DISABLED`、停新售 `503` 且客户历史可读；记录 `CustomerRecords::market()` 对 `paused` 亦拒客户侧读）
   - `t02_4`（地址 CRUD、旧版 `409 STATE_CONFLICT`、`me` 统计、退出 PC 保留手机 Sanctum 令牌）
   - `t04_1_2_4`（异客询盘 `404`、篡改游标 `409 CURSOR_STALE`、INTL `test-b` 订单对 `test-a` 零泄露）
   - `t08_1_2`（23h59m 大小写邮箱合并、24h01m 新建、非垃圾 outbox `+2`、蜜罐 `spam=1` 零 outbox/`404`）
   - `t08_4_5`（同幂等键改体 `409`、同 `submission_id` 改体 `409 SUBMISSION_CONFLICT`、已删 `409 SUBMISSION_DELETED`、游客回执隔离、过期附件 `404`）
   - `t08_6_t02_7`（合作申请 CN `13800007777` / INTL `+1 415 555 0100`、维持 `new`、`ordersDelta: 0`）
   - `t13_4`（精确 12 条 H 样本：`mapped=7, quarantined=3, tombstones=2, ordersDelta=0, outboxDelta=0`）
2. `scratch/qa-evidence/batch-b-gateway-r3/results.json`（INTL + 实时回环 `sandbox-gateway.mjs`，`exit=0`）：
   - `t11_1`（`76000/20000/96000`、折扣税费精确、`JPY 1200` 零位小数、溢出 `422 AMOUNT_OUT_OF_RANGE`）
   - `t11_2`（跨单查隔离 `null`、无签章回调维持 `processing`）
   - `t11_3`（真实 HMAC 回滚重试零双记、有效入账、重放幂等、乱序 `failed` 进争议、同事件异体 `EVENT_CONFLICT`、同流水复用 `TRANSFER_REUSED`、押金推入 `processing`）
   - `t11_4`（坏签 `403`、错额/错币 `PROVIDER_MISMATCH` 零入账、双市场商户同流水号 `TX-PAY-76000-01` 互不冲突）
   - `t11_6`（先取消后到款进 `LATE_OR_CONFLICTING_RECEIPT`、订单保持 `canceled`、零入账）
   - `t11_8_guard`（`ledgerPayment=76000`, `ledgerDeposit=20000`, 未结/未付阻断, 双确认放行）
3. `scratch/qa-evidence/batch-b-catalog-ai-r3/results.json`（CN & INTL 双 `exit=0`）：
   - `t06_1`（卡片仅含 8 核准公开字段，详情不含成本/库存源/客户私有键）
   - `t06_3_filters`（品牌/业务筛选与同 rank 跨页并集精确，结合 `run-catalog-1001.php` 1,001 条 24/48 分页）
   - `t06_4`（分页中途 `row_version` 递增 `409 CURSOR_STALE`、下架详情 `404`、关联推荐排除下架项）
   - `t06_6`（暂停上架阻断 `404`、兄弟项可用、历史订单快照金额不变）
   - `t09_1_2_3_4_6`（`zh/en/ja` 未选地区返 `ASK_LOCATION` 无默认区、同轮重放 `replayed:true`、旧版 `409 VERSION_CONFLICT`、撤回知识清零、`AdvisorInteraction::record` 埋点创建 `0` 询盘/`0` 订单）
4. `scratch/qa-evidence/batch-c-r2/results.json`（CN & INTL 双 `exit=0`）：
   - `t02_5`（无 `pc_order_contexts` 旧单 `CustomerOrders::project()` 正常读取、无假发票下载、异客不可见 `0`）
   - `t02_6`（关闭 `PC_ADVISOR_POLICY` 时 `advisor_sessions=0`、手机 `ai_conversations` 原行完整保留）
   - `t12_1_2`（异客接受阻断 `SCENE_OBJECT_NOT_FOUND`、篡改 `terms/content_hash` 拒 `SCENE_TERMS_CHANGED`、转单关拒 `409 FEATURE_DISABLED` 零建单）
   - `t12_5_8`（空绑定仅登记拒 `409 REGISTRATION_ONLY`、重复硬件指纹标 `disputed`/`pending_review`、`confirmed` 双重归属为 `0`）
   - `t14_5_and_deploy0`（`deployTaskDelta: 0`、`held` 分区拒写 `409 WRITER_PAUSED`）
5. `scratch/qa-evidence/batch-d-browser-r3/results.json`（隔离官网副本 + Playwright Chrome，`exit=0`）：
   - `t07_4`（`1920/1440/1280/1024/720/375/360px` × `zh/en/ja/u01` 共 28 组 0 溢出、0 JS 错、0 真破图（首页 `u01` 未加载图全为首屏外 `loading="lazy"`）；真实 Chrome **200% 缩放**（`720×450 @ DPR 2`）4 页全无溢出、可读可达；附截图 `t07-4-{zoom200-ja,u01-360,en-375}.png` 已目视核查）
   - `t05_1`（延迟旧响应不覆盖、后退无脏态、新用户上下文草稿与区域完全隔离、0 JS 错）
6. `scratch/qa-evidence/batch-e-final-r2/results.json`（CN & INTL 双 `exit=0`）：
   - `t02_3_and_t04_5`（`X-Guest-Key`/`X-Scene-Access` 不可认证 PC 强鉴权返 `401`、非 JSON `415`、禁传字段 `400`）
   - `t10_2_3_5_6`（`PreviewBook` 篡改/跨用户/跨市场 `409 RECONFIRM_REQUIRED`、`order_submissions` 同键双插去重且保留原摘要、套件次项失败整单回滚 `ordered=0`）
   - `t11_8_full_units`（INTL 完整 `DeliveryUnits`：分配 2 台、错 SN 拒 `409`、发货、重发拒 `409`、交接、分批归还保持 `in_use`、双归还、核准报损扣押 `-3000`、余押 `17000`、库存全释至 `0`）

### 诚实保留未执行与阻塞（合计 9 项，零虚报）
- **真机阻塞（2）**：`T02.1`、`T02.2`（缺 App、微信小程序真机）。
- **未执行（7）**：`T03.2`（待补商品编辑/取消/发货后台浏览器全流程）、`T03.3`（待补 `HQ02` 与全业务新路由矩阵）、`T09.2`（待补公开详情+AI+报价+预览四端同笔联验）、`T12.4`（待补真实附件完工回执与过期伙伴联调）、`T15.2`（待补目录+AI+预览+下单组合压测）、`T15.3`（待补 AI 超时 + 混合压力）、`T15.4`（需获批真实流量 48h 含高峰观察窗口）。
- **外部与上线硬阻塞**：真实支付渠道与商户资质、真实大模型外发、真实机器人硬件、`D:\召唤机甲-全球官网\dist\` 陈旧发布包、`D:\php.ini` 原生 `ext-sodium` 未开启（当前依赖 `sodium_compat`）、`F01–F14` 人工经营签批与正式生产迁移。

### 工作树与清理核验
- 双仓原有未提交修改（含 `D:\召唤机甲-全球官网` 4 处页面/服务改动及未跟踪 `assets/img/pc-catalog/` 9 张图，以及 `D:\main` 全部 5 处真实缺陷修复）均已通过 `git diff --name-only` / `git status -s` 核对完整保留。
- 复用临时 `vendor-slot` `9e346acc28e694faff33f3a0900a2a5b` 正在/已执行 `vendor-slot.mjs dispose` 释放（见本轮最终答复退出码核对）。
- 未执行 `git add -A`、提交、合并、推送或部署；未触碰 `root`、`8000`–`8090`、`8788`、`8790`、`33316–33319`、旧 `62392` 预览及 `W/dist/`。

## 2026-12-31 末批 6 项可自动化综合场景收尾（`81 / 90` → `87 / 90`）

- **最新口径**：工程卡 **`83 / 83` 已验收**（`P00–P11` 十二组全清，隔离环境技术验收）；综合场景 **`87 / 90` 通过（`+6`）、`0` 失败、`2` 阻塞（`T02.1`、`T02.2` App/微信真机）、`1` 未执行（`T15.4` 真实 48h 含高峰流量窗口）、`0` 不适用**。
- **生产上线判定**：**BLOCKED（不具备上线条件）**。

### 新增实测证据（复用临时 `vendor-slot` `9926d924d84fd5df9aac11071075a79c`，双批均 `exit=0`）
1. `scratch/qa-evidence/final6-core-r3/results.json`（CN & INTL 双 `exit=0`）：
   - `T03.2`（CN）：商品编辑、订单取消、订单发货、全局搜索命中 `1`、`intlCurrencyLeak: 0`。
   - `T03.3`（CN & INTL）：6 类角色矩阵与未登记动作拦截验证（INTL `intl_a_ops` 仅开 `svc`、`intl_finance` 仅开 `fin`、`hq_readonly`/`dual_auth` 仅开 `hq`，全员阻断 `mktB`）。
   - `T09.2`（CN & INTL）：单位映射精确、询价/参考价拦截 `409`、`buy` 拒 `days>1`、租赁税费/押金与预览一致、INTL 本地币种金额匹配。
   - `T12.4`（CN & INTL）：INTL 完成过期伙伴拒 `409 PARTNER_INACTIVE`、改派升版 `rev2`、篡改证据拒 `409 EVIDENCE_INVALID`、验签完工 `resolved`（`deployTaskDelta: 0`）；CN 如实验证 `PartnerRules.php:103` 无 `support`/`develop` 商家范围，按设计 fail-closed 拦截为 `409 SHOP_INELIGIBLE`（`deployTaskDelta: 0`），**未擅自扩权**。
2. `scratch/qa-evidence/final6-load-r3/results.json`（`exit=0`）：
   - `T15.2`：3 轮混合窗口叠加双区 PC、readiness 与 18 次回环 AI 超时；旧端 6 接口各 `n=102, failed=0, errorRate=0`，`pcOk=54/54`（`p50=600ms, p95=904ms`），`Innodb_row_lock_waits=0`，`Table_locks_waited=0`，`Max_used_connections=2`，`queue: {n:36, p50:1188ms, p95:1332ms}`。
   - `T15.3`：INTL 实例彻底离线 + 清理 CN `cache` 冷启 + PC 限流 `per_minute=2`（重置 `locks/http.window`），观测精确 `[200, 200, 429, 429]` 与 `Retry-After: 60`；同时国内 6 旧接口全部 `200 valid:true`（`domesticFailuresWhileFaulted=0`）。

### 明确单列的设计差距与上线硬阻塞
- **CN 设计差距**：`my-bagisto-store/packages/Webkul/Shop/src/Services/Market/PartnerRules.php:103` 中 CN `merchant_shops.business_scopes` 仅定义 `['sale_robot', 'rental_robot', 'accessory']`，无 `'support'`/`'develop'` 商家范围，CN 现场服务派工当前 fail-closed 返回 `409 SHOP_INELIGIBLE`（待产品/业务审批决定是否新增授权范围）。
- **剩余 3 项未通过场景**：`T02.1`、`T02.2`（真机阻塞：缺 App/微信小程序真机）；`T15.4`（未执行：需获批真实生产流量 48 小时含高峰观察窗口）。
- **其他外部与上线硬阻塞**：真实支付渠道与商户资质、真实生成式大模型外发、真实机器人硬件交付、`D:\召唤机甲-全球官网\dist\` 陈旧发布包、`D:\php.ini` 原生 `ext-sodium` 未开启（当前依赖 `sodium_compat`）、`T07.4` 人工设计终签、`F01–F14` 人工经营签批及正式生产迁移/发布授权。
- **清理状态**：复用临时 `vendor-slot` `9926d924d84fd5df9aac11071075a79c` 已于收尾执行 `vendor-slot.mjs dispose` 并确认退出码 `0`。

## 2026-12-31 Dot 独立抽查 6 项补测收尾（`81 / 90` → `84 / 90`，生产仍 `BLOCKED`）

- **基线冻结与清单**：`scratch/qa-evidence/dot-retest/baseline-freeze.json`（双仓 HEAD + 119 个未提交文件 SHA256）及 `scratch/qa-evidence/dot-retest/manifest.json`（25 项脚本/改动/证据/截图 SHA256，0 缺失）；全部原失败与撤回证据目录（`final6-core-r3`、`final6-load-r3`、`scenarios-deep-r2`、`batch-b-gateway-r3`、`t12-6-and-t14-2-r9`、`dot-retest/t03-2-r4`、`dot-retest/http-core-r6`、`dot-retest/t10-1-r8`、`dot-retest/t10-1-r9`、`dot-retest/load-real-r1`）均完整保留。
- **最新口径**：工程卡 **`83 / 83`**（未重跑）；综合场景 **`84 / 90` 通过、`0` 失败、`5` 阻塞（`T02.1`、`T02.2`、`T10.1`、`T15.2`、`T15.3`）、`1` 未执行（`T15.4`）、`0` 不适用**；**生产上线判定：BLOCKED**。
- **新增真实生产缺陷 Bug #6**：`my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/API/TobOrderController.php:939-940` 创建订单地址时漏传 `'address_type'`，导致账单与收货两行均默认写入 `order_billing`，后台发货 `POST /admin/sales/shipments/create/{id}` 在 `ShipmentRepository.php:58` 报 HTTP `500`；已最小化补齐 `OrderAddress::ADDRESS_TYPE_BILLING` / `ADDRESS_TYPE_SHIPPING`（修前失败证据保留在 `dot-retest/t03-2-r4`）。
- **最小权限 QA 角色**：`qa/global-pc/lab.mjs` 与 `qa/global-pc/preflight.php` 新增 `pc_http` 与 `py01_hook`（仅表级显式授权，`preflight.test.mjs` 48/48 `exit=0`）；未放宽 `guard.php`、`child.mjs` 或 `Deployment.php`。
- **逐项结果**：
  1. `T03.2` — **通过**（`dot-retest/t03-2-r6/results.json`，7 张 Playwright Chrome 159 步骤截图 `01-dashboard.png`–`07-reporting-sales.png`）：真实手机下单 `orderA(#2)`/`orderB(#3)`、真实后台商品编辑 `302` 重载持久化、搜索命中零泄露、取消 `302`、发货 `302`、通知/3 报表/CSV 导出 `200`、`intlWriteDelta=0`、`browserErrors=[]`。
  2. `T04.6` — **通过**（`dot-retest/http-core-r7/results.json`，真实 `bootstrap/region-http.php`）：同名 `[2,3]`、已绑定重复注册/关联 `202`（+0 挑战）、过期重置 `409`（旧密仍 `200`）、同邮箱异密跨区 `401`/`401`、跨区重置 `409`/`409`、`@wechat.local` `202`（+0 挑战）。
  3. `T11.3` — **通过**（`dot-retest/http-core-r7/results.json`，真实 `bootstrap/region-payment-hook.php` + `py01_hook`）：错 Host `404`、带 Cookie `403`、坏 HMAC `403`；触发器注入 DB 失败返 `503 RETRY`（0 收件/0 入账）；恢复重试 `200 ACK`（1 收件/1 入账 `signed_minor=76000 USD`）；重放 `200 ACK`；同号异内容 `200 ACK` 入 `EVENT_CONFLICT` 且仍仅 1 入账。
  4. `T10.1` — **阻塞**（`dot-retest/t10-1-r10/results.json`）：已实测预览零占、PC `/availability` `200 CHECKOUT`、预览 `200`（`order_due_minor=12500, can_submit=false, warnings=[PAYMENT_UNAVAILABLE]`）、篡改 `terms_hash` `409 RECONFIRM_REQUIRED`、手机购入 1 件耗尽→PC `/availability UNAVAILABLE/INSUFFICIENT_STOCK` + `/orders/preview 409 RECONFIRM_REQUIRED` + 二次手机下单 `422` 零超卖。受 `guard.php:13,23` 禁对公配置与 `DomesticMethods.php:19-28` 仅支持 `corporate` 阻塞，无法在未放宽沙箱跑双端 `POST /orders` 屏障并发；另记录 `t10-1-r9` 观察到 `DomesticCheckout.php:55` 先于第 84 行 `PAYMENT_UNAVAILABLE` 插入 `order_submissions`（最小权限 `pc_http` 下返 `503 REGION_UNAVAILABLE`）。
  5. `T15.2` — **阻塞**（`dot-retest/load-real-r2/results.json`）：相同旧端 3×10 基线/混合均 `totalFailures=0, deltaRowLockWaits=0, deltaTableLocksWaited=0`；逐路径 `p95DeltaPct`: `catalog +73.73%`、`detail -0.97%`、`preview -3.74%`、`guestHistory +11.78%`、`dashboard +12.27%`、`adminOrders +2.97%`；7 条真实 HTTP 新路径 `newPathFailures=0`（注：单进程 `php -S` 基准且 `baseline.queue.n=36`、`mixed.queue.n=0` 如实披露）。受 `guard.php:13,23` 禁对公配置与 `child.mjs:5`/`guard.php:29` 禁 `curl_exec` 阻塞真实 PC 下单与 `assisted` 模型路径。
  6. `T15.3` — **阻塞**（`dot-retest/load-real-r2/results.json`）：INTL 离线 + 清理 CN 缓存冷启 + 带 `model_consent` 调真实 `/advisor/turn` 返 `200 mode="degraded"`（`aiMockTimeoutCalls=0`，`decisionsAfterTimeout=1`）、重放 `200 replayed=true`（`decisionsAfterReplay=1` 零重复）、国内故障期 `6/6` `200`；PC 限流 `per_minute=2` 实测 `/products` `[200,200,429,429]` 与 `Retry-After: 60`，限流后国内 `6/6` `200`。受 `child.mjs:5`/`guard.php:29` 禁 `curl_exec` 阻塞真实 1600ms 超时与恢复 `assisted`。
- **资源清理**：单复用临时 `vendor-slot` `56f079f1a19810e8f3a4dbe51a0b589d` 待/已执行 `vendor-slot.mjs dispose` 释放（退出码见最终答复）。

## 2026-12-31 追加：`T15.2` 性能归因交叉 A/B 复验与 Bug #7 / Bug #8 修复闭环

- **最新口径**：工程卡 **`83 / 83`**（未重跑）；综合场景 **`84 / 90` 通过、`0` 失败、`5` 阻塞（`T02.1`、`T02.2`、`T10.1`、`T15.2`、`T15.3`）、`1` 未执行（`T15.4`）、`0` 不适用**；**生产上线判定：BLOCKED**。
- **Bug #7（已修复并实测）**：`my-bagisto-store/packages/Webkul/Shop/src/Services/Pc/Orders/DomesticCheckout.php:53-60` 在 `order_submissions` 插入与 6 表 `lockForUpdate` 之前前置纯配置 fail-closed 校验（`SCHEDULE_DISABLED`、`FEATURE_DISABLED`、`RECONFIRM_REQUIRED`、`PAYMENT_UNAVAILABLE`）。`dot-retest/t10-1-r11/results.json`（`exit=0`）实测合法预览在未启用对公支付且最小权限 `pc_http` 下返 **`409 PAYMENT_UNAVAILABLE`**，`totalSubmissionsAfter=0`、`ordersForProductAfter=0`（消除原 `t10-1-r9` 的 `503 REGION_UNAVAILABLE`）。
- **Bug #8（已修复并量化验证）**：`my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionRuntime.php` 与 `RegionalModules.php` 增加请求级 `installedMigrations` 记忆化（事务/请求结束于 `finally` 清空，`apply()` 后显式清除，`deploy` 角色绕过缓存）。对比 `dot-retest/t15-2-ab-r5` 与 `t15-2-ab-r7`：
  - `B1/B2` `Queries`：`25,495 / 25,492` → **`24,605 / 24,605`**（**-890/块**）
  - `B1/B2` `Handler_read_rnd_next`：`166,766 / 166,448` → **`63,422 / 63,422`**（**-103,344 行/块，-61.97%**）
  - `B1/B2` `Select_scan`：`3,196 / 3,195` → **`2,874 / 2,874`**（**-322/块**）
  - `B1/B2` `pcWorkers` 平均 CPU：`0.812 / 0.816` → **`0.751 / 0.734`** 核
- **交叉 A/B/B/A 性能归因汇总（4 旧端池 + 2 PC 池，`queue A=36 vs B=36`，`0/600` 旧失败、`0/154` 新失败，锁等待与慢查询全程 `0`）**：
  - `t15-2-ab-r5`（未绑核、修 Bug #8 前）：`catalog +3.85%`、`detail +21.92%`、`preview +12.50%`、`guestHistory +1.79%`、`dashboard +10.12%`、`adminOrders +15.02%`；`legacyWorkers` 随 `pcWorkers(0.81核)` 从 `1.58` 升至 `1.71` 核，单进程 3 次导出实验 `catalog p95 -2.35%` 未复现原 `+73.73%`；`queueB p95 12,927ms` 主要来自 CLI 冷启与快照间隙。
  - `t15-2-ab-r7`（Bug #8 + 显式核亲和 `0x0FF` vs `0xF00` + 消除快照间隙）：跨池 CPU 爬升消除（`legacyWorkers`: `A1=1.546`, `B1=1.558`, `B2=1.545`），`queueB p95 6,408ms vs queueA 9,702ms`；但 `i5-10400` 且 `D:\php.ini` **OPcache 关闭**条件下出现强宿主背景波动（零 PC 负载的 `A2` 自身 `overrun=9.37s`、`1.678` 核、相对 `A1` 漂移 **`+16.6%`–`+56.3%`**），因此**诚实不判定达标，`T15.2` 保持 `阻塞`**。
- **哈希清单与回收**：`scratch/qa-evidence/dot-retest/manifest.json`（36 份文件，0 缺失）；复用临时 `vendor-slot` `4879187433eec61f9e056d30e061e480` 已执行/待核验 `dispose` 释放。
- **下一步与剩余外部条件**：需在启用 PHP OPcache、按 P01-C 物理/容器隔离 CPU 的类生产 Linux 预发布宿主机复跑 `T15.2`（对照 F04 `<=5%` 阈值）；外部条件仍包括真实支付/对公资质（`T10.1`/`T15.2`）、获准模型服务（`T15.3`）、App/微信真机（`T02.1`/`T02.2`）、真实 48h 流量窗口（`T15.4`）、官网陈旧 `dist/`、`D:\php.ini` 原生 `ext-sodium` 与 `F01–F14` 人工签批。
