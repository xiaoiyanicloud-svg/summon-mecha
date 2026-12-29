# AI 协作变更日志（有痕修改机制）

> 规则：AI 的所有修改必须有痕、可追溯、可一键恢复。
> 机制三层：① git 基线 + 小步提交（恢复主体）；② `.claude/backup/<任务号>/` 文件级双保险；③ 本日志（人读的记录）。

## 恢复速查

| 想做什么 | 命令（在 D:\main 执行） |
|---|---|
| 查看每一步历史 | `git log --oneline` |
| 回滚到某个验收点 | `git reset --hard <提交hash>`（会丢弃其后所有改动，执行前 AI 必须先说明会丢什么） |
| 回到改造前基线 | `git reset --hard <基线hash>` |
| 看某步具体改了什么 | `git show <提交hash> --stat` |
| 只恢复某个文件 | `git checkout <提交hash> -- <文件路径>` |
| 文件级兜底备份 | 手动从 `.claude/backup/<任务号>/` 覆盖回来 |

## 提交纪律

- 每完成一个用户验收通过的小步 = 一次 commit，提交信息写明改了什么、为什么。
- 任务开工前，将待改文件原样复制到 `.claude/backup/<任务号>/原相对路径`。
- 涉及 `storage/`（上传图片）或 `.env` 等不入库文件的操作，必须先做文件级备份。

## 变更记录

### [小召埋点 422 洪泛根治] 2026-11-29 · 一条未登记事件不再拖死整条埋点队列

- 问题：
  - 控制台持续刷 `POST /api/ai/events 422 (Unprocessable Content)`，与当前页面无关（在机器人分类页也在报）；
  - 根因：`pages/ai/index.vue` 的「转人工客服」发 `ai_human_service_click`，但 `config/ai_analytics.php` 的 `allowed_events` 白名单里没有这个事件名，整批被 `Validator` 判 422；
  - 放大器：`utils/ai-analytics.js` 任何失败都保留整批并 8 秒后重试，校验错误重发结果不变 → 坏的队头永远发不出去，后面所有合法事件一起阻塞（毒丸），客户端队列只进不出；
  - 潜在同类问题：前端先截 20 个属性再补 `app_version` / `platform`，实际可达 22 个，真传满时同样整批 422。
- 调整：
  - `config/ai_analytics.php`：补登 `ai_human_service_click`，新增 `max_properties => 20` 作为前后端同一口径；
  - `AiAnalyticsController::store`：收窄为两级语义 —— 只有信封非法（`events` 非数组/空/超 20 条）才 422；单条事件非法（未登记事件名、`event_id` 形状不对、缺 `occurred_at`）只丢该条、其余照常入库，返回 `{success, accepted, rejected}`，并以 5 分钟去重方式写 `ai_analytics.rejected_events` warning，避免漂移静默；
  - `AiAnalyticsIngestService::sanitizeProperties`：属性上限改读 `max_properties`，消除硬编码 20 与配置脱节；
  - `utils/ai-analytics.js`：区分永久失败（4xx，408/429 除外，直接丢批继续发下一批）与可重试失败（断网/超时/5xx/429，退避 8s 重试）；单条事件最多重试 3 次后淘汰；属性总数（含系统字段）封顶 20；单批处理加上限保护，杜绝死循环；
  - 新增 `AiAnalyticsContractTest`：扫描 `pages/`、`components/`、`utils/` 里所有 `trackAiEvent('...')` 字面量，断言全部落在后端白名单内，把「前后端事件名漂移」挡在 CI；
  - `AiAnalyticsTest`：原「未登记事件名被拒绝（422）」用例改为「只丢该条、同批合法事件入库」，另补信封非法 422、属性超限只裁剪两例；`docs/ai-full-closeout-evidence.md` 同步接口语义与验证证据。
- 验证：
  - `php artisan test`（AiAnalyticsTest + AiAnalyticsContractTest）8 passed / 44 assertions；AiConversationSyncTest + SummonAiConfigX5Test 7 passed / 30 assertions；
  - 实机复现：未知事件名 `POST /api/ai/events` 返回 `200 {accepted:0,rejected:1}`，`ai_human_service_click` 返回 `200 {accepted:1,rejected:0}`（探针行已清理）；
  - `php artisan ecosystem:contract-check` 通过；改动前文件已备份至 `.claude/backup/ai-analytics-422-20261129/`。

### [后台邀请码创建与在跟进人员指派闭环] 2026-11-01 · 合作申请受理台支持在跟进人员指派、专属邀请码一键签发及开发者邀请码自定义扩展
- 问题：
  - 后台运营在受理生态合作/供应链入驻申请时，无法填写并指派专属的「在跟进人员（商务顾问 / 对接负责人）」，无法按跟进人员筛选申请单，C 端申请人也无法在跟进中阶段看到明确的对接顾问姓名；
  - 邀请码创建在后台之前仅作为合作申请状态变更时的附属勾选项，运营无法独立、快捷地生成或签发邀请码，且缺少自定义码（如 `VIP-SUPPLIER`）与多用途次数配置支持；
  - 开发者邀请码运营台仅支持单一的 1 次性随机码，不便支持批量或团队多人场景。
- 调整：
  - 数据库迁移与模型拓展：
    - 新增迁移 `2026_11_01_000001_add_followup_person_to_cooperation_applications_table.php`，为 `cooperation_applications` 增加 `followup_person` 字段；
    - 更新 `CooperationApplication.php`：将 `followup_person` 加入 `$fillable`，并在 `toApiArray()` 中同步透传 `followup_person`、`follower_name` 与 `follower_contact`；
  - 服务层与控制器升级：
    - `DeveloperInviteService.php`：`generate()` 方法拓展支持 `$customCode = null` 自定义邀请码（自动规范为大写）及指定 `$maxUses`；
    - `DeveloperInviteController.php`：发码验证层增加 `custom_code`（唯一性/正则校验）及 `max_uses`（1~255），视图 `developer-invites/index.blade.php` 增加自定义码、可用次数与备注表单域；
    - `CooperationController.php`：
      - `index()`：新增 `followup_person` 专项筛选过滤及全字段关键词搜索，传递 `$adminUsers`；
      - `show()`：传递 `$adminUsers` 便于快捷指派当前或指定管理员；
      - `updateStatus()`：支持保存 `followup_person` 字段与联系方式，审计日志与站内通知同步记录；
      - `issueInvite()`：提供独立的专属受邀码快捷签发接口，支持自定义邀请码、有效期与可用次数，签发后自动写回档案并向申请人发送站内信与 C 端卡片；
      - `createInvite()`：支持在合作申请页直接创建并签发公共/定向邀请码；
  - 运营台视图重构：
    - `cooperations/show.blade.php`：在跟进人员输入框新增所有系统管理员快速一键填入/清空芯片；新增独立的「🔑 专属受邀码签发」卡片，无需变更状态即可即时发码；
    - `cooperations/index.blade.php`：筛选栏增加「跟进人员」搜索框，表格增加「在跟进人员」专栏与「一键发邀请码」快捷操作；
  - C 端展示优化（`pages/mine/index.vue`）：
    - 申请记录卡片当存在 `followup_person` 时展示「跟进负责人：XXX」标识。
