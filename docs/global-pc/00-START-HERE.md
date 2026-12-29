# 00｜召唤机甲双区 PC 工程交接入口

**00 接手入口** · [01 产品](./01-PRODUCT-SPEC.md) · [02 数据](./02-ARCHITECTURE-DATABASE.md) · [03 接口](./03-API-CONTRACT.md) · [04 页面](./04-PC-UI-SPEC.md) · [05 任务](./05-ENGINEERING-TASKS.md) · [06 验收](./06-ACCEPTANCE-PROGRESS.md) · [总计划](../global-pc-dual-region-implementation-plan.md#approved-decisions)

**2026-12-29 · 总计划 v1.1 配套 · 文档交付 · 未授权开发**

> 先看[当前进度](./06-ACCEPTANCE-PROGRESS.md#board)。初始状态为 12 个阶段均未启动，业务测试尚未执行。负责人已确认 D01–D09 的 A 方案，未授权开始编码、构建、跑测试、连库、操作服务、采购、提交、推送或部署。后续按负责人新指令决定可执行范围。不能从任务卡推断授权。

## 1. 在五分钟内找到起点

1. 确认手中有两份源码、[总计划](../global-pc-dual-region-implementation-plan.md) 和本目录全部七份文件。跨机器先映射下表路径。若只有其中一个仓库，标注另一端未核实，不宣布完成双仓联调。
2. 按两仓要求读取协作说明，再读总计划第 8.1、8.2 节。区分已定原则与尚缺的市场、资质、人员、费用等真实资料。查本页末尾的关键文件摘要，发现偏差先定位差异。
3. 查 06 的当前卡、上轮证据和阻塞项。按 05 中相同卡号核对前置条件、改动范围、验收及退回动作。首次获准开发时从 **P00-A.1** 开始。顺序为 P00-A → P00-C → P00-B。预检未过前不使用会启动框架、访问数据库或改写文件的验收工具。
4. 只读时可以输出差异、疑点和建议。获准实施某张卡后先确定旧行为、补失败样例、完成该卡最小修改、做适用回归和回退验证。未授权的下一阶段不自动启动。
5. 在授权范围内将进度写回 06。若只能读，返回同格式交接记录供负责人保存。可独立完成的技术核验由团队执行，无需让负责人决定表名或方法名。

### 两仓路径字典

| 简称 | 本机位置 | 在其他机器上如何定位 |
| --- | --- | --- |
| M | [D:/main](D:/main) | 含 `pages.json`、`manifest.json`、`utils` 和 `my-bagisto-store` 的核心仓库 |
| B | [主后端](D:/main/my-bagisto-store) | `M/my-bagisto-store`。PHP 项目，`composer.json` 声明 PHP ^8.2、Laravel ^11.0。实际安装版本待核验 |
| K | [Bagisto 包](D:/main/my-bagisto-store/packages/Webkul) | `B/packages/Webkul`，含 Core、Admin、Shop、Product、Sales、User 等 |
| S | [商城与业务](D:/main/my-bagisto-store/packages/Webkul/Shop/src) | `K/Shop/src`。路由、控制器、服务、事件、模型、迁移 |
| A | [管理端](D:/main/my-bagisto-store/packages/Webkul/Admin/src) | `K/Admin/src`。Blade/Vue、DataGrid、ACL、报表 |
| W | [D:/召唤机甲-全球官网](D:/召唤机甲-全球官网) | 含三语站、`server/index.js`、`_tools` 的独立仓库。`package.json` 声明 Node >=18，实际版本待核验 |

文内路径 `S/Routes/api.php` 等按此表展开。目录内使用相对链接便于迁移。W 与 M 不必在同一磁盘，测试时不要误用历史集成目录、备份、构建产物或旧克隆。仅凭本地文档不能推断远端已包含这些文件。

### 阅读顺序和约束

- M 先读 [AGENTS.md](D:/main/AGENTS.md) → [CLAUDE.md](D:/main/CLAUDE.md) → [生态交接](D:/main/docs/ecosystem/HANDOFF.md) → [项目手册](D:/main/docs/ai-project-brief.md) → 当前任务相关证据、[技能设备交接](D:/main/docs/skill-dev-step10-agent-delivery.md) 与 [ADR-0002](D:/main/docs/adr/ADR-0002-freeze-universal-motion-compiler.md)。仅按本机约定读取项目背景，不纳入私人资料。历史文档中的提交和测试结果仅代表当时状态。
- W 先读 [官网协作要求](D:/召唤机甲-全球官网/AGENTS.md) 和 [README](D:/召唤机甲-全球官网/README.md)。涉及小召按 [START](D:/召唤机甲-全球官网/docs/xiaozhao/START.md) → [rules](D:/召唤机甲-全球官网/docs/xiaozhao/rules.md) → [progress 顶部](D:/召唤机甲-全球官网/docs/xiaozhao/progress.md) 定位当前卡。旧小召 58 张卡的历史记录不作为双区验收。官网卡遵循其单卡、三语、隔离数据及证据规则。
- 两仓联动时先写清接口契约和相同合成样本，再分别实施同一任务的 M 端与 W 端，按各自仓库的授权、提交与发布边界交接。只获 W 的授权时，不顺手修改 M 或本进度表。用 06 的回执说明另一端尚缺哪些能力。

## 2. 按职责选择文档

| 接手目标 | 主文档 | 还需核对 |
| --- | --- | --- |
| 了解业务、六项入口、角色、未开通时的行为 | [01 产品规格](./01-PRODUCT-SPEC.md) | 总计划 E01–E16、D01–D09、F01–F14 |
| 连接、数据库、权限、事务、消息、历史迁移 | [02 架构与数据字典](./02-ARCHITECTURE-DATABASE.md) | 03 的公开字段与 06 的并发、错区、回退验证 |
| 前后端协议、身份、命令、错误与示例 | [03 接口契约](./03-API-CONTRACT.md) | 01 的业务语义、02 的数据所有者 |
| 站点结构、宽屏布局、后台、三语和收录 | [04 页面设计](./04-PC-UI-SPEC.md) | 03 的交互数据与 06 的截图和 URL 检查 |
| 分派一张可单独交付的任务 | [05 开发任务](./05-ENGINEERING-TASKS.md) | 06 的当前卡和所需验收项 |
| 确认上一轮是否完成、如何验收或回退 | [06 验收与进度](./06-ACCEPTANCE-PROGRESS.md) | 05 的任务出口、总计划第 7 节 |

### 按一条业务从头查到尾

本次交接共 12 个阶段、36 个任务组、83 张工程卡。03 收录 98 组拟议接口，共 123 个方法与路径组合，旧接口单列。06 有 15 组、90 个验收场景，具体条件分别断言。这些是范围清单，不能据此计算软件完成率。

| 要接手的链路 | 先查接口与页面 | 实施顺序与关键验证 |
| --- | --- | --- |
| 双运行区与后台授权 | [市场和后台](./03-API-CONTRACT.md#region-api) · [U01–U07](./04-PC-UI-SPEC.md#admin-ui) | [P00](./05-ENGINEERING-TASKS.md#p00) → P01 → P02。先查 [隔离预检](./06-ACCEPTANCE-PROGRESS.md#preflight)，再测 [同号冲突](./06-ACCEPTANCE-PROGRESS.md#t04) 与 [撤权](./06-ACCEPTANCE-PROGRESS.md#t05) |
| 商品、定价和六入口 | [目录](./03-API-CONTRACT.md#catalog-api) · [六项服务](./04-PC-UI-SPEC.md#flows) | [P03](./05-ENGINEERING-TASKS.md#p03) → P04 → P05。[全量目录](./06-ACCEPTANCE-PROGRESS.md#t06)、[36 个入口组合](./06-ACCEPTANCE-PROGRESS.md#t07) |
| 账号和询盘 | [账户与受理](./03-API-CONTRACT.md#customer-api) · [客户界面](./04-PC-UI-SPEC.md#business-ui) | [P06](./05-ENGINEERING-TASKS.md#p06) → P08 共享资产复验、P11 历史移交。检查 [旧三端](./06-ACCEPTANCE-PROGRESS.md#t02) 和 [受理去重](./06-ACCEPTANCE-PROGRESS.md#t08) |
| 小召 | [会话与工具](./03-API-CONTRACT.md#advisor-api) · [资格规则](./01-PRODUCT-SPEC.md#availability) | P04 → P06 → [P07](./05-ENGINEERING-TASKS.md#p07)。用 [同版证据](./06-ACCEPTANCE-PROGRESS.md#t09) 核对详情、答复、报价和结算 |
| 交易与交付 | [订单与资金](./03-API-CONTRACT.md#orders-api) · [报价与服务](./03-API-CONTRACT.md#service-api) | [P08](./05-ENGINEERING-TASKS.md#p08)、P09 → P10。检查 [库存与档期](./06-ACCEPTANCE-PROGRESS.md#t10)、[资金](./06-ACCEPTANCE-PROGRESS.md#t11) 和 [项目与确权](./06-ACCEPTANCE-PROGRESS.md#t12) |
| 总部、迁移和退出 | [总部](./03-API-CONTRACT.md#ops-api) · [迁移](./02-ARCHITECTURE-DATABASE.md#migration) | [P11](./05-ENGINEERING-TASKS.md#p11)。按 [历史对账](./06-ACCEPTANCE-PROGRESS.md#t13)、[回滚](./06-ACCEPTANCE-PROGRESS.md#t14) 和 [容量](./06-ACCEPTANCE-PROGRESS.md#t15) 复验 |

**几个容易误读的现状**　`S/Services/Region`、`S/Services/Market`、`S/Services/Inquiries` 和 `S/Routes/pc.php` 是拟增落点。旧站的对接草案、支付配置和设备登记不能证明实际可用。国内商品收藏重复 POST 会切换状态，部分微信老客邮箱是系统占位，旧场景预检与指定测试库名不一致。各自的证据和适配要求见 02、03、06。

**编号约定**　总计划 E 表示源码证据，D01–D09 表示 PC 经营决策，F 表示待补的具体经营事项，P 表示阶段，T 表示验收组。`CLAUDE.md` 的技能 D1–D11 与这里的 PC 决策分开引用。W 历史小召卡 F07 等也不等于本项目的 F07。P06-B.1 表示 P06-B 中的一张任务卡，T08.1 表示 T08 的一个用例。各文件标题下的“拟增”代表交付目标，不能当成现有接口、已部署表或代码授权。

<a id="guard"></a>
## 3. 改动范围与冲突处理

| 范围 | 原则 | 何时停下核对 |
| --- | --- | --- |
| 手机旧客户端 | M/`pages.json`、`manifest.json`、`utils/config.js`、`utils/request.js`、`utils/api.js`、`pages/**`、既有组件均作为对照。不要重定向手机 API，不引入市场必填项或改变游客凭据 | 新 PC 能力依赖发布新版手机或修改默认接口地址 |
| 共用核心 | 拟在 S 新增 PC 路由组、分区服务和扩展表。`TobOrderController`、`OrderController`、`OrderFunds`、`SkillDelivery`、`Core`、`B/bootstrap/app.php` 等是兼容敏感点。需要小范围提取时列出调用方、旧契约、事务边界和回退路径 | 试图全局替换数据库连接、货币、权限、登录、库存算法、CSRF 或现有队列选项。旧单与新版回执无法由旧端处理 |
| 国内后台 | 优先保留原有菜单、路由、列、筛选、统计和登录。现有全权角色不自动扩展跨区权限 | 除授权顶部切换外新增国内常用菜单，先走 F06。旧后台被迫访问国际系统才可登录 |
| 官网 | 保留原生 HTML/CSS/JS 和 Node 展示能力，保留三语、已有锚点与旧咨询。按市场及功能切流，不能一次性将 `/api/*` 或 `/admin` 全部改向主站 | 官网和 Laravel 同时匹配某条路由。同一询盘或订单可能由新旧系统各写一次 |
| 安全与数据 | 独立运行、独立库、独立资源。默认拒绝未知市场。无密钥、真实客户资料、账户凭据进入文档、测试、日志截图或提交 | 越区读写、错误扣款、超卖、未授权设备下发。暂停对应新增入口，保留安全回调与证据，走 06 的处置流程 |
| 冻结能力 | 开发者及商家门户边界不变。人工安装为首期主线。保留 `device_binding` 唯一确权和项目既定责任边界。不得解冻运动编译、跨品牌重定向、物理验证及多机型 HIL | 模拟结果被当成真机交付。仅凭商品在售就发放跨区许可 |
| 工作区 | 只处理当卡路径，保留伙伴已有工作。注意 `my-bagisto-store2 备份/` 历史问题，禁用 `git add -A`。不对 root 或经营库做破坏性测试。未授权不改 Git 状态、部署、访问外部服务 | 无法确定实际源码根、工作树归属、测试实例、备份恢复目标或是否使用真实支付 |

**出现冲突时**　先说明冲突属于已定业务原则、真实代码现状、技术提案还是环境差异。以项目负责人最新明确决定和适用工程约束为准。源码决定兼容基线，计划描述目标。若维持 D 决策和旧契约只需调整实现细节，由实施者记录差异并更新对应文档和用例。涉及变更已确认决策、真实资金、跨区个人数据或新增国内菜单，先给出影响及可选项。单个市场缺少 F 项时限制该项能力，其余获准范围可继续。

<a id="snapshot"></a>
## 4. 静态源码快照

2026-12-29 从两仓工作目录读取的 SHA-256 全文件摘要，仅用于定位版本差异。未读取 Git 状态，未确定生产分支、真实数据库、运行进程或已部署版本。换行、编码差异也会改变摘要。差异出现时按关键函数重新核对，禁止为匹配摘要覆盖别人的文件。

| 文件（按上表简称展开） | SHA-256 |
| --- | --- |
| `M/docs/global-pc-dual-region-implementation-plan.md` | `d286b3fc9582819444977fea8d16cf1f46002b5d42190b2c3a639b91a2f1738e` |
| `M/pages.json` | `0fb6d8833831de37212d69b1c88b53eabd71e9e096e65df1571acb2d0d16aa57` |
| `M/utils/api.js` | `ae3135d3c35c86e9068bd3dd9df264650f7f6ea92e04fcb88a33da1f857ec02a` |
| `M/utils/request.js` | `bc227f2603b67ab54f25bf840c3373a15148946752c03e1a8eef77ca93e52948` |
| `B/bootstrap/app.php` | `526680d0c967af8436c4ccb8d582b08f4ce8ddae2cabbb8ced0044c8a4c05896` |
| `B/config/scenes.php` | `1be5fe0f4144b023f657cdb2d0969650bb1707eb343945aa04c16181e6fb38e1` |
| `S/Providers/ShopServiceProvider.php` | `75432974cc3a3038b3304169cdd1ff944cfe243d2d3a1a0501f71b96ea2d44a9` |
| `S/Routes/api.php` | `4867bb174679dcccc58d2211bc9ca042385447b672b07abe72a5b6f2fd3f1dce` |
| `S/Http/Controllers/API/TobOrderController.php` | `194e6e0df4286d927ab7e5bc56edd9d0fee71b74cd5fe38515ea0a1a509a44db` |
| `S/Services/Scenes/SceneOrderConversionService.php` | `fb73180e381ca932192bc9c01142d7859e1da903a68a342975b940aba2449932` |
| `S/Services/Merchant/OrderFunds.php` | `93b540fd31e59ab33168bc60c8f278f125ee590ab6f54a27f2675bb40d38c353` |
| `A/Routes/web.php` | `02ff49777de950a73f79d7a6ee5c89e57bdf9010a18794bc4bf9b9e581492c3b` |
| `A/Resources/views/components/layouts/header/index.blade.php` | `23db4ef1b98d9c9b3a17706dddaa4b5d3f740d542cc608de8e1b1524d2404756` |
| `W/index.html` | `30cae726882dc171f80dd9ba71767acdfd6a91413e726a4506dd7704d74a6253` |
| `W/assets/js/main.js` | `74d025e0e12c4edec08f0a6777a1d87df450f30c250b65d5db56fc61871b9207` |
| `W/assets/css/base.css` | `303803e2b7b65c03f9eeac0c91c9d2191cb7ce602d3027b0f2653a3d733e387e` |
| `W/server/index.js` | `d90048d1a02c1886a5dbb2db6d0a4cc8a7d3be01bd48ec84f6b5b423ac9ed4d5` |
| `W/server/contact.js` | `042edde9f99ed1358567e8a50330a9f895b7f603d767cc973ec937fbfa2de69a` |
| `W/server/advisor/index.js` | `69b2f27e5d9dd73cbe829b4e699c0ff40e6768b2291b77018683a190b3fec719` |
| `W/server/product-source.js` | `58da163a7eb21ad2738f2ca508a891ac8affc6409fa53722bc98ff004d4ab738` |
| `W/package.json` | `9397a68c71f45b2b89dfd1efbcfceb27636e2d88fe014390e43595aa53eb80cb` |

### 首轮要交付的最小结果

尚未获得开发授权时只报告能从代码核实的事实。获得 P00-A.1 授权后，先填两仓定位表、现有工作归属和运行证据差异清单。历史 [后台运行切换记录](D:/main/docs/scenes/Admin-Runtime-Switch-20261023.md) 曾使用其他目录。不得默认当前 8000 端口、线上域名或工作目录指向同一版本。

| 需记录项 | 合格证据 |
| --- | --- |
| 两仓工作版本 | 实际路径、版本标识、与本页摘要的差异、未提交改动归属，无法核验时写“未核实” |
| 生产与测试的界限 | 获准环境、脱敏实例标识、各区主机与实际路由所有者、只读或可写范围，缺失时不发起写入 |
| 首轮风险 | 测试库名冲突、未启用场景能力、无法核实的收款与实际交付条件、已知历史失败 |
| 交接结果 | 已完成卡、证据、未做项、下一合法动作、需要哪个 F 项。使用 [06 记录模板](./06-ACCEPTANCE-PROGRESS.md#receipt) |

## 5. 可复制给下一位 AI

> 先按两仓协作说明读取交接背景和 docs/global-pc/00-START-HERE.md。核对总计划 v1.1、06 的进度及本轮授权。D01–D09 全部已选 A，不重新询问。只对照当前卡的源码、接口、数据与用例。若只获阅读或文档授权，不启动项目、数据库或测试。若获准实施，先做前置检查，完成指定卡，按 06 记录真实验证结果、对旧系统的影响、回退证据和下一卡。跨仓工作分别核对授权和版本，不以旧测试替代新验收。未获准的开发、提交、推送和部署保持暂停。
