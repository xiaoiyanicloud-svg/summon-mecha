# 03｜双区 PC 接口契约与兼容对照

[00 接手入口](./00-START-HERE.md) · [01 产品](./01-PRODUCT-SPEC.md) · [02 数据](./02-ARCHITECTURE-DATABASE.md) · **03 接口** · [04 页面](./04-PC-UI-SPEC.md) · [05 任务](./05-ENGINEERING-TASKS.md) · [06 验收](./06-ACCEPTANCE-PROGRESS.md) · [总计划](../global-pc-dual-region-implementation-plan.md#approved-decisions)

**契约草案 v1 · 仅文档**　第一节列出源码已有行为，供 P00 固化样本。第二节起是拟增的 PC、管理和内部契约，包含为闭环补充的读接口。路径、字段和错误仅约束新端。市场、签约账户、网关验签和登录方式须按 F 项确认。合成示例不代表已发布接口或真实可售产品。

<a id="legacy"></a>
## 1. 旧接口冻结清单

| 来源及现有路径 | 必须保留的行为 | 定位 |
| --- | --- | --- |
| 手机 `/api/categories/tree`、`/api/brands`、`/api/products`、`/api/products/{id}`、`/api/tob-catalog` | 旧类型、排序、价格格式与身份相关字段。聚合接口每类首批 48，不能当全量 PC 目录 | M/`utils/api.js`，S/`Routes/api.php` 73–134、293–299，`CatalogController::productsByCategorySlug` |
| `/api/skill-catalog/*`、`/api/accessory-catalog/*` | 原筛选、版本、搜索、适配条件与空状态。保持技能的分类、版本和禁用判定 | S/`Routes/api.php` 511–527，`SkillCatalogController`、`AccessoryCatalogController`、`SkillMarketService` |
| `POST /api/customer/login`、`register`、`forgot-password`、`reset-password`、`wechat-login`，`/api/customer/profile`、`wechat-bind`、`wishlist` | 既有客户会话、Sanctum Bearer 及游客模式原样。PC 不复用手机令牌。微信小程序换码能力不等于 PC 已有扫码登录 | S/`Routes/api.php` 796–845，`CustomerController`、`ResolveApiCustomer`，M/`utils/request.js` |
| `/api/customer/addresses`、`/api/customer/wishlist`、`/api/customer/favorites` | 地址由本人维护。商品收藏 POST 是切换，活动与资讯用 type 和 key，不能混用。旧接口不随新 AC08 变为设置语义 | `M/utils/api.js` 72–77、415–428、619–625，`S/Routes/api.php` 270–281、825–845，`WishlistController`、`FavoriteController`、`AddressController` |
| `/api/invoices`、`/api/invoices/headers` | 当前客户发票登记、抬头和订单关联。开具和可下载文件须另有真实证据 | `M/utils/api.js` 605–617，`S/Http/Controllers/API/InvoiceController.php` 23、55–119，`S/Routes/api.php` 460 起 |
| `POST /api/tob-order/preview` | `success` 与 `data` 包含 lines、total_qty、rent_days、sub_total、discount_amount、grand_total、deposit_yuan、payment_mode 等。custom 不适用普通核价 | S/`Http/Controllers/API/TobOrderController.php` 39–81，M/`pages/order/checkout.vue` |
| `POST /api/tob-order` | 旧提交支持 `submission_key` 或 `Idempotency-Key`。成功含顶层 order_id、increment_id、status、grand_total、deposit_yuan、items_summary 等，勿套 PC 包装。custom 转为需求回执 | 同控制器 109–162、1064–1092。旧客户端可选的幂等键不得强行变必填 |
| `/api/customer/orders`、`/api/guest-orders` 及取消端点 | 原客户或 `X-Guest-Key` 的归属、状态分组、错误外层和 HTTP 状态。原路由不加 market，不能把游客单查询变成公开查询。旧单地址实物订单的客户详情仍用 `billing_address`，同源且内容相同的派生收货地址在 `shipping_address` 返回 `null`。后台保留 `order_shipping`。独立收货地址、PC 与未标记的历史订单不套用此兼容处理 | `OrderController::index/guestIndex/show/cancel/resolveListStatusBucket` |
| `/api/payment/config`、`POST /api/payment/orders/{orderId}`、`…/corporate-notice`、`POST /api/callback/payment`、`/api/after-sale` | 真实网关身份及现有支付合同、幂等核验、凭证审核、退款条件保持。标准租赁的订单金额与押金独立 | S/`Routes/api.php` 472–496，`PaymentController`、`PaymentCallbackController`、`OrderFunds` |
| `/api/scene-workflow/*`、`/api/scene-requests`、`/api/scene-quotes/{id}/accept`、`…/convert`、`/api/scene-projects/{id}` | `X-Scene-Access` 与客户、游客订单令牌分别授权，原开关和条款摘要保留 | S/`Routes/scene-workflow.php`，`Services/Scenes/ScenePrincipal.php`，M/`docs/scenes/Scene-Workflow-Contract-v1.md` |
| `/api/cooperations`、`/api/skills/entitlements/*`、设备及商家原路由 | 本人申请或权益、设备确权与商家范围不可松动。不能把 partner 询盘直接当成合作申请 | S/`Routes/api.php`，`CooperationController`、`SkillController`、`MerchantTenantService` |
| `POST /api/summon`、`/api/summon-ai`、`/api/summon-stream`、`/api/ai/conversations/sync` | 原流式、非流式回退、语音与会话同步。冻结实际内容类型、分帧、错误和停止行为 | M/`pages/ai/index.vue`，`S/Http/Controllers/API/SummonAiController.php`、`Services/Ai` |
| 官网 `GET /api/content/catalog`、`/api/content/solutions`、`/api/settings` | 保留原首页投影及三语交互。`W/server/products.js` 按 catalogProfile 取前 24，独立于 PC 全量分页 | W/`assets/js/main.js`、`server/public.js`、`server/products.js` |
| 官网 `POST /api/contact` | 普通联系按归一邮箱及 source、kind、lang、message、spam 在 24 小时范围复查，返回 202、ok、id，合并时 merged。项目按 submissionId 和指纹返回 202、id、projectVersion、replayed，冲突 409 SUBMISSION_CONFLICT，删除为 SUBMISSION_DELETED，版本变化要求 PROJECT_REVIEW_REQUIRED | W/`server/contact.js` 63–179、`server/advisor/project.js`、`server/store/lead-lookup.js` |
| 官网 `POST /api/advisor/turn`、`/api/advisor/events`、`/api/recommend` | turn 返回 v、revision、market、lang、flow、mode、stage、confirmed、proposed、conflicts、invalidated、skipped、missing、nextQuestions、draft、verification、reasonCode、catalogVersion、knowledgeVersion、latencyMs。公开响应不带内部 trace。events 和早期 recommend 单独回归 | W/`server/advisor/index.js` 122–162，`server/index.js` 182–200、`assets/js/main.js` 1230 |
| 管理端原 `/{admin_url}/…` 与 W 的 `/admin`、`/api/admin/*` | 两个应用各自拥有既有地址，分别保留登录、登出、跳转和错误。旧网站端点按 P11 逐个切换 | A/`Routes/web.php`，B/`config/app.php`，W/`server/index.js`、`server/admin.js` |

`W/docs/MAIN-CONTRACT.md` 中 `/api/platform/website/catalog` 和 `/api/platform/website/recommend` 是对接草案，当前核对的核心路由未定位到对应实现。不得把配置项、样例或 fixture 当成可调用生产服务。P00 需按两端当前源码补录精确请求、响应、头、Cookie、重定向、权限、错误、分页、去重与副作用快照。

<a id="wire"></a>
## 2. 新接口的共同约束

| 符号 | 根路径 | 谁可以访问 |
| --- | --- | --- |
| `P` | `/pc-api/v1/{market}` | 官网同源。市场码由公开清单提供，区内二次校验。静态和旧业务端点不能被通配反代覆盖 |
| `A1` | `/{admin_url}/regional/v1` | 当前区域后台主机，`admin_url` 取配置。新动作全部显式登记权限，切区外的管理请求绑定当前后台会话及授权市场 |
| `I` | `/internal/region/v1` | 只允许限定目的、方向与受众的服务身份，不接受浏览器 Cookie 或用户令牌 |
| `H` | `/payment-hooks/v1/{provider}/{account}` | 新网关专用回调。外部账户别名固定区与签约主体，独立于用户会话 |
| 独立入口 | `GET /pc-api/v1/markets` | 仅返回审核通过的公开市场选项，不能返回数据库或内部服务名称 |

**身份简写**　公为无登录公开读取。访为已建立本区浏览会话的访客或客户。客为本区已验证的客户。持为该客户或持有同一业务能力凭据的访客。管后所列为拟登记权限键，仍须核验区域、市场、角色和对象。内为限定的服务身份。审核者不能代替原发起人自审需要分岗的操作。

**认证与请求头**

- 公开 GET 可匿名。`G02` 的分区上下文为需要写入的浏览器建立会话和 CSRF 上下文，按安全策略配置独立的 Secure、HttpOnly、仅当前主机、限定路径会话 Cookie。写操作校验来源及 `X-CSRF-TOKEN`。不允许登录切区时靠单个可变 Cookie 选库。新组不继承 `B/bootstrap/app.php` 中 `api/*` 免 CSRF 的移动例外。登录、退出、换主体刷新会话与 CSRF。PC、管理员和原手机令牌互不替用。
- `Accept-Language` 或明确的 `locale=zh|en|ja` 控制文案，后者优先。区域来自服务入口，`market` 来自路径，本区核验 `area_ref`。原有登录令牌、市场头和客户端 ID 均不能扩大权限。新请求不接受 db、region_override、buyer_id、approved、paid 等服务器字段。
- JSON 用 UTF-8。ID、版本令牌和精度可能超出安全整数的金额均用字符串，普通数量、页长和版本计数用有上限整数。日期用 YYYY-MM-DD，时间戳用 UTC RFC 3339，排期另带真实服务区时区。浏览器上传仅允许获批类型和大小，隔离扫描通过前不得读或转交 AI。
- 新业务写命令默认要求 `Idempotency-Key`（12–100 个字母、数字、点、下划线、冒号或连字符）。同键重试提交完全相同业务内容。登录、登出、换票和只读试算不使用通用幂等缓存，授权和凭据校验按各自一次性规则。AI 用 turn_ref，事件用 event_ref，网关用真实事件标识，内部投递用 event_id 去重。`version` 在修改已有记录时为必填的原版本，冲突返回 409。
- 同一主体同一业务键的重试应先核实权限再查原回执，已成交订单不因预览过期而重复创建。重放收据不得重新发放过期下载地址、登录或认领凭据。相同键不同内容返回 409。换区或换主体不重用先前的业务提交。结果不明时用同键核对，禁止自动切旧服务重投。
- 所有新路由均检查开关、限流和超时。对含会话、经营报价、签名 URL、后台或个人数据的响应使用 `Cache-Control: private, no-store`。追踪 ID 可返回浏览器，正文、地址、令牌、支付材料、密钥和完整模型上下文不能写入通用访问日志。

### 2.1 统一返回与错误

以下为新 PC 与管理 API 示例。会话交换、文件、旧适配端点和回调按专门协议。新接口成功有 `data` 与 `meta`，失败有 `error` 与 `meta`。`meta.request_id` 必填，`market` 为服务端已解析市场，尚未解析时可空，带版本时提供 `revision` 和可选 `expires_at`。列表 data 为 `{items:[],next_cursor:null}`，空列表 200。游标为服务端生成的不透明值，绑定本区、市场、语言、可见范围、查询条件、稳定排序和版本，页长默认 24、最大 48，读完所有页不设 48 条总上限。

```json
{
  "data":{"ref":"inq_sample_01","status":"received","replayed":false},
  "meta":{"request_id":"trace_001","market":"test-a","revision":1}
}
```

```json
{
  "error":{"code":"OFFER_CHANGED","message":"价格已更新，请重新核对","fields":{},"retryable":false,"action":"refresh_preview"},
  "meta":{"request_id":"trace_002","market":"test-a","revision":7}
}
```

| HTTP | 稳定错误码 | 客户端处理 |
| --- | --- | --- |
| 400 | `INVALID_REQUEST`、`UNSUPPORTED_VERSION` | 修正结构或提示适配版本，不能原样轮询 |
| 401 | `LOGIN_REQUIRED`、`SESSION_EXPIRED` | 当前区登录，保留安全选择，重新核价或核验归属 |
| 403 | `REGION_MISMATCH`、`MARKET_DENIED`、`ACTION_DENIED`、`CSRF_FAILED`、`TOOL_DENIED` | 丢弃错误上下文，刷新本区会话，禁止到另一区尝试 |
| 404 | `MARKET_UNKNOWN`、`NOT_VISIBLE`、`NOT_FOUND` | 无权限的对象按不可见处理，不泄露存在性。隐藏未启用路由可返回普通 404 |
| 409 | `IDEMPOTENCY_CONFLICT`、`VERSION_CONFLICT`、`CURSOR_STALE`、`OFFER_CHANGED`、`PREVIEW_EXPIRED`、`OUT_OF_STOCK`、`SLOT_TAKEN`、`QUOTE_CHANGED`、`SUBMISSION_CONFLICT`、`SUBMISSION_DELETED`、`PROJECT_REVIEW_REQUIRED`、`STATE_CONFLICT`、`BINDING_CONFLICT` | 保留输入，展示差异。重新确认产生新业务意图时才换键。已删除记录不可重建，分页过期清游标 |
| 413/415/422 | `UPLOAD_TOO_LARGE`、`MEDIA_UNSUPPORTED`、`VALIDATION_FAILED`、`AREA_REQUIRED`、`CONSENT_REQUIRED`、`CURRENCY_UNSUPPORTED`、`QUOTE_REQUIRED` | 标记字段或改走人工询价，不能默认补手机号、期限或同意 |
| 429 | `RATE_LIMITED` | 按 Retry-After 提示等待，不在后台无限重试 |
| 503 | `FEATURE_DISABLED`、`REGION_UNAVAILABLE`、`DEPENDENCY_UNAVAILABLE`、`PROVIDER_UNAVAILABLE` | 只显示最后有效的非经营公开资料或本区人工入口。写入结果未知先核对原键 |

业务成功为 200，首次创建资源可返回 201，已受理等待处理用 202，均不表示付讫。对已持久化且仍在处理的命令，返回 `{ref,status:"pending",replayed}` 并提供同主体的状态查询。暂时拿不到结果时可用原请求重试，不能声称失败或通过。

### 2.2 字段约定

后文路径中的 `{id}`、`{ref}`、`{publicId}` 均指限定作用域的外部标识，不等于本地自增 ID。`?` 表示可选，`[]` 表示数组。省略请求代表没有额外输入。管理端按当前会话的市场过滤，需要切换市场时先验证授权，任何查询传入的筛选范围只能缩小权限。管理操作返回 `Ack` 时包含 ref、status、version、replayed，异步另给进度入口。所有示例仅使用占位值，真实请求按校验后的键和类型生成。

| 对象 | 字段与语义 |
| --- | --- |
| `Page` | `cursor?, limit?, q?, sort?`。目录 sort 支持 relevance、newest、price_asc、price_desc。不可比较的币种或单位不能混排，价格缺失按无报价分组 |
| `Location` | `area_ref, mode`。mode = shipping、onsite、remote，服务端反查 country、subdivision、city、timezone。自由输入城市仅用于待核实询盘，不能作为可售证据 |
| `Plan` | `flow, area_ref, mode, quantity, start_on?, duration_days?, device_ref?, model_ref?, firmware?, task_goal?`。数量正整数，上限取业务规则。新租赁日期与租期同时提供，结束日由服务端计算。缺少时间可查询能力但不判定有档期 |
| `Money` | `currency, exponent, amount_minor`。amount_minor 为十进制整数字符串，用户出价不决定成交。非负费用，退款及调整按方向单列。例 `{"currency":"JPY","exponent":0,"amount_minor":"1200"}` 表示 1,200 日元 |
| `Price` | `kind, unit, money?, tax_mode, deposit?, price_version, valid_until?, scope?`。kind = inquiry/reference/transaction，unit = unit/unit_day/project。未知金额用 null，禁止改为零。精度、舍入及税口径来自获批市场规则 |
| `Decision` | `decision, reason_codes[], allowed_actions[], offer_ref?, price?, evidence_rev?, checked_at, expires_at?, missing[]`。decision 使用 [01 第 3 节](./01-PRODUCT-SPEC.md#availability) 的 6 种结果。业务不可用可返回 200 与限制原因，越权或不可见按 403/404 |
| `Card` | `public_id, title, kind, brand?, category_refs[], media[], flows[], summary, availability?`。只公开已批准字段。媒体为 src、alt、width、height。没有许可的 SKU 或合作伙伴联系方式不返回 |
| `Proof` | `attachment_ref, status, purpose`。只允许当前主体、当前市场、当前用途且通过检查的附件，链接需短期签发并重新验权 |
| `Contact` | `name, email, phone?, company?`。普通询盘最低姓名与有效邮箱，正式需求另收电话和授权。`Address` 另含 country、subdivision、city、line、postcode、recipient、phone，按市场规则验证 |
| `Totals` | `currency, exponent, goods_minor, discount_minor, tax_extra_minor, delivery_minor, service_minor, order_due_minor, deposit_separate_minor, funds_required_minor`。金额均为字符串。已含税不重复加税。最后一项为订单应付加另付押金，不是一次网关扣款金额 |
| `Order` | `ref, display_no, flow, status, bucket, payment_state, fulfillment_state, totals, placed_at, version, allowed_actions[]`。原始状态与展示分组并列，关联退款、明细和合同按权限另取 |
| `Versioned` | 管理编辑和状态转换的 `version` 指目标资源上次读取的版本。批量输入仅接收已批准字段并逐项确认作用域，缺任何一项权限时整组拒绝。新建不传 version |

### 2.3 一次操作的范围和生命周期

| 问题 | 协议约定与拒绝方式 |
| --- | --- |
| 没有市场时读什么 | G01 及已经审核的三语公开内容不依赖任一经营会话，首屏与公开技术正本从发布投影读取。PC 的 P 路由必须给出有效市场码。选定后 G02 建上下文，随后用 G04 与 SU02 判断。市场缺失不自行拼一个 global 市场或使用国内默认渠道 |
| 如何避免同站 Cookie 串用 | 新 PC 会话按运行区与市场使用独立名称、独立密钥与对应 P 路径。受控入口仅向目标发送允许的同域 Cookie 和必要请求头。禁止把完整官网 Cookie 或后台会话转给另一运行区。Cookie 的 Path 仅作缩小发送面，最终仍由服务端核实市场、用途、主体和会话版本 |
| 如何重试 | 生成键时保存首次接收方和安全的业务提示。用相同主体、市场、方法、目标、业务内容及键重放。服务端先验当前读权和删除、撤回状态，再决定原样返回、仅返回历史结果、要求重新验证或拒绝。不得把资金、下载凭据或匿名认领能力当作可无限重放的静态 JSON |
| 谁提供版本与引用 | 每个可修改对象的详情或对应操作上下文返回 ref、version 和当前可用动作。列表不能提供足够事实时先取详情。OR01 仅用预览凭据与摘要，SC03、SC04 另需报价版本及两份摘要。表中的 ID 和金额样例是合成别名，业务测试须使用受控工厂生成的有效引用与服务器真实计算值 |
| 哪些请求例外 | AD05 在目标建立登录之前只能用专用的受控来源、目标绑定与一次性 state 验证交接，AD02 仍受原会话和 CSRF 保护。I 和 H 不信任浏览器凭据，分别执行受限服务认证和网关验证。不能为方便接入而关闭整个 web 组或后台的写保护 |
| 变更兼容 | 新字段先可选，旧端拒绝未知枚举时按版本分发。删字段、改单位、改状态语义须保留旧版本与样本。关闭发起开关时仍允许已受理结果和安全回调按原版本完成。返回个性化结果时禁用共享缓存 |

<a id="region-api"></a>
## 3. 市场、管理员和发布

| ID | 方法与路径 | 身份及输入 | 结果与约束 |
| --- | --- | --- | --- |
| G01 | `GET /pc-api/v1/markets` | 公，locale? | items 含 code、label、country、location_required、公开业务上限。未开通只提供中立内容，公开列表不含接入密钥 |
| G02 | `GET P/context` | 访或首次公开访问，area_ref?、locale? | region、market、locale、area?、currency?、features、session_state、csrf_token、policy_rev。首次建立本区匿名会话，私有禁缓存 |
| G03 | `GET I/readiness` | 内，运维身份 | ready、schema_rev、release、checks[]。只报依赖状态，不输出主机、账号或配置值。错库时 503 |
| G04 | `GET P/service-areas` | 公，country?、subdivision?、mode?、flow?、Page | 可选 area_ref、城市、州省、国家、时区、方式及范围。未覆盖可询盘仅限有接收方 |
| AD01 | `GET A1/contexts` | 管 regional.enter | current、allowed_regions、markets、actions、grant_version。无切换权的旧后台无需调用 |
| AD02 | `POST A1/switch` | 管 regional.switch，target_region、target_market、return_key、version | 一次性目标表单、短时 ticket、一次性 state、固定回跳标识。在目标受控主机以 POST 接续，不允许任意 URL。建议有效期 45 秒，过期重新申请 |
| AD03 | `POST I/admin/exchange` | 内，目标后台向签发方提交 ticket、state、audience、nonce | 仅返回 subject、grant_version、market、expiry 和限定的撤销关联。单次消费。目标区复核本地授权 |
| AD04 | `POST I/admin/revoke` | 内，事件 event_id、subject、auth_version、reason | 撤销受影响会话或票据，重复调用不重复处理。退出和权限变化均覆盖 |
| AD05 | `POST A1/switch/accept` | 目标后台，仅受控来源的票据交接。ticket、state、return_key | 校验来源与一次性 state、AD03 交换，成功新建本地会话并 303 到允许页面。无权不创建会话。不能沿用外部传来的角色 |
| AD06 | `GET A1/grants`、`PUT A1/grants/{id}` | 管 regional.grants.read/write，查询 Page，写入 target_region、market_scope、actions、version、reason | 授权列表或 Ack。新增授权按本地审批流程，撤权立即提升授权版本。不能授权超越自身权限 |
| AD07 | `GET A1/markets`、`PUT A1/markets/{id}/features` | 管 market.read/configure，area_key、flow、feature、enabled、value、version、reason | 市场和开关列表或 Ack。不能通过开关跳过总部撤回、场景上限与实际供给验证 |
| RL01 | `POST A1/masters/{id}/publish` | 管 catalog.master.publish，version、draft_ref、digest、approved_scope、release_note | 201，master_uuid、release_version、event_id、status。目标发布与本地上架分开 |
| RL02 | `POST A1/masters/{id}/withdraw` | 管 catalog.master.withdraw，version、reason、scope | Ack、event_id、withdrawn_version。停普通同步时仍处理安全撤回 |
| RL03 | `GET I/catalog/releases` | 内，指定消费者，cursor?、limit? | 版本序列、next_cursor、完整性标记和签名信息。每个事件含 event_id、stream_seq、master_uuid、version、action、schema_version、digest、approved_payload。只传许可字段 |
| RL04 | `POST I/catalog/receipts` | 内，consumer、event_id、stream_seq、result、local_revision、digest、gap_from? | accepted、contiguous_seq。乱序不得跳水位，版本异摘要返回冲突 |
| RL05 | `GET A1/masters`、`GET A1/masters/{id}` | 管 catalog.master.read，Page、source?、state? | 版本清单或详情、审批范围、翻译缺失项和签收进度。仅返回符合本地职责的内容 |

### 3.1 现有后台操作如何复用

表中 A1 是新增或需适配的区域接口。已有后台页面可在目标区内复用原服务，不能因路由存在就整组开放国际访问。原控制器、DataGrid、写入、更新库存、批量动作、附件和事件均完成市场范围验证后，才可逐个登记。未验证的可写功能不开放。

| 后台业务 | 实际依据 | 适配及验收要求 |
| --- | --- | --- |
| 本地商品与库存 | `A/Routes/catalog-routes.php` 597–622，`admin.catalog.products.index/store/edit/update/update_inventories` 等及 RaaS 路由 | 现有模板负责基本商品和本地 SKU 维护。国际创建的独有项仅本区，建立 local_only 关联。库存更新走本区唯一源。SU05–SU09 处理上架与业务价格。不能用编辑商品绕过市场发布、库存锁或主档审批 |
| 客户与订单 | `A/Routes/customers-routes.php` 22–39，`A/Routes/sales-routes.php` 37–43，`A/DataGrids/Sales/OrderDataGrid.php` | 国际详情先走 SU11、SU12 的授权查询，再逐项接审核过的编辑动作。客户档案更新只允许批准字段，不能借同邮箱合并或覆盖其他市场资产。订单状态转换通过业务服务，不开放直接改付款或已交付状态 |
| 正式需求与项目 | `A/Routes/scene-workflow-routes.php` 16–18、44–64，含报价创建、复核、发出、作废、占用、项目任务、变更评审与工单处置 | U06 复用对应审批动作，SC10–SC13 不绕过发布与商务流程。SV02 处理任务完成，工单解决与客户验收分别记证据。todo 指派不等于设备或人员资源已占用 |
| 伙伴对账 | `S/Routes/api.php` 734、782–784 的原商家 settlements 与 `S/Services/Merchant/OrderFunds.php` | 商家凭据与管理凭据隔离。旧路由仅保留原范围，国际管理端按签约主体复用受控服务与本币明细。F11 未确认自动出款方式时只显示人工核对与待处理状态，PY04 不能替代伙伴实际收款凭证 |

<a id="catalog-api"></a>
## 4. 目录、供应与后台管理

| ID | 方法与路径 | 身份及输入 | 结果与约束 |
| --- | --- | --- | --- |
| CA01 | `GET P/categories/tree` | 公，flow?、locale? | roots[]，节点为 ref、label、slug、children[]、visible_count?。数量只计可见条目 |
| CA02 | `GET P/brands` | 公，category?、flow?、Page | ref、label、logo?、visible_count? 列表。没有合格品牌时返回空 |
| CA03 | `GET P/products` | 公，category?、brand?、flow?、area_ref?、Page | Card 列表、next_cursor、目录版本和获准筛选项。仅按状态一致的投影分页 |
| CA04 | `GET P/products/{publicId}` | 公，area_ref?、flow? | Card、description、specs[]、variants[]、compatibility、public_docs[]、allowed_actions。无本地供给时不构造假 SKU |
| CA05 | `GET P/products/{publicId}/related` | 公，flow?、Page | 同可见范围的 Card 列表，无客户画像或后台内部销量 |
| SU01 | `GET P/offerings/{id}` | 公，area_ref、flow | offer_ref、public_id、variant_ref、limits、Price?、Decision。不能用查询跨区枚举 |
| SU02 | `POST P/availability` | 访，只读试算，public_id、variant_ref?、offer_ref? 和 Plan。地点不全可省略 area_ref | Decision、服务范围、日期与可公开限制，不锁库存。不接受从客户端提交核验标记 |
| SU03 | `GET A1/partners`、`POST A1/partners` | 管 partner.read/create，Page 或 legal_ref、display_name、contact_ref、market、type | 列表或 201 Ack，默认待核验，不赋交易权 |
| SU04 | `PUT A1/partners/{id}/capabilities` | 管 partner.capability，version、area_ref、flow、mode、scope_key、limits、valid_from、valid_to、evidence_ref | Ack。与伙伴资格分开核准，证据过期即降级 |
| SU05 | `GET A1/listings`、`POST A1/listings` | 管 listing.read/create，Page 或 product_ref、source、link_ref?、flow、channel、translation_refs[] | 列表或 201 草稿。国际独有 local_only 不强制提供共享主档 |
| SU06 | `POST A1/listings/{id}/publish`、`POST A1/listings/{id}/withdraw` | 管 listing.publish/withdraw，version、reason、effective_at? | Ack 与 release_rev。核对三语、本区商品、授权与生命周期，撤回优先 |
| SU07 | `GET A1/offers`、`POST A1/offers` | 管 offer.read/create，Page 或 listing_ref、sku_ref、capability_ref、source_ref、stock_kind、mode | 列表或 201 Ack，限制卖家、仓源与实际归属 |
| SU08 | `POST A1/offers/{id}/prices` | 管 pricing.write，version、Price、tier、valid_from、valid_to、terms_ref、approval_ref | 价格版本。防有效期重叠、未批准币种与税费不全。国内原价源只读，不在此另开价格 |
| SU09 | `GET A1/resources`、`POST A1/resources/{id}/pause` | 管 resource.read/pause，Page 或 version、reason、until? | 资源清单或 Ack 和待复核的预约数，不能自动取消已确认合同 |
| SU10 | `GET A1/partners/{id}`、`POST A1/partners/{id}/review` | 管 partner.read/review，写入 decision、evidence_ref、version、reason | 详情或 Ack。批准、暂停、驳回分开，权限变化立即影响新供给 |
| SU11 | `GET A1/customers`、`GET A1/customers/{id}` | 管 customer.read，Page、q? | 本区授权范围客户摘要和业务关联。搜索提示、历史与导出共用市场过滤 |
| SU12 | `GET A1/orders`、`GET A1/orders/{id}` | 管 order.read，Page、status?、from?、to? | Order 列表或带行、付款与履约状态的详情，核款隐私仅对应角色返回 |

标准响应示例。测试区可询价但未确认档期，不返回可成交费用。缺失业务证据时不能偷偷填入价格或把 `allowed_actions` 扩大到下单。

```json
{
  "data":{
    "decision":"INQUIRY","reason_codes":["SCHEDULE_UNVERIFIED"],
    "allowed_actions":["inquire"],"offer_ref":"off_a_01","price":null,
    "evidence_rev":"cap_7","checked_at":"2026-12-29T09:00:00Z",
    "expires_at":"2026-12-29T09:05:00Z","missing":["schedule"]
  },
  "meta":{"request_id":"trace_003","market":"test-a","revision":7}
}
```

目录与供给两层缓存分离。技术投影的发布版本命中不表示实时供给有效。`NO_COVERAGE`、`PARTNER_PAUSED`、`SCHEDULE_UNVERIFIED`、`INSUFFICIENT_STOCK`、`PRICE_EXPIRED`、`SKILL_NOT_LICENSED`、`TERMS_PENDING` 区分处理，但不得在公开原因中暴露伙伴名、设备号或内部剩余量。

<a id="customer-api"></a>
## 5. 身份、客户资产与询盘

| ID | 方法与路径 | 身份及输入 | 结果与约束 |
| --- | --- | --- | --- |
| AC01 | `POST P/auth/login` | 访，method、identifier、credential、challenge_ref? | 客户 ref、session_state、下一步。只允许 F09 已确认方式，轮换 Cookie。不得把客户令牌回填到网页储存 |
| AC02 | `POST P/auth/logout` | 本区会话，无正文 | 200，session_state=anonymous。注销本 PC 会话并清本页草稿。手机及他区会话不因普通退出被清除 |
| AC03 | `POST P/auth/register` | 访，name、email、phone?、credential、consent_rev、verification_ref | 新用户 201 或待验证 202。按本地规则验证，已存在身份进入验证或找回，不由重试创建新客户 |
| AC04 | `POST P/auth/password-reset` | 访，step=request 时 identifier，step=confirm 时 challenge_ref、proof、new_credential | 请求统一 202，确认成功 200。链接限定本区及有效期，不返回账户是否存在 |
| AC05 | `GET P/me` | 客 | ref、display_name、masked_contacts、asset_counts、version、actions。不会返回其他市场个人信息 |
| AC06 | `GET P/me/addresses`、`POST P/me/addresses`、`PUT P/me/addresses/{ref}` | 客，Page 或 Address、default?（布尔）、version（编辑时） | 本人地址列表或 Ack。国家、市场、配送范围复核，不能用默认国内邮编填充海外地址 |
| AC07 | `GET P/me/assets` | 客，kind=devices/entitlements/favorites/after_sales、Page | 本人资产卡 ref、title、status、scope、actions。仅返回当前用途必要字段。不由设备登记推算确权 |
| AC08 | `POST P/me/favorites`、`DELETE P/me/favorites/{ref}` | 客，新增 public_id，删除本人收藏 ref | Ack。按本区客户、渠道和商品去重，删除不改订单，国内与旧收藏来源一致 |
| AC09 | `POST P/auth/link` | 客或带已验证本区登录挑战的访客，method、challenge_ref、proof、consent_rev | linked 或 409 STATE_CONFLICT。需原账户归属与新凭据双重证明。F09 未定时不开放，不自动合并微信身份 |
| IN01 | `POST P/inquiries` | 访，kind=client/partner/project、contact、message?、source、locale、area_ref?、flow?、consent_rev、project?、submission_id? | 202，ref、status、replayed、merged?、project_version?。匿名凭据单独绑定本区浏览会话，不放 URL。禁止回传明文联系方式。归属未确认不写错区 |
| IN02 | `GET P/inquiries/{ref}` | 持 | 受理状态、阶段、来源、待补项和客户可见答复。无跟进私注，回执号本身无访问权 |
| IN03 | `POST P/inquiries/{ref}/claim` | 客，version、ownership_proof、contact、area_ref、facts、consent_rev、confirmation | Ack。校验同区原匿名凭据或独立所有权验证及待补项，已被其他主体认领时无权读取 |
| IN04 | `POST P/inquiries/{ref}/convert` | 客，version、target_kind、contact、consent_rev、facts、confirmation、original_text?、scene_revision_ref? | 201 target_ref、target_kind、replayed。target_kind 为 scene_request 或合格的 cooperation。重复返回同一关联，缺电话、版本、来源映射或授权时 422 |
| IN05 | `GET A1/inquiries`、`GET A1/inquiries/{id}` | 管 inquiry.read，Page、stage?、kind?、owner?、flow? | 本地授权列表/详情与跟进记录。附件、联系方式和导出需单独权限 |
| IN06 | `POST A1/inquiries/{id}/followups` | 管 inquiry.follow，version、status、stage?、note?、reason?、owner_ref? | Ack、first_contact_at?、first_quote_at?。只在项目使用 stage，保留首次时间与历史。关闭后重开不覆盖历史原因 |
| IN07 | `GET P/inquiries` | 客，Page、status? | 本人已认领的记录、待补项和关联需求。未认领联系方式相同的项目不可见 |
| IN08 | `POST P/attachments`、`GET P/attachments/{ref}` | 持，上传 multipart 含 file、purpose、owner_ref。读取时重查主体、用途和资源状态 | 202 Proof 或检查结果。非允许用途、超限和未扫描文件拒绝交付。上传策略未核实前保持入口关闭 |

**兼容适配**　普通联系姓名 ≤80、邮箱 ≤254、公司 ≤120、留言 ≤2000，对齐 W/`server/contact.js`。新 project 与 submission_id 必须成对。提交号 8–128 位，首字符字母或数字，其余可含下划线或短横线。项目含 schema 版本、flow、经确认的 facts、所选公开项、待补信息、客户确认、目录与知识版本。PC 的提交幂等键与旧项目 submissionId 均保留各自语义，不用前者覆盖后者。

旧 W/`server/advisor/project.js` 有独立的 CONTACT_KEYS、PROJECT_KEYS、VALID_MARKETS 与 VALID_FLOWS 白名单。旧入口继续按旧结构校验，在服务端映射 `submissionId ↔ submission_id`、`selectedIds ↔ selected_ids`、`customerConfirmed ↔ customer_confirmed`、版本和市场。新市场无法无损映射到旧 US/global 时使用 v1 新端点，不能从旧有效枚举强造国家。原跟进阶段、归档、删除标记与 24 小时普通去重按 [01 第 5 节](./01-PRODUCT-SPEC.md#states) 保留。

### 5.1 国内资产的适配细节

- **微信老客**　`S/Http/Controllers/API/CustomerController.php` 229–285 的部分新客可能使用 `@wechat.summonmecha.local` 占位地址。AC04 不向占位邮箱发信，不把它作为已验证联系方式。按 F09 完成原身份验证和安全关联后继续使用本人旧客户 ID。AC05 只回可公开的脱敏资料。
- **地址**　按 `S/Http/Controllers/API/AddressController.php` 的国内结构将收件人和地址明确映射到姓名、地址行、国家、省州、城市、邮编和手机。默认项切换和新地址保存应为本区原子操作，更新失败不能导致旧默认项丢失。旧订单仍用原交易快照。没有合法地区字段映射时提示补全。 AC06 写入时仅 `default: true` 请求切换本人当前市场的默认项，传 `false` 或省略表示保持原设置。非布尔值返回 422。配送地 `area_ref` 接受已发布目录的 UUID v1 和 v4，仍须逐项符合本市场、配送模式、国家、省州与城市。
- **收藏**　`S/Http/Controllers/API/WishlistController.php` 29–40、62–89、206–219 的原商品列表先移除不活跃商品，原 POST 反复调用会在收藏与取消间切换。PC 的 AC07 读取应无副作用，按商品、活动、资讯分别标记来源与可见范围。AC08 的 POST 表示明确收藏商品，DELETE 表示明确移除本人该收藏，按客户、实际渠道与商品串行重查后实现，重试不能调用旧 toggle 两次。活动与资讯遵守原有开关和公开可见性，不给活动 ID 套商品删除语义。
- **发票**　OR02 的 invoice_preference 只作登记意向。`InvoiceController.php` 已有逻辑按原身份、订单与发票状态核验，PC 无真实开具与下载结果时不显示已经开票或可下载 PDF。国际规则按 F10 独立核定。

### 5.2 登录、回执与证据的具体映射

- AC01、AC03、AC09 对需要挑战的方式先提交 `step=request` 和该方式允许的标识，返回统一 202、challenge_ref、expires_at。完成时 `step=confirm`，提交本次验证与业务字段。AC03 的 verification_ref 必须来自本区本次已完成的验证，不能接受任意引用。密码直接登录可按 F09 使用单次 AC01。找回与绑定分开，拒绝用重置证明直接替代绑定。无获准验证方式时不开放对应入口。
- IN01 普通合并与项目重放区别见 [02](./02-ARCHITECTURE-DATABASE.md#tables)。旧 W 项目指纹使用规范化 name、email、company、message、lang，及 project 内 v、market、flow、revision、original、facts、selectedIds。`source` 用于来源归因，不能用改来源跳过去重。旧入口保留 409 SUBMISSION_CONFLICT，v1 项目号同号异文也返回此码。仅通用请求键同键异文返回 IDEMPOTENCY_CONFLICT。删除优先拒绝恢复。冲突不泄露他人原文、联系方式或回执。
- IN02 与 IN07 只返回可用记录和下一步。IN03 第一次绑定必须有本人对原匿名受理的有效证明，补齐电话、服务地、该类所需事实和授权版本，并由本人确认。缺项时 422，仍可按原访问范围查受理。PC 登录轮换会话时经显式确认，将本区同一访问者的受理证明转成短时待认领挑战。不能把旧访客 Cookie 升级为已登录身份或批量认领。重复提交者不能因获得相同业务号而自动获得历史答复读取权。
- IN08 先有已受理的 owner_ref，再传附件。普通询盘先取得 IN01 结果。付款凭证用本人订单，售后用本人订单行或已受理工单，项目材料用可访问的需求或项目。实现时逐用途登记允许类型、体积、数量、扫描和保留策略。GET 默认返回本人允许的 Proof 状态，已通过检查后可按受控下载请求返回私有流。附件引用不作为持有人凭据。不同用途不得直接复用。
- IN04 在已认领的基础上复验联系人与正式授权，材料变化需重新确认。向 `S/Services/Scenes/SceneRequestService.php` 226–241 适配时，`source` 只选与实际入口相符的 home、scene、robot、ai、ticket、legacy_custom。`consent_version` 当前为 scene-contact-v1，原场景 contact 只接受 name、phone、company、wechat，电话允许可选前导加号及 7–25 个数字、空格或短横线，facts 最多 30 项。客户邮箱不混入场景 contact。旧询盘同意与正式需求同意不能互代。原文来自确认后的需求文本，无法恢复时必须补录。

### 5.3 合成项目请求

`POST P/inquiries` 使用独立的 Idempotency-Key 和浏览会话。以下版本均为测试标签。服务器对照当前商品与知识版本复核所选项，有差异先返回 409，并给出可公开差异和待确认项，不创建正式需求。

```json
{
  "kind":"project","source":"pc-advisor","locale":"zh","flow":"rent","area_ref":"area_test_1",
  "contact":{"name":"测试联系人","email":"case01@example.invalid"},
  "consent_rev":"fixture-contact-v1","submission_id":"project_case_0001",
  "project":{
    "v":1,"flow":"rent","revision":3,"original":"咨询两台设备租用三天",
    "facts":{"quantity":2,"durationDays":3,"taskGoal":"接待"},
    "selected_ids":["pub_test_01"],"pending":["exact_date"],
    "customer_confirmed":true,"catalog_version":"c7","knowledge_version":"k2"
  }
}
```

<a id="advisor-api"></a>
## 6. 小召对话和工具接口

| ID | 方法与路径 | 身份及输入 | 结果与约束 |
| --- | --- | --- | --- |
| AI01 | `POST P/advisor/turn` | 访，turn_ref、session_ref?、version?、locale、flow、utterance?、answer?、skipped?、area_ref?、model_consent?。新增轮次使用唯一 turn_ref。area_ref 允许 G04 实际返回且在 G02 核验的本市场 UUID v1 或 v4。格式错误 422，未知或跨市场 403 | session_ref、version、mode、stage、confirmed、proposed、conflicts、invalidated、missing、next_questions、draft、verification、reason_codes、catalog_version、knowledge_version。并发旧版 409。无权工具不得执行 |
| AI02 | `POST P/advisor/events` | 访，event_ref、session_ref、event、entry、flow、card_ref?、occurred_at | 202 accepted。去重，不接收浏览器自报已收款或建单成功。正式提交指标只由 IN01 等真实回执形成。禁用统计不阻塞咨询 |
| AI03 | `GET P/advisor/sessions/{ref}` | 持，限定会话主体 | 当前版本及允许恢复的事实、草稿、待确认项。过期后重新发起，换市场不带旧摘要 |
| AI04 | `POST A1/advisor/knowledge/publish` | 管 advisor.publish，domain、version、draft_ref、approved_digest、valid_from、valid_to、evidence_refs | Ack 和 knowledge_version。发布仅影响本地获准市场，过期或被撤回时立即失去业务资格 |
| AI05 | `GET A1/advisor/knowledge`、`POST A1/advisor/knowledge/{id}/withdraw` | 管 advisor.read/withdraw，Page 或 version、reason | 版本、有效期、审核信息或 Ack。重放旧答复仍须校验当前资格 |
| AI06 | `GET A1/advisor/tools`、`PUT A1/advisor/tools/{id}` | 管 advisor.policy，role、action、scope、enabled、version、reason | 本区策略清单或 Ack。具备策略配置权不能免除对象与业务权限 |

保留 W 的事实词典，例如 `taskGoal`、`rawDate`、`durationDays`、`sdkAccess`。外围使用新契约字段名，facts 内沿用已验证词典，禁止把 `verified`、`price`、`providerId` 等服务器判定混入用户事实。`answer` 只含 field 和 value，跳过按旧 `__skip__` 或显式 skipped 映射。向量或模型只提出候选，未批准的远程调用不执行。原 W 主回路有 `remoteAllowed` 与 `consentVersion` 条件，状态机与本地提取必须在模型异常时可用。

`draft.options` 每项只给 public_id、label、kind、reason 和允许的 Decision。`verification` 分别写 skill、coverage、schedule、rate 的证据状态，取值 verified、unknown、expired 或 not_applicable，不能因任意一项为真推导整体可成交。证据必须同产品、同市场、同城市、同伙伴与同一有效时段。内部工具按最小授权调用 CA04、SU02、OR04 或 SC02 的同一服务，不把数据库、URL、工具名单交给模型自选。首期 PC 用完整 JSON 回答，避免在核实经营断言前流出价格。原手机流协议不改。

<a id="orders-api"></a>
## 7. 标准订单、支付、退款和交付

| ID | 方法与路径 | 身份及输入 | 结果与约束 |
| --- | --- | --- | --- |
| OR01 | `POST P/orders/preview` | 访，flow、area_ref、mode、items[]、start_on?、duration_days?、address_ref?、coupon_code?、approval_ref?、device_ref? | 200，preview_ref、expires_at、items、totals、terms_hash、price_versions、allowed_methods、requires_login、warnings。无库存占用。身份变化后废弃预览 |
| OR02 | `POST P/orders` | 客，preview_ref、terms_hash、confirmation=true、contact、address_ref?、invoice_preference?，提交键必需 | 201 Order、replayed。旧预览、变化条款、混卖家不支持、档期冲突、需要正式报价等在入单前拒绝。不可传入后端场景元数据或金额 |
| OR03 | `GET P/orders` | 客，Page、bucket?、flow?、from?、to? | Order 列表、同范围分组计数。国内含本人既有兼容手机订单，原游客单只按已验证归属处理 |
| OR04 | `GET P/orders/{ref}` | 客 | Order、lines、付款与押金分项（国际 deposits[].settlement?）、已脱敏交付信息、相关工单和客户可用操作。旧单无 PC 扩展时从原单构造兼容表示 |
| OR05 | `POST P/orders/{ref}/cancel` | 客，version、reason | Ack，注明库存释放或 pending_review。取消与到账竞争由后端判定，不能浏览器强制改状态 |
| OR06 | `POST P/orders/{ref}/payment-attempts` | 客，version、method、return_key | 201/202，attempt_ref、amount、status、expires_at、next_action。只允许服务端冻结的金额和签约账户，return_key 映射固定站内页 |
| OR07 | `POST P/orders/{ref}/corporate-notices` | 客，version、payer_name、bank_reference、transferred_at、Money、proof_ref? | 202，notice_ref、status=submitted。先核对应付、币种与归属。国内按原 CNY 凭证适配。未双重核验前不写实收 |
| OR08 | `POST P/orders/{ref}/after-sales` | 客，version、line_ref、type、quantity、reason、evidence_refs? | 202，ticket_ref、status、可跟进动作。金额和可退数量由后端计算，业务已受理不等于已退款 |
| OR09 | `GET P/orders/{ref}/payment-attempts/{attempt}` | 客 | 该订单的尝试 state、amount、updated_at、next_action。跨订单组合拒绝。待核对只查账，不新发扣款 |
| OR10 | `GET P/after-sales/{ref}` | 客 | 售后归属、当前状态、退款进度、可补材料范围。场景、技能、实物按原域展示 |
| PY01 | `POST H` | 网关原始请求体与验证头。按 provider、account 选择本区验证器 | 成功或已处理事件返回网关约定回执。无业务统一外层。未核验不写账，暂时存储失败不返回虚假成功。同渠道登记按商户标识联合判重。不同账户的同号通知、订单和流水独立核验。可信但错币种或未匹配的通知进入核查，不自动入账。每家网关在 F11 后补原始样例和确认策略 |
| PY02 | `POST A1/orders/{id}/refunds` | 管 finance.refund，version、attempt_ref、lines[]、amount、reason、evidence_ref? | 202 refund_ref、status=under_review 或 processing。校验原实收、可退余额、已在途申请、押金分类 |
| PY03 | `POST A1/payments/{id}/review` | 管 finance.review，version、decision=approve/reject、evidence_ref、reason | Ack，服务端验证受理主体、账户、金额和独立复核者。覆盖人工到账与申请复核，审批通过不伪造外部退款成功 |
| PY04 | `GET A1/reconciliation`、`POST A1/reconciliation/{id}/resolve` | 管 finance.read/resolve，Page 或 version、resolution、evidence_ref、reason | 异常清单或 Ack。人工处置留审计，不能直接覆盖已发生资金事实 |
| FU01 | `POST A1/fulfillments/{id}/assign` | 管 fulfillment.assign，version、partner_ref、capability_ref、schedule、resource_refs | Ack，确认同市场、同一提供方和可用排期。失败无部分预订 |
| FU02 | `POST A1/fulfillments/{id}/ship` | 管 fulfillment.ship，version、order_ref、units[]、carrier、tracking_no、contract_ref? | Ack，核验到账和必要押金、合同、资产，已占用或在修时拒绝 |
| FU03 | `POST A1/fulfillments/{id}/handover` | 管 fulfillment.handover，version、unit_refs、handover_ref、evidence_ref | Ack，绑定交接凭据，重放不重复登记或分配设备 |
| FU04 | `POST A1/fulfillments/{id}/return`、`POST A1/fulfillments/{id}/inspect` | 管 fulfillment.return/inspect，version、units[]、evidence_ref、inspection_result?、deductions? | 逐台状态、待检或检修明细。检验前不释放为可租，扣款须具备条款依据 |
| FU05 | `POST A1/fulfillments/{id}/complete` | 管 fulfillment.complete，version、receipt_ref | Ack，未结押金、争议、缺失交还或必需验收时禁止完成 |

**国际押金明细**　OR04 仅向本人显示 `deposits[]`。保留 `amount`、`confirmed` 与 `returned` 的含义，只有押金原额全部退回时 `returned` 才为真。可选的 `settlement` 以订单原币种的 Money 对象列出已入账的 `deducted`、`refunded` 和 `balance`。余额等于已收押金减已入账扣损及已退押金。申请和在途退款不计入已退。余额仍有未结部分为 `open`，结清为 `settled`，待核查为 `reconciling`。账目不完整时可仅有核查状态。未收押金或旧版没有该扩展时，客户端保留原字段展示，不推算退款。

**明细**　items 每行包含 `offer_ref, variant_ref, quantity`，可选已验证的 `rental_plan_ref`。同一版本的预览绑定标准化明细、主体、市场、服务地、日期、履约规则、优惠、价格版本和有效期。多规格冲突、原引擎不可处理的组合、混币种、跨时区组合应拆单或返回 422。不得将多个不同 SKU 悄悄合并为第一个。实物下单须有已核实的收货地址，技能单不要求虚构实物地址。订单引用为当前市场的不透明标识，历史本地 ID 需经授权解析。

**预览与提交样例**　以下三个 JSON 分别为合成预览请求、响应、客户确认请求。示例为两台、三天、每日 125.00 元，符合本次测试价目，运装 10.00 元，另付押金 200.00 元。只验证金额拆分，未假设现有国内结算已支持独立运装行。未适配的组合不得放行。

```json
{
  "flow":"rent","area_ref":"area_test_cn","mode":"onsite",
  "start_on":"2027-03-07","duration_days":3,"address_ref":"addr_1",
  "items":[{"offer_ref":"off_1","variant_ref":"sku_2","quantity":2}]
}
```

```json
{
  "data":{
    "preview_ref":"pv_001","expires_at":"2027-03-01T00:05:00Z","terms_hash":"fixture_terms_digest",
    "items":[{"offer_ref":"off_1","variant_ref":"sku_2","quantity":2,"unit_minor":"12500","line_minor":"75000"}],
    "totals":{"currency":"CNY","exponent":2,"goods_minor":"75000","discount_minor":"0","tax_extra_minor":"0","delivery_minor":"1000","service_minor":"0","order_due_minor":"76000","deposit_separate_minor":"20000","funds_required_minor":"96000"},
    "price_versions":["p_1"],"allowed_methods":["corporate"],"requires_login":false,"warnings":[]
  },
  "meta":{"request_id":"trace_004","market":"test-cn","revision":1}
}
```

```json
{
  "preview_ref":"pv_001","terms_hash":"fixture_terms_digest","confirmation":true,
  "contact":{"name":"样例客户","email":"case02@example.invalid","phone":"测试环境已验证号码"},
  "address_ref":"addr_1"
}
```

真实样本由隔离环境生成有效摘要与合成联系方式，不把示意字符串原样传给旧验证器。旧国内标准租赁 `TobOrderController` 的 `grand_total` 与 `deposit_yuan` 分开，`OrderFunds::assertPaid` 另核押金。上例订单支付为 76,000 个最小货币单位，不能把资金合计 96,000 再作为订单扣款且另收押金。若市场采用获批合并收款，合并部分不得再列入另付。

**未知结果与回调**　提交响应丢失时使用同主体、同正文、同键重试 OR02。已发起支付的前端轮询 OR09，不能把回跳页当作到账事实。PY01 必须基于原始通知核验后查询签约账户、外部单号、交易号、币种、金额和内部订单。已取消订单收到成功通知，进入对账而非自动恢复交付。各网关 ACK 按其已确认协议，未确定时禁用该方式，不把测试网关视作生产。

<a id="service-api"></a>
## 8. 正式项目、技能和售后

| ID | 方法与路径 | 身份及输入 | 结果与约束 |
| --- | --- | --- | --- |
| SC01 | `POST P/requests` | 客，original_text、facts、contact、area_ref、consent_version、场景与修订引用、confirmed。可选经核实的 inquiry_ref | 201 request_ref、version、state。若从 IN04 进入，两条路径共用关联与幂等约束。国内有效映射必须符合现有场景来源枚举。不得伪造同意或填入任意来源 |
| SC02 | `GET P/quotes/{ref}` | 客，关联需求归属 | 报价版本、客户可见方案、明细、币种、税费和押金、条款文本、terms_hash、content_hash、有效期、允许动作。无内部成本 |
| SC03 | `POST P/quotes/{ref}/accept` | 客，version、terms_hash、content_hash、confirmed=true | acceptance_ref、state、version。两个摘要均须为服务器所示同版的 64 位十六进制值。改版后必须重新确认 |
| SC04 | `POST P/quotes/{ref}/convert` | 客，version、terms_hash、content_hash、hold_group? | project_ref、order_refs[]、replayed。含资源时必须使用有效组，验证商务确认及客户接受。分单数量依据原场景引擎，重放不新增 |
| SC05 | `GET P/requests/{ref}`、`GET P/requests` | 客，Page | 客户可见需求、补充项、报价引用和已关联项目。待补时不虚构报价 |
| SC06 | `POST P/requests/{ref}/supplements`、`POST P/quotes/{ref}/reject` | 客，补充 version、original_text、facts、note?、evidence_refs，拒绝带 version、两份摘要及原因 | Ack，变更必要条件时旧报价失效，已转项目改走项目变更 |
| SC07 | `GET P/projects/{ref}` | 客 | 项目状态、任务、进度、已脱敏证据、验收模板、未结事项、version 和可用操作 |
| SC08 | `POST P/projects/{ref}/acceptance` | 客，version、items[]，每项 key、result=pass/fail、note?、evidence_refs[] | Ack 与 project_state。模板对应项不可重复。映射给原服务的 evidence_ids 必须经同项目校验，任一失败按规则进入整改 |
| SC09 | `POST P/projects/{ref}/actions` | 客，version、action=change/cancel/after_sale、reason、evidence_refs? | 202 action_ref、effective。申请未生效前不能改变实际排期或视作取消成功 |
| SC10 | `GET A1/requests`、`GET A1/requests/{id}` | 管 scene.read，Page 或详情 | 正式需求、方案、版本与已授权的报价、任务。敏感联系人另查权限 |
| SC11 | `POST A1/requests/{id}/quotes` | 管 scene.quote，version、approved_proposal_ref、price_refs[]、terms_ref、schedule、expires_at | 报价草稿和摘要，审核及客户可见性沿用场景发布流程，不能跳过审核 |
| SC12 | `POST A1/quotes/{id}/holds`、`POST A1/quotes/{id}/release` | 管 scene.reserve，version、resource_refs[] 或 hold_group | hold_group、expires_at 或已释放状态。409 SLOT_TAKEN 不允许只保留剩余一部分资源 |
| SC13 | `POST A1/quotes/{id}/commercial-review` | 管 scene.commercial.review，version、commercial_ref、decision、evidence_ref | 商务状态、支付状态，发起与复核分岗。原配置未开通或缺必要证据不能通过 |
| SK01 | `GET P/skills/{id}/eligibility` | 访或客，model_ref?、firmware?、device_ref? | display、purchasable、deliverable、reasons、allowed_channels。访客不返回设备或客户权益，设备引用须本人登录 |
| SK02 | `POST P/entitlements/{id}/delivery` | 客，version、device_ref、asset_ref、delivery_channel、risk_ack_ref | delivery_ref、status、expires_at?、受控 download_ref?。首期只允许批准的人工交付，不能发出源码资产或别区版本 |
| SK03 | `GET P/entitlements/{id}/downloads/{ref}` | 客，受限凭据，当前资格复核 | 成功为私有文件流，未授权或已过期不传文件。每次重新验权。下载完成不代表安装成功 |
| SK04 | `POST P/entitlements/{id}/installation-report` | 客，version、delivery_ref、device_ref、result、evidence_refs? | Ack，区分客户自报与已证实事实，不把人工回执标为设备端执行成功 |
| SV01 | `POST P/service-tickets`、`GET P/service-tickets/{ref}` | 客，创建时 purpose、project_ref 或 device_ref、area_ref、description、requested_time?、evidence_refs? | 202 ticket_ref、受理状态或本人可见详情。售前走 IN01，实物订单售后走 OR08。现场工单不创建设备远程执行任务 |
| SV02 | `POST A1/projects/{id}/tasks/{task}/complete` | 管 service.task.complete，version、assignment_ref、checks、evidence_refs、note? | 返回任务与项目实际状态。核对前置任务、伙伴、服务地及证据。验收另行执行 |

原场景接口和 A/`Routes/scene-workflow-routes.php` 管理流程仍是业务校验依据。现有需求验证包括 `original_text`（最多 20,000 字符）、facts 数组、`scene-contact-v1`、name 和 phone 等。PC 加密联系邮箱保留在线索域，送入原场景对象仅包含接受的字段。客户实际确认的版本、国际联系规则或 PC 来源无法映射时保留询盘，不冒充旧来源。原 `SceneAcceptanceService::validateItems` 限制 1–50 项、key ≤80、note ≤5000、每项 evidence_ids 最多 30 个且需显式存在。其余项目校验仍由原服务承担。

<a id="ops-api"></a>
## 9. 总部汇总、迁移和接口验收

| ID | 方法与路径 | 身份及输入 | 结果与约束 |
| --- | --- | --- | --- |
| HQ01 | `GET I/metrics/snapshots` | 内，from、to、definition_version、cursor?、metric? | 已批准聚合 items、as_of、coverage、next_cursor。按原币种及当地业务日返回，无明细、联系人或自由搜索 |
| HQ02 | `GET A1/hq/summary` | 管 hq.summary，region?、market?、from、to、metric?、currency? | 按地区、市场、币种、指标分组，含 definition_version、as_of、missing、stale。单区离线显示不完整。明细必须另行切区与授权 |
| HQ03 | `GET A1/migration-batches/{id}/reconciliation` | 管 migration.audit | source_count、mapped_count、quarantined_count、tombstones、source_watermark、writer_epoch、mismatches、state，不含历史正文 |
| HQ04 | `GET A1/audits` | 管 regional.audit，Page、action?、from、to、request_id? | 脱敏动作、目标、结果、时间和原因，不能通过关键词搜索其他市场 |

<a id="api-check"></a>
### 9.1 联调交付要求

1. 每个编号拆成方法级测试。记录路径、请求体、头、主体、状态码、响应字段类型、可空与默认行为、唯一副作用和审计。多方法单元格内每种方法单独登记。
2. 每个资源至少测正常、不可见、其他主体、跨市场及跨区。每个命令另测无授权、同键同内容、同键变更、旧版本、超时未知和开关关闭。对于票据、回调、流和文件按其特殊协议加重放及过期用例。
3. 先冻结旧端样本再做兼容层。旧客户、订单和官网请求不能自动套新响应外层。新增枚举或可选字段要验证现有消费者，删除、改名、语义或单位变化须并行新版本和退回路径。
4. 暂无真实网关、签约、模型、设备或线下证据时只验合成合同和安全拒绝。跨应用集成必须验证受控入口、真实本地 HTTP、Worker、回调签收及浏览器，不能只用模拟通过代替。
5. 按 [05](./05-ENGINEERING-TASKS.md) 归卡，在 [06](./06-ACCEPTANCE-PROGRESS.md#receipt) 记录版本和证据。出现契约缺口时先补本文件和样例，再同步调用方及测试。真实系统落地前仍需复核 Laravel 路由命名、代理匹配、公开缓存和静态回退。