- 验证：
  - 双库迁移执行完成（`summon_mecha_local` 与 `summon_mecha_step10_test`）；
  - `php artisan ecosystem:contract-check` 契约门禁通过；
  - `php artisan view:cache` 编译检查全量 Blade 通过；
  - `DeveloperInviteConsoleS11bTest.php` 12 个测试全数通过（77 assertions）；
  - `CooperationSupplierInviteTest.php` 4 个测试全数通过（69 assertions）；
  - `CooperationApplicationTest.php` 3 个测试全数通过（37 assertions）；
  - `scene-uni-build.mjs` 成功构建并同步前端 H5 / mp-weixin 产物。
- 回滚：`git checkout -- my-bagisto-store/packages/Webkul/Admin/ my-bagisto-store/packages/Webkul/Shop/ pages/mine/index.vue docs/ai-changelog.md`。

### [入驻与合作表单内容深度优化] 2026-10-31 · 供应链受邀入驻、合作申请与合伙人推荐全表单信息层级结构化、快捷点选与智能辅助体验升级
- 问题：
  - 供应链受邀入驻与合作申请表单字段较长、平铺排列缺乏信息层级，填写体验较沉重；
  - 缺乏快捷机型与常用产品填充标签，需要供应商与开发者反复手动敲击长字符机型名称；
  - 缺少表单填写进度引导与缺项明确提示，用户难以在提交前直观获知还差哪些必填项；
  - 缺少资质证明/营业执照凭证的轻量化选择与附件留痕能力；
  - 每次重新打开都需要重复输入姓名、手机号等联系方式，缺少账号信息一键填充。
- 调整：
  - 供应链入驻表单结构化卡片重构（`pages/mine/index.vue`）：
    - 增加 **表单完成度动态进度条**（实时计算已完成比例与缺项中文引导）；
    - **分组一 · 企业主体与供应资质**：增加营业执照/资质材料轻量化选择与文件名/大小展示、统一社会信用代码大写格式辅助、覆盖城市热门标签（`深圳`、`苏州`、`杭州`、`上海`、`东莞`、`北京`、`武汉`、`成都`）；
    - **分组二 · 供货清单与履约质保**：增加常用热门机型与零配件清单快捷点选追加（`宇树 G1 关节模组`、`宇树 Go2 核心零备件`、`智元远征系列套件`、`钛合金外骨骼外壳`、`驻场工程师维保`、`ROS2运控算法包`），文本域增加实时字数计算 `0/500`；
    - **分组三 · 商务对接负责人**：新增「⚡ 一键填入当前账号」快捷操作，自动预填登录用户的姓名、手机、微信/邮箱，并提供手机号 11 位即时规范提示。
  - 合作申请专属弹窗（`cooperateForm`）优化：
    - 本体厂商与 RaaS 开发者表单增加热门机型与热门城市快捷芯片点选；
    - 增加「⚡ 填入当前账号」联系人一键填充与补充说明实时字数计数。
  - 合伙人推荐表单（`partnerForm`）优化：
    - 意向签约城市增加热门城市一键填充芯片。
- 验证：
  - `scene-uni-build.mjs` 编译检查全绿（h5 与 mp-weixin 均 exit 0），更新同步至 `unpackage/dist/build/h5`；
  - 后端 feature 测试 `CooperationSupplierInviteTest.php`（3 passed, 47 assertions）与 `CooperationApplicationTest.php`（3 passed, 37 assertions）全绿；
  - `php artisan ecosystem:contract-check` 契约门禁校验通过。
- 回滚：`git checkout -- pages/mine/index.vue docs/ai-changelog.md`。

### [供应链受邀入驻与邀请码核验闭环] 2026-10-31 · 供应链受邀入驻 / 邀请码实时核验 / Admin 签发邀请码与 C 端直通开发者门户全链路
- 问题：`pages/mine/index.vue` 伙伴入口网格中的「🔑 供应商邀请」长期停留在 `uni.showToast('供应商邀请码：即将开放')` 占位，缺少专属申请与核验通道；此前各合作入口填写的 `invite_code` 未与底层 `developer_invite`（`DeveloperInviteService`）邀请码体系打通校验与留痕；且运营在后台审核通过供应链或合伙人申请时，无法一键在线签发专属受邀码并同步下发至申请人。
- 调整：
  - 数据模型层：
    - `CooperationApplication.php`：增加 `TYPE_SUPPLIER_INVITE = 'supplier_invite'`（`供应链受邀入驻`）常量与 `ALLOWED_TYPES` / `ALLOWED_STATUSES` 字典；
    - 补齐静态 `typeLabel()`、`statusLabel()`、`formatMetaForDisplay()` 及 `toApiArray()`，格式化中文标签并输出 `invite_code`、`invite_verified`、`invite_note`、`issued_invite_code`、`issued_invite_expires_at`。
  - API 与路由层：
    - `packages/Webkul/Shop/src/Routes/api.php`：增加 `POST /api/cooperations/verify-invite` 路由；
    - `Webkul\Shop\Http\Controllers\API\CooperationController.php`：
      - 注入 `DeveloperInviteService`；
      - 实现 `verifyInvite(Request $request)`，提供 10 位邀请码有效性核验与 4 种精细化诊断原因（不存在、已作废、已过期、已用尽）及直通受邀链接 `dev_join_url`；
      - 升级 `store(Request $request)`：为 `supplier_invite` 定制强校验规则（品类方向、供货产品与型号、月供货量级、履约与质保承诺、信用代码、入驻模式与邀请码），在持码模式下执行真实受邀码核验，有效时自动记录核验标记与备注留痕，无效时 422 拒绝并给出明确诊断。
  - Admin 运营台：
    - `Webkul\Admin\Http\Controllers\Customers\CooperationController.php`：增加 `supplier_invite` 统计项；在 `updateStatus` 支持可选勾选「同步签发专属供应链/生态邀请码」（`issue_invite`）与有效期（7/30/90天/长期），自动调用 `DeveloperInviteService::generate` 生成真实可用邀请码并回填申请档案，记录审计日志并在站内信与通知中下发给客户。
    - 视图（`index.blade.php`、`show.blade.php`）：增加 `供应链受邀入驻` 筛选与申报邀请码/核验/已签发码状态角标；详情页格式化展示中文标签、专属签发码高亮展示卡片及签发操作表单。
  - 前端 C 端（`utils/api.js`、`pages/mine/index.vue`）：
    - `cooperationApi` 增加 `verifyInvite(code)`；
    - 打通「🔑 供应商邀请」点击进入独立子页面 `currentPage === 'supplier'`；
    - 落地三大模块：① 邀请码即时核验与直通激活器（展示有效状态、剩余次数、有效期，提供「带入下方表单」与「带码直通开发者门户 (/dev)」快捷操作）；② 供应链受邀入驻表单（支持「持邀请码极速入驻」与「无码申请供应链邀约」双模式，涵盖四大品类芯片、产能量级、质保承诺、企业统一社会信用代码与联系信息）；③ 我的供应链入驻与进度追踪卡片（展示审核状态、核验标记、商务反馈，以及审核通过后平台在线签发的专属邀请码卡片，支持「一键复制邀请码」与「去门户激活」）。
    - 联动优化 RaaS 合伙人申请弹窗中的邀请码核验能力，各合作记录卡片统一展示核验状态与签发码。
- 验证：
  - 新增专项测试 `packages/Webkul/Shop/tests/Feature/API/CooperationSupplierInviteTest.php`（3 passed, 47 assertions）全绿；
  - 既有测试 `CooperationApplicationTest.php`（3 passed, 37 assertions）全绿；
  - `php artisan ecosystem:contract-check` 契约检查通过（admin_routes: 113, public_routes: 45, error_codes: 85）；
  - H5 编译器编译检查 `node tools/tests/scene-uni-build.mjs` 成功生成（Exit 0）；
  - 本机 live 8008 服务接口探测（`verify-invite` 与 `POST /api/cooperations` 提交真实 201 响应）验证通过。
- 回滚：`git checkout -- pages/mine/index.vue utils/api.js my-bagisto-store/` 并删除新增测试。

### [AI首屏文案精简] 2026-10-31 · 移除欢迎卡片冗余副标题与引导语
- 问题：`pages/ai/index.vue` 欢迎卡片主标题「✨ 一句话，帮你选对机器人」下方连续堆叠两行说明文字（「说清场景、任务和预算，小召给你选型与落地建议」与「不知道怎么描述？可以从这里开始」），文字过多且与输入框占位提示重复。
- 调整：移除 `.card-subtitle` 与 `.question-label` 两行文案及对应冗余样式，主标题下方直接展示 3 个快捷问题按钮。
- 验证：`node tools/tests/scene-ui-check.mjs` 与 `node tools/tests/scene-workflow-ui.mjs` 真实 SFC 编译与 Chromium 无头浏览器检查全部通过（0 页面异常）。
- 回滚：从 `.claude/backup/ai-subtitle-remove-20261031/pages/ai/index.vue` 恢复覆盖，或执行 `git checkout -- pages/ai/index.vue`。

### [合作申请全链路闭环] 2026-10-31 · 本体厂商 / RaaS合伙人 / 网红达人 / 合伙人推荐前后端与运营台落地
- 问题：`pages/mine/index.vue` 中「合作申请」的三个入口（本体厂商、RaaS合伙人、网红达人）及「合伙人推荐」均停留在「通道即将开放」的占位提示，无数据表、无后端 API、无 Admin 审核台。
- 调整：
  - 数据层：新增迁移 `2026_10_31_000001_create_cooperation_applications_table.php` 与模型 `CooperationApplication.php`，统一承载 `manufacturer`、`raas`、`influencer`、`partner_referral` 四类合作申请及 `pending/contacting/approved/rejected` 状态机。
  - Shop API：新增 `Webkul\Shop\Http\Controllers\API\CooperationController.php`（`GET /api/cooperations`、`POST /api/cooperations`），支持登录客户与游客 `guest_key` 追踪、分类型字段强校验、待审防重拦截（409 CONFLICT）、审计日志与站内信通知。
  - Admin 运营台：新增 `Webkul\Admin\Http\Controllers\Customers\CooperationController.php`、列表/详情视图（`customers/cooperations/index.blade.php`、`show.blade.php`）及路由/菜单/ACL，支持按类型与状态筛选、商务跟进备注回写及自动下发客户站内通知。
  - C 端前端（`utils/api.js`、`pages/mine/index.vue`）：新增 `cooperationApi`；为本体厂商、RaaS合伙人（含直达 `/dev` 开发者门户快捷入口）、网红达人分别定制专属申请弹窗表单与「我的申请记录」状态追踪列表；打通「合伙人推荐」真实提交。
- 验证：`CooperationApplicationTest.php`（3 passed, 37 assertions）、`php artisan view:cache`、`php artisan ecosystem:contract-check`、`node --test tools/tests/*.test.mjs`（98/98 passed）全绿。
- 回滚：从 `.claude/backup/cooperation-apply-20261031/` 恢复修改文件并回滚新增迁移。

### [技能节点1-校正闭环] 2026-10-26 · DEV-01~03 上传即安检（Fail-Fast）与表单规范对齐
- 问题：
  - DEV-01：`PackageInspector` 在扩展缺失时直接调用 `ZipArchive` 可能抛出未捕获错误导致 500；
  - DEV-02：开发者门户上传交付物时仅落盘无即时安检，非 ZIP 或缺少 `manifest.json` 的包上传成功却在提审时才报错；若在服务端代编清单则破坏 D6 开发者承诺责任；
  - DEV-03：版本创建表单缺失 `install_guide`（人工通道安装说明），交付物表单无 `payload_json` 输入。
- 调整：
  - `PackageInspector.php`：增加 `class_exists(\ZipArchive::class)` 守卫，扩展异常时优雅报错拒绝，杜绝 500 崩溃；
  - `AssetUploadService.php`：将强制传文件校验放宽至所有 `SkillAsset::FILE_BACKED_CARRIERS`（涵盖 motion_data 等文件型载体）；
  - `DeveloperSkillService.php`：在 `uploadAsset` 增加即时安检（Fail-Fast），上传时即验证合法 ZIP 与 `manifest.json`，不合规直接 422 拒绝并给出安检明细；自动从 `manifest.json` 提取 `runtime.entrypoint`；
  - `Dev/SkillController.php` & `show.blade.php`：新建版本支持录入 `install_guide`；上传表单增加 `entrypoint` 提示与 `payload_json` 支持；
  - `tools/tests/scene-preflight.test.mjs`：修复 Windows 下硬编码 PHP 路径，优先从系统 PATH 解析；
  - 新增测试 `my-bagisto-store/packages/Webkul/Shop/tests/Feature/Dev/DeveloperAssetUploadFailFastTest.php`。
- 验证：
  - PHP 语法 `php -l` 全部通过；
  - `php artisan view:cache` 编译通过；
  - `php artisan ecosystem:contract-check` 契约门禁全量通过（113 admin, 45 public, 85 errors, 11 states）；
  - `node --test tools/tests/*.test.mjs` 86/86 全部通过。
- 回滚：
  - 从 `.claude/backup/node1-dev-20261026/` 恢复覆盖 5 个文件，删除新增测试文件即可完全还原。


### [配件皮肤-p1] 2026-10-24 · 适配表、配件档案、目录接口与两个入口改版
- 问题：P0 后页面只剩 4 个真实商品，但没有子分类、没有适配数据、没有专用目录接口；配件无法按机型筛选，详情也没有安装/质保/交期。
- 调整：
  - 新增迁移 `2026_10_24_000001_create_accessory_profile_and_fitment_tables.php`：`accessory_profiles`（安装/包装/质保/交期/材质/官方/定制/适配说明/供电）与 `accessory_fitments`（商品 × `device_model.model_code`，直装/需转接/需定制/不适配 + 来源/核验时间）。
  - 新增模型 `AccessoryProfile`、`AccessoryFitment`。
  - 新增公开接口 `GET /api/accessory-catalog/filters|search|{id}`：子分类、机型、适配等级、关键词、价格排序、分页；卡片直接带适配/安装/交期；详情带适配矩阵与档案。
  - 新增 `accessory:install-taxonomy`（默认 dry-run，幂等创建 6 个子分类并归类现有配件）与 `accessory:preflight`（只读上架检查，`--strict` 可做门禁）。
  - 后台商品编辑页新增「配件档案与适配」面板（`Admin/Catalog/AccessoryController` + blade），只对 accessory 分类商品显示。
  - `EcoCenter.vue`：首页改为机型选择 + 分类 chips + 真实卡片（适配等级/安装/价格）。
  - `peijian.vue`：机器页改为服务端搜索/机型/排序/分页，分类侧栏来自后台子分类。
  - `robot/index.vue`：详情打开后拉 `/api/accessory-catalog/{id}`，展示适配矩阵、安装/质保/交期；定制件显示报价提示并复用企业需求弹窗；主按钮文案按可售/定制切换。
  - `utils/api.js` 新增 `accessoryCatalogApi`。
- 验证：PHP 全部新增文件 `php -l` 通过；三个 Vue 与 `utils/api.js` 的 script 块 `node --check` 通过；`node --test tools/tests/product-catalog.test.mjs` 8/8；`php artisan view:cache` 通过；本机 MySQL 启动后已执行迁移、分类安装（6 个子分类 + 4 个商品归类）、三个目录接口与 `accessory:preflight` 实测；旧 `/api/tob-catalog` 不受影响。发现并修复 `cost` 成本字段透出与纯数字摘要两个数据问题。
- **未验证**：浏览器 e2e（HBuilderX CLI 登录过期）、PHPUnit（独立测试库缺分类种子）。这两项不能算完成。
- 回滚：迁移 `down()` 删除两张新表（会丢数据，先导出）；分类安装只创建不删除，按 JSON 记录手工清理；后台/接口为新增文件与路由，删除并从 `catalog-routes.php`/`api.php`/`ShopServiceProvider.php` 移除注册。

### [配件皮肤-p0] 2026-10-24 · 停掉假货下单、假原价与死筛选
- 问题：首页 15 条 mock 配件可进入详情并下单，mock `id=1..15` 与真实商品 id 冲突，可能生成关联错误商品的订单；机器页有真实商品时左侧分类/品牌/机型筛选全部失效；没有真实划线价时前端按现价 ×1.2 编造原价；Bagisto 占位图被当成商品图展示。
- 调整：
  - `components/EcoCenter.vue`：移除配件 mock，只展示后台真实商品；新增 loading/error/empty 三态；卡片补 `role/tabindex/keyup` 与名称两行截断。
  - `components/jiqi/peijian.vue`：移除 20 条 mock、写死品牌/机型与由 mock 反推的机型缓存；分类改为从真实商品数据动态生成，无分类数据时隐藏侧栏；卡片补键盘可达。
  - `pages/robot/index.vue`：`mapCatalogProduct` 改用 `utils/product-catalog.js`，无真实折扣不输出原价；过滤 `product-placeholder` 占位图；配件详情无 `bagistoId` 时禁止进入；结算前再次拦截无 `bagistoId` 的配件；配件服务文案改为“平台严选/按商品页标注”，不再统一写“官方正品”；配件无适配数据时明确提示“待补充”。
  - 新增 `utils/product-catalog.js`（价格/图片纯函数）与 `tools/tests/product-catalog.test.mjs`（8 例）。
  - `TobOrderController.php`：`type=accessory` 时校验商品属于 `accessory` 分类且已上架，否则 422 `ACCESSORY_ORDER_TYPE_MISMATCH`；分类未配置返回 503 `ACCESSORY_UNAVAILABLE`；配件改为一律按服务端目录价计价，不接受客户端改价。
- 验证：`node --test tools/tests/product-catalog.test.mjs` 8/8；三个 Vue 文件 script 块 `node --check` 通过；PHP `php -l` 通过；tinker 探针确认配件分类 id=4、商品 2 不属于配件、商品 5/17 属于配件。
- 回滚：从 `.claude/backup/accessory-p0-20261024/` 覆盖 5 个文件；新增的 `utils/product-catalog.js`、`tools/tests/product-catalog.test.mjs` 直接删除。该目录同时保留了改动前版本。
- 未做：配件子分类、`accessory_fitments` 适配表、专用目录 API、首页机型选择器与寻源入口（P1）。

### [生态中心-ui] 2026-10-24 · 配件皮肤价格改橙色
- 问题：生态中心「配件皮肤」卡片价格 `.eco-price` 是蓝色 `#165DFF`，与技能市场、机器详情、确认订单的橙色价格不一致（「更多配件」列表本来就是橙色）。
- 调整：`components/EcoCenter.vue` 的 `.eco-price` 改为 `#FF7820`。
- 验证：H5 首页切到「配件皮肤」实截（`evidence/eco-accessory-price.png`）。
- 回滚：把 `.eco-price` 的 `color` 改回 `#165DFF`（该文件另有此前未提交的改动，勿用 git checkout 整文件覆盖）。

### [机器租用-合单] 2026-10-23 · 方案「提交订单」改为进确认订单页
- 问题：自定义方案栏的「提交订单」实际调用 `openSceneRequest` 打开的是「提交需求」表单，按钮文案与实际落点不符（用户预期是下单页）。
- 调整：
  - `pages/robot/index.vue · submitCustomPlanOrder`：改为跳转 `/pages/order/checkout`，复用 checkout 已有的「多机合单」模式，传 `items[]`（每台 product_id/name/price/scene/icon/bg/image）+ `rent_days` + `rentPeriod`/`startDate`；提交前的机型失效校验保留。
  - `pages/order/checkout.vue`：多机合单时隐藏数量步进器与「产品类型」行（方案里可能是不同机型，写死「人形」会误导）；机型日租价统一为价格橙 `#FF7820`。
- 验证：H5 走「租用 → +方案 → 选 2 台 → 提交订单」，落到「确认订单」，清单两行、合计 ¥88（2台 × 1天）、租期与服务时间都正确（`evidence/plan-to-checkout.png`）。**未实际点击「确认下单」**，避免落真实订单，需用户确认后再验。
- 测试：`node --test tools/tests/scene-catalog.test.mjs` 14/14 通过（原用例改为断言跳转 URL 里的 items[] 名称/价格/rent_days）；`scene-request` + `skill-market` 共 38 项全通过。
- 回滚：用 `.claude/backup/jineng-detail-ui-20261023/{robot-index.vue,checkout.vue}` 覆盖。

### [机器租用-方案] 2026-10-23 · 「+」按钮降为淡灰 + 方案合计数字改橙
- 问题：自定义方案模式下，每张机型的「＋」是整片蓝底，一屏十几个，抢走了方案栏的注意力；合计行「已选 X 台 · 共 Y 天 ¥Z」整行蓝色加粗，说明文字和数字混在一起看不出重点。
- 调整（`pages/robot/index.vue`）：
  - `.product-select-btn` 未选状态：蓝底白字 → 淡灰底 `#E9EDF3` + 灰字 `#6B7280`；选中状态（✓）仍保留蓝底，作为已选反馈（卡片同时有蓝描边）。
  - 合计行拆成三段：说明文字 `#64748B` 常规字重，台数/天数/金额用价格橙 `#FF7820` 加粗；方案栏内机型单价、已存方案合计也统一为橙色，与全站价格色一致。
- 验证：H5 实际截图，未选/已选两种状态见 `evidence/robot-plan.png`、`robot-plan-selected.png`。
- 回滚：用 `.claude/backup/jineng-detail-ui-20261023/robot-index.vue` 覆盖，或 `git checkout -- pages/robot/index.vue`。

### [技能市场-ui] 2026-10-23 · 技能市场卡片价格改为橙色
- 问题：技能市场卡片价格用 `#165dff`（蓝），与详情页/机器人详情页的橙色价格不一致，价格在蓝色卡片里也不够跳。
- 调整：`components/SkillMarket.vue` 的 `.market-price` 改为 `#FF7820`，全站价格统一为同一暖色。
- 验证：H5 首页「生态中心 · 技能市场」实截（`evidence/home-market-price.png`）。
- 回滚：把 `.market-price` 的 `color` 改回 `#165dff`。

### [技能详情-ui] 2026-10-23 · 技能详情页：正文富文本渲染 + 配色收敛 + 返回键下移
- 问题：① 功能说明把 Bagisto 的 `description`(HTML)直接绑到 `<text>`，标签原样吐出，页面显示 `<p>7</p><p>【适用场景】…</p>`；② 一页里红(#ff4d4f/#ee3f4d)、橙(#ff6b00)、蓝(#165DFF)、金(#f5a623)混用，与全站「深蓝科技风」不一致；③ 返回键贴着页面最上沿。
- 调整：
  - 新增 `utils/rich-html.js`：`normalizeRichHtml` 供 `<rich-text>` 使用（补全 localhost/相对图片地址、图片 100% 宽自适应、剥离 script 与 on* 事件），`htmlToPlainText` 供卡片摘要使用。
  - `pages/home/jineng.vue`：功能说明改 `<rich-text>` + 空态文案；主色统一 `#165DFF`，价格统一 `#FF7820`（与机器人详情/确认订单一致），语义色只留在风险等级/发布通道小徽标；卡片统一 24rpx 页边距 + 20rpx 圆角；去掉标签页容器的 `flex:1 / min-height`（此前少量文字也会撑出大片空白）；主 CTA 改实心蓝、价格按钮改中性底、试用按钮改蓝色描边；「检查能否安装」降为浅蓝底次级按钮，第一权重只留给底部「立即开通」。
  - `components/NavBar.vue`：sticky 皮肤顶部 12px → 18px，并叠加安全区。
- 验证：HBuilderX H5 移动端宽度实际截图（见 `evidence/`）；rich-html 本地脚本验证 URL 重写、脚本剥离、纯文本换行。
- 数据问题（未改数据）：product 7 的 description 开头有一段 `<p>7</p>`，正文渲染后仍是单独一行「7」——属后台录入内容，需运营在 Bagisto 后台删除。
- 回滚：用 `.claude/backup/jineng-detail-ui-20261023/{jineng.vue,NavBar.vue}` 覆盖；删除 `utils/rich-html.js`。

### [AI首屏减负] 2026-10-20 · 收起次要筛选，降低首屏认知负担
- 问题：首屏同时展示 3 条示例问题和 10 个预算/任务标签，两条路径争抢注意力。
- 调整：主标题改为“一句话，帮你选对机器人”；保留 3 个代表性示例；预算/任务筛选默认收起，用户明确需要时再展开。
- 视觉：移除示例问题的“热门/实战/对比”徽标，改为轻量箭头；筛选展开入口合并为一行，展开后才显示标签与匹配按钮。
- 输入区：占位文案由两行长说明改为单行“说说场景和预算…”。
- 验证：HBuilderX H5 编译成功；真实 Chrome `7/7` 通过；默认卡片高度 `328px`，展开后 `442px`；320 / 375px 无横向溢出；页面异常 0。
- 截图：`.claude/backup/ai-empty-state-simplify-20261020/evidence/ai-empty-collapsed-375.png`、`ai-empty-expanded-375.png`。
- 回滚：使用 `.claude/backup/ai-empty-state-simplify-20261020/pages/ai/index.vue` 覆盖。

### [AI召唤收口] 2026-10-20 · 跨设备历史 + 正式埋点 + 读屏闭环（用户批准一次性完成）
- 范围：新增 additive 数据表、登录客户同步 API、公开埋点 API、CLI 报表与前端账号作用域隔离；未改既有业务表。
- 跨设备历史：`ai_conversations` 按 `customer_id + client_id` 唯一；`client_updated_at` 裁决版本；90 天删除墓碑防旧设备复活。
- 账号隐私：本地历史/墓碑/草稿按 `user_<customer_id>` 分库存储；首次登录可接管游客历史，后续切号不复制上一账号状态。
- 正式埋点：`ai_analytics_events` 白名单、`event_id` 去重、匿名设备键 SHA-256、属性标量裁剪；不存提示词/回答正文。
- 报表：`php artisan ai:analytics-report --days=7`，输出事件计数、每日计数和核心漏斗。
- 读屏：历史抽屉改临时 dialog，打开聚焦搜索框、Esc 关闭、同步结果 `aria-live` 播报；核心控件补齐 ARIA 与键盘焦点态。
- 迁移：独立测试库已执行；root 仅执行同一 additive 迁移（编号 47）。
- 验证：后端/限流 `22 passed / 125 assertions`；契约与 preflight 通过；真实 Chrome 联合验收 `13/13`；H5 编译成功。
- 真实上游：Docker/Coze 已修复并运行；真实流式首事件 1.4s、首正文 3.1s、5.7s 完成，真实非流式 10.8s 完成，页面级真实 AI 浏览器演练通过；证据见 `docs/ai-full-closeout-evidence.md`。
- 回滚：`.claude/backup/ai-full-closeout-20261020/`，迁移回滚命令见收口证据。

### [AI前端交互精修] 2026-10-20 · 历史、草稿与基础无障碍（用户批准下一轮）
- 范围：只改 `pages/ai/index.vue` 前端交互与本地存储，不新增后端接口、数据库或生产依赖。
- 历史对话：
  - 抽屉增加本机存储说明、会话数量、关键词搜索和无结果态。
  - 支持单条删除与清空全部，均带二次确认；删除当前会话时同步清空工作区。
- 草稿与复制：
  - 输入内容和快捷筛选自动保存到本机，刷新后恢复；草稿保留 7 天，发送或新建对话后清除。
  - AI 回答新增“复制”按钮，并提供成功/失败反馈。
- 无障碍与文案：
  - 菜单、发送、语音、快捷标签、推荐问题、历史项和删除/清空等核心操作补齐可访问名称、焦点态与 Enter 键操作。
  - 网络、超时、登录失效等异常统一转换为用户可理解的中文提示，不再直接暴露技术错误。
- 验证：
  - `D:\HBuilderX\cli.exe publish web --project D:\main`：编译成功。
  - 真实 Chrome + 本地 mock SSE：13/13 通过；覆盖 ARIA、键盘 Enter、草稿刷新恢复、复制回答、历史搜索、单条删除、清空全部、320px 抽屉和页面横向溢出。
  - `git diff --check`：通过。
  - 截图：`.claude/backup/ai-full-closeout-20261020/evidence/ai-ui-round2-shots/`（按仓库约定不入库）。
- 回滚：用 `.claude/backup/ai-ui-history-a11y-20261020/` 下原文件覆盖 `pages/ai/index.vue`、`docs/ai-changelog.md`。
- 未做：跨设备历史同步、正式埋点、读屏全链路与真实 AI 上游回归；跨设备历史需要后端会话模型和接口，未擅自扩架构。

### [AI前端交互硬化] 2026-10-20 · 小召 P0 闭环补齐（用户批准执行）
- 范围：只改前端交互与既有方案定制承接，不碰后端接口、数据库、生态开关或生产数据。
- `pages/ai/index.vue`：
  - 用 `connecting / thinking / streaming / error` 状态机替代原有布尔态；思考/生成期间禁止并发提问和语音录入。
  - 流式请求支持真实停止；中断后保留已生成内容，并提供“重新生成”。
  - 错误回答增加“重试 / 交给方案专家”，无推荐结果时增加方案定制承接卡。
  - 用户问题发送后立即写入本地历史，避免请求中断或退出后丢失。
  - 推荐机型展示后端已有 `match_reason`。
  - 首屏移除硬编码日期，示例问题改为真实业务场景；预算/任务从文本标签升级为可生成自然语言的快捷匹配器。
  - 输入增加 2000 字上限、字符计数、空输入/生成中按钮态；用户上滑阅读时不再强制拉到底。
- `utils/api.js`：`summonStream` 增加 H5 AbortController、小程序 `requestTask.abort()` 与 `onRequestReady/onClose` 回调。
- `pages/robot/fangan.vue`：支持 `mode=custom&source=ai` 直接进入方案定制视图，并在 24 小时内读取 AI 需求草稿填入留资表单。
- 验证：
  - `D:\HBuilderX\cli.exe publish web --project D:\main`：编译成功。
  - 真实 Chrome + 本地 mock API：12/12 通过；覆盖首屏、快捷筛选、流式推荐理由、停止生成、错误恢复、AI 草稿带入方案表单，以及 320 / 375 / 414 三档无横向溢出和无页面运行时异常。
  - `node --check utils/api.js`、`git diff --check`：通过。
  - 截图：`.claude/backup/ai-full-closeout-20261020/evidence/ai-ui-hardening-shots/`（按仓库约定不入库）。
- 回滚：用 `.claude/backup/ai-ui-hardening-20261020/` 下原文件覆盖 `pages/ai/index.vue`、`utils/api.js`、`pages/robot/fangan.vue`、`docs/ai-changelog.md`。
- 未做：跨设备历史、历史删除/清空、正式埋点、完整无障碍与键盘/读屏回归；这些留在下一轮，不把本轮标成“精细化全部完成”。

### [体检3] 2026-09-07 · 深度健康检查（夜班二期之后）
- 工作区干净；be37f91 以来 37 文件 +1714/−735，全部符合夜班计划范围。
- 语法：PHP×12 + JS/Vue×8 全过；前端符号无重复。
- 数据库：events 8 场 / 报名 1 条 / 孤儿报名 0 / 我们的迁移已登记（2026_09_07_100001_create_events_tables）；订单 55 单 order_type 无一 NULL。
- API：回归 7/7；summon 五组用例匹配正确（含同义词“仓库→仓储”）。
- 后台：登录后赛事管理/报名列表 200 + datagrid 8 场（此前 302 为会话过期，重登即好）。
- 日志：最新 ERROR 为 00:54 的 Malformed UTF-8——源于 curl GBK 测试（已改 UTF-8 脚本验证），非代码问题；此后零新增。
- 结论：**健康**。注意事项：①Bagisto 自带 marketing events 表与我们 events 表同名异实，升级/排查时勿混淆；②订单数随用户真机测试增长属正常。

### [夜班二期] 2026-09-07 · 赛事闭环 + 小召 v1 + 信任/效率层（8/10 完成，按战略优先级）

| # | 任务 | 提交 | 验收 |
|---|---|---|---|
| 1-2 | 赛事数据层 + API（events/event_registrations 表、模型、种子 8 场、index/show/**register 真实报名**） | ee15b1c 区间 | ✅ curl 全生命周期（列表/报名落库/防重复/ended 拒绝） |
| 3 | 赛事 Admin CRUD + 报名列表 + 菜单 | 4f4c2a0 区间 | ✅ 三页 200 + datagrid 8 场数据 |
| 4 | EcoCenter 前端闭环（拉真数据回退 mock + 报名表单真实落库） | a48245f | ✅ 语法 + 接口对齐 |
| 5-6 | **小召 v1**：/api/summon 规则匹配引擎（15 组同义词表）+ AI 页结果流（场景/机型/备选一键跳转） | f652c93 | ✅ 实测：展会接待→展会接待场景、酒店配送→酒店大堂服务、巡检→电力巡检 |
| 7 | 订单自助取消（后端状态机校验 + 详情页按钮真实化） | 080b792/fix | ✅ 端到端：取消成功/重复取消被拒 |
| 8 | 机器人库搜索（租/购页本地过滤） | （今日提交） | ✅ 语法 + 回归 |
| 9-10 | 资讯接真后台 | **未执行** | 预算不足以保证质量，按"深度优先于广度"纪律留档；明天优先做 |

- **战略对齐自评**：赛事闭环=生态卡位落地；小召 v1=灵魂入口从假变真（意图→场景→机型→方案的结构已立，LLM 可平滑替换引擎）；自助取消=信任层；搜索=交易效率。
- 已知待修：summon 机型匹配依赖商品命名规范（与品牌筛选 v1 同源）；资讯/报名数据随测试增长需定期清理。
- 测试数据：报名记录 RegTest（id=1）保留作闭环证据；测试客户 night-test 保留（后续 T 回归用）。

### [夜班] 2026-09-07 · 7 项任务批量执行（用户批准，全程 CLI 验证，每任务三问验收）

| # | 任务 | 提交 | 三问验收（健康/完成/战略） |
|---|---|---|---|
| 1 | API 回归脚本工具化 | （tools/api-regression.sh） | ✅ 7/7 常备体检 |
| 2 | 登录诚实化（删降级假登录） | 03f0300 | ✅ 信任原则 |
| 3 | 我的页诚实化扫尾（真实手机号/假交互改"开发中"/社区收藏切换/分享真复制/分拣错字） | c45e8bf | ✅ 信任原则 |
| 4 | 死代码清理（robot 5 方法+88 条 mock+enrich 链、featuredScenes、rmfangan 去重） | cbaca83 | ✅ 单一数据源 |
| 5 | 订单详情接真接口 + 假种子清理 + order_type 全链路（后端 formatOrder + 前端映射） | 91f89bf | ✅ 真实数据 |
| 6 | 业务表备份脚本（11 表按日期 JSON 归档） | 9da0544 | ✅ 可恢复性 |
| 7 | T3 地址打通（addressApi 双模式 + 后端 destroy + 张三李四清除） | 0099e96 | ✅ 框架回归 |

- 测试客户 night-test/订单 398 验证完毕后已清理；回归脚本最终 7/7 PASS。
- 任务 8（赛事接真后台，新增数据表）未获单独批准，未执行。
- 每任务前的文件备份在 `.claude/backup/夜班N/`（任务 2 起）。

### [清理] 2026-09-07 · 测试数据清理 + 工作区文档化（用户指令）
- **删除 18 条测试订单**（30、40–48、50–52、387、388、390–392；事务保护，删前备份 JSON 在 `.claude/backup/T4-ordertype/deleted-test-orders-backup.json`）；剩余 41 条真实流程单（buy27/custom10/plan1/rent1/skill1/accessory1）。
- **后台密码更换**：admin@zhaohuan.com（新密码仅项目负责人知晓；实测新密码登 dashboard、旧密码被拒）。
- **关闭 8011 端口多余 serve 进程**（2 个），后端唯一入口 8000。
- **新增 docs/UPGRADE-NOTES.md**：Bagisto 核心改动 16 处清单 + 升级合并流程 + 回归测试清单（应对"开源被改乱"的升级税）。
- **NAVIGATION.md 更新**：store2 定性为用户备份（保留勿删勿部署）、Shopfront 状态纠偏（已恢复启用）、8011/密码/测试单/计算机使用纪律等备忘。
- bagisto/ 空目录已不存在（此前已被移除）。
- store2 保留决策：用户明确要求保留备份，仅文档化说明。

### [体检2] 2026-09-07 · 深度健康检查（T5/T6 之后，覆盖 Bagisto 核心改动）
- 工作区干净；61c1160 以来 9 提交、8 文件 +433/−76，全部符合预期。
- 语法：PHP×3 + JS/Vue×4 全过；前端符号无重复。
- 数据库：59 单 order_type **无一 NULL**（buy27/custom23/plan3/rent3/skill2/accessory1）；迁移已登记；多机订单 390 结构完整（2 条目合计=总额 600、双地址、支付记录）；**库存零污染**（tob-order 不扣库存，沿用原设计）。
- API 回归：tob-catalog 数据不变且锚点无泄漏；非法类型/缺字段正确 422；scenes 200；后台页签过滤 200；后台订单详情页渲染多机订单正常（200，两台机器+场景名+租期齐全）。
- 日志：切 log 邮件后零新增 ERROR（23:11 那条"To 头缺失"为切换前遗留）。
- 结论：**健康**。上线前注意项：①生产 SMTP 配置（含管理员通知邮箱，23:11 那类错误源于此）；②tob-order 不扣库存——卖断型购买是否接库存管理需产品决策。
- 回滚基线不变：`git reset --hard 61c1160` 可回到最后体检点。

### [T6] 2026-09-07 · 场景租用多机合单
- 提交：88de775（后端 items[] 支持）→ 899e2f7（前端 ⊕ 多选 + 底部结算栏 + 结算页多机清单）
- 行为：场景租用页每台机器右上角 ⊕ 选择/取消 → 底部结算栏（已选 N 台 / 租期 chips 1·3·7·30 天全场统一 / 合计）→ 立即下单 → 结算页多机清单模式 → tob-order 提交 items[] → **一张订单多条目**，归类仍走 from=scene → 「方案」页签。
- 后端：store() 重构为统一「行」结构归一化，单商品/定制线索/锚点/归类逻辑全部保留；items 逐行校验存在性。
- 实测：order390（2 台，100×3+50×2×3=600，plan，条目名带场景名前缀）/ 391（单租回归）/ 392（线索回归）全过。
- 新增测试订单：390、391、392（累计待清理 18 条）。
- 回滚：`git revert 88de775 899e2f7`；单商品路径行为未变。

### [T5] 2026-09-07 · 后台订单分类（定制/租用/购买/方案/技能/配件）——四步提交
- 提交：a718c5c（①迁移+回填）→ f20f320（②控制器落类型+枚举扩展）→ 3e9159b（③后台 DataGrid 类型列+筛选）→ 7dbb119（④前端类型透传）
- 数据地基：orders 新增可空列 order_type（带索引），存量 48 单回填 buy=26/custom=22；**已知边界：历史技能/配件单当年按【购买】落库无法区分，归入 buy，自本功能起新单完整**
- 控制器：类型枚举扩为 6 类，条目名标签加"技能/配件"；Order 模型用 $guarded 无需改动
- 后台 UI：OrderDataGrid 纯增量加"类型"列 + 下拉筛选（未动任何现有列/行）
- 前端：checkout 类型白名单透传（顺带修复 custom 被吞成 buy 的已知 bug）；机器人页配件/技能分支直传真实类型
- 回滚：每步独立 revert；数据层回滚=迁移 down()（删列）；orders 全量备份在 .claude/backup/T4-ordertype/orders-backup.json
- 新增测试订单：52（skill, TypeCheck）；累计待清理测试单：30、40–48、50、51、52

### [体检] 2026-09-06 · 全项目健康检查（T1/T2 之后）
- 工作区干净，基线以来 10 文件 +390/−35，全部符合预期；.env 仅 MAIL_MAILER 一行变化。
- 语法：4 个 PHP + 5 个 JS/Vue 全部通过。
- 接口：tob-catalog/scenes/categories 200；rent 路径 422 校验仍在（无数据污染）；custom 线索成功；LEAD-CUSTOM 未泄漏进任何前台目录。
- 日志：切 log 邮件后零新增 ERROR。
- **发现并修复**：脚本创建的锚点商品缺 `product_flat` 行（官方 Repository 边缘情况，主表/订单链路正常但后台商品列表可能空白）——已按现有 flat 结构补插（zh_CN/default，visible=0），补后链路复测无损（订单 51）。
- 待清理测试数据：后台订单 30、40–48、50、51 共 12 条（姓名 555/TestLead/SpeedTest/HealthCheck/PostFlatCheck）。
- 观察项（非缺陷）：enrichProductCards 为保留的死方法；品牌筛选 v1 按商品名推断，后续迁后台属性。

### [T2-1] 2026-09-06 · 留资管道：三处假表单接真实后端 + 品牌筛选修复
- 提交：c3169da（后端）+ 本条前端提交
- 后端（TobOrderController）：custom 类型免 product_id/免地址，自动挂锚点商品（sku=LEAD-CUSTOM，**需在后台创建**，缺失时返回 422 明确提示）；线索金额恒为 0；公司/微信/需求拼进订单条目名，后台订单列表直接可见。已实测 422 提示正确。
- 前端三处真实提交（均走 tob-order type=custom）：
  1. 首页「我要定制」弹窗 submitCustom
  2. fangan 方案页「免费定制方案」→ 新留资表单弹窗 + 成功页（含企微活码占位，标记 [WECOM_QR]，待运营替换图片）
  3. 机器人库「企业部署咨询」submitEnterprise（本地 storage 备份保留，含 synced 标记）
- 品牌筛选修复：mapCatalogProduct 的 brand/type 从写死 'all' 改为按商品名关键词推断（detectBrandKey/detectTypeKey，v1）；未识别回退 'all' 恒显示。后续应迁移为后台商品属性驱动。
- 待办（用户操作）：后台创建 sku=LEAD-CUSTOM 的商品（名称如「定制咨询线索」，价格 0），否则留资提交会收到 422 提示。
- 回滚：`git revert c3169da <本提交>` 或用 `.claude/backup/T2-lead/` 覆盖。

### [T1-1] 2026-09-06 · 机器页性能：前端缓存
- 提交：c8bfdde
- 文件：`pages/robot/index.vue`、`components/jiqi/changjing.vue`
- 内容：目录数据 5 分钟模块级缓存（onShow 高频触发不再全量重拉）；移除 onShow 里的 enrichProductCards 调用（mock 列表已不渲染，纯浪费 0.85s）；loadBackendScenes 加 5 分钟 TTL。
- 根因实测：artisan serve 单进程排队，原 7 请求关键路径 4.4s。
- 回滚：`git revert c8bfdde` 或用 `.claude/backup/T1-perf/` 内原文件覆盖。

### [T1-2] 2026-09-06 · 机器页性能：后端聚合端点
- 文件：新增 `my-bagisto-store/packages/Webkul/Shop/src/Http/Controllers/API/CatalogController.php`；`Routes/api.php` 加 `/api/tob-catalog` 路由；`utils/api.js` 加 catalogApi；`robot/index.vue` loadCatalog 聚合优先、失败自动回退旧多请求逻辑。
- 数据层与原生 `/api/products` 一致（ProductRepository::getAll + ProductResource），前端映射零适配；scenes 段复用 SceneController。
- 实测：首屏关键路径 4.4s → **1.1s**（1 个请求 29.7KB）；配合缓存，切回机器页 0 请求秒开。后台改商品 5 分钟内生效，急用刷新前端即可。
- 回滚：`git revert <本提交>`；新控制器可直接删除，前端自动走回退逻辑。

### [基线] 2026-09-06 · 机制建立
- 动作：git init（main 分支，core.autocrlf=false 保证字节级保真）+ 本 .gitignore + 本文件；**未修改任何现有文件**。
- 排除入库：两个 Bagisto 的 `vendor/`、`storage/`，根目录 `unpackage/`、`node_modules/`、`.env*`（.env.example 除外）、`.claude/backup/`。
- 基线意义：此后所有 AI 改动都可 diff、可回滚到此点。
