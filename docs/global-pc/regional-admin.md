# 本区后台权限与切换

国内原入口、登录、会话、菜单、搜索、通知、主题和列表不变。新功能默认关闭。此文只描述已实现的技术边界。F05、F06 尚未提供真实授权和工作台安排。

## 本区开通顺序

1. 先核对[运行区](./regional-runtime.md)和[初始化](./regional-schema.md)。部署确认本区数据库、账号、实例、迁移版本及已核实标记。新模块只在该标记已有且身份一致的库内执行，不能与初始字典创建或恢复暂存合为一步。
2. 部署进程仍使用 bootstrap/region-schema.php。向本区 deploy 登记追加 JSON 字段 `"modules":["admin.access"]`，不设置 dictionary。程序只从已登记的清单选择文件，串行加锁。遇到未知模块、已有同名残表、缺依赖或已登记但缺列的批次均停止。迁移成功后再执行只核对。保留旧端迁移清单。
3. 只有本区审批过的管理员才可在 admin_identity_links 关联指定签发方的稳定 UUID。每个本地管理员和主体只允许一个映射，不由邮箱、姓名或数字 ID 推算。身份状态 active 且未撤销才可使用。区域授权要有独立批准人、确切市场、有效区间和版本，不能自批。有关联的原账号删除受外键限制，先核对归属并停用，不级联清除审批来源。
4. 国内进程通过服务端环境 PC_ADMIN_DEPLOYMENT 注入单行 JSON。登记字段见下表。在受控环境同时设置 PC_ADMIN_REGION_SWITCH=true 并核对 admin.region_switch 缓存值。只开启此开关可展示已获准的范围。切换动作在身份和权限矩阵验收前保持隐藏。不得通过客户端头、表单、查询字符串或 Cookie 决定运行区或选库。
5. 禁用时撤回开关并刷新对应进程。清理旧的配置与路由缓存按部署流程另行构建，不能清空运行中的会话、队列或锁。复验旧登录、菜单、订单和销售查询。保留授权记录与版本，不通过恢复旧快照找回已撤的权限。

| 登记字段 | 受控值 |
| --- | --- |
| region、environment、origin | 当前运行区，应用环境，唯一后台源。正式来源需要 HTTPS。testing 隔离副本可用本机 127.0.0.1 临时端口 |
| uuid、database、account、port | 外部登记的本区 server_uuid、库名、完整 CURRENT_USER() 主体、端口整数。只检查本次实际使用的单一读写连接，禁止 root |
| issuer、key_sha256 | 已批准的人员身份签发方，本区 APP_KEY 完整字符串的 SHA-256。禁止传递对区账户、库凭据或密钥 |
| markets | 按 CN 和 INTL 列出的可见市场代码上限。缺省市场不可用。当前区还要核对本地 business_markets 记录。选择列表不代表可销售或履约 |

## AD01 与 U01

GET /{admin_url}/regional/v1/contexts 读取既有 admin 会话，仅返回当前运行区、允许区域、按区的市场、各市场的有效动作和主体授权版本。不含凭据、联系人、本地 ID、授权人或目标区业务数据。不接收额外筛选和客户端指定区域。响应禁止缓存。本组沿用 web 的 Cookie、CSRF 和会话管线，仅对新管理 API 不写上一页地址，避免直达查询改变旧登录回跳。后台入口必须去掉外部转发头，只接收登记过的准确主机与来源。在原页面由服务器生成范围面板，不需要浏览器额外查询。

授权 JSON 使用 schema=1 和 actions 字符串列表。regional.enter 是本区准入条件。展示其他区域同时要求本区和目标有 regional.switch。角色 custom 按动作取交集，原 all 也必须有独立的有效身份和逐市场授权。授权生效区间包含起点、不含到期时刻，均为 UTC。缺少有效本区范围拒绝。原页面遇到附加功能不可用时隐藏面板，不能等待国际服务。

## 迁移和复验

- 2026_12_30_000002_create_admin_region_access 在两区分别执行。admin_identity_links 使用 issuer + subject、subject、admin_id 唯一约束，记录 status、auth_version、revoked_at。admin_region_grants 使用 ref 与 subject + target_region + market_key 唯一约束，按区域、市场和到期时间索引。permissions、grant_version、valid_from、expires_at、revoked_at、approved_by 用于核验。原管理员主键仍为 unsigned INT，外键仅在本库。
- 复验前在 B/qa/global-pc 执行预检，使用受控 PHP、MySQL 和独立 Chrome 环境。将 PC_QA_PLAYWRIGHT、PC_QA_CHROME 分别设置为本机 Playwright 包及 Chrome 可执行文件的绝对路径。运行 node admin-access.mjs B 证据父目录，检查迁移、重复执行、错误身份、受权与未受权页面、撤销与回退。不使用真实授权数据。真实角色分配和人工复核另记。

## 国际版后台入口和模块

复用同一套后台框架、Blade 布局、品牌样式、管理员模型、角色和 DataGrid。国际后台专用 PHP 池只接收本区主机，固定映射 B/bootstrap/region-admin.php。前置 Web 服务只提供已发布的 themes/admin/default 静态依赖，不允许 PHP、安装器、原 public/index.php、存储或其他请求兜底。禁止两个后台域共用会话 Cookie。国际后台域、顾客域、运维域和下载域须分开登记。生产端只用 HTTPS，剥离外部代理头，路由和配置缓存要求见区域运行手册。

- 启动前先确认本区 PC_DEPLOYMENT 为 INTL、role 为 http，独立资源、身份、区域表与 admin.access 已就绪。PC_ADMIN_DEPLOYMENT 的 region 也为 INTL，另传 prefix 对应 APP_ADMIN_URL。后者须为单段、仅含英文字母、数字、下划线或连字符。需要同时打开 PC_REGION_ENABLED、PC_ADMIN_REGION_SWITCH、admin.region_switch 和 PC_ADMIN_WORKSPACE。不启用时无国际后台路由。禁用新入口不会关闭原国内管理能力。
- GET 与 POST /{admin_url}/login、GET /{admin_url}/dashboard、POST /{admin_url}/logout 只在专用池指向新控制器。路径、实际方法和路由名均须符合 AdminHttp 清单。该池不加载原 A/Routes/web.php。登录与退出使用 web 写保护和来源校验。登录节流，先核对本地 admin 凭据、账号状态、身份、角色与授权。用重新生成的加密会话保存版本，Host-only 会话名以 -admin 结尾，根路径、Secure 和 HttpOnly，退出只注销当前登录。没有国内账号回查或顾客令牌复用。
- WorkspaceController 的 MODULES 只登记已实现的只读市场页。角色和本地授权均需具备 market.read，只有 regional.enter 时不显示业务模块。只渲染当前市场，不公开未验证的全局搜索、旧保存条件、通知、下载和批量路由。后续模块逐个验收后才登记。国内原入口不变。
- AD07 的 GET /{admin_url}/regional/v1/markets 仅返回当前主体获准的本地市场与开关投影。可传精确 market 和 page，按市场代码与配置行排序，每页最多 50 行，items 和 next_page。未配置的市场保留一行空配置。字段 ref 为市场公开引用，policy_rev 与 row_version 用于分辨市场与行版本。enabled 只反映当前登记值，不代表下单或供给资格。禁止自由排序、客户信息、导出或任意过滤字段。修改和审计另由 P02-C.1 验收。
- AD01、AD07 成功时 X-Admin-Scope 是不包含凭据的作用域对照摘要。按本区签发方、区域、主体、授权版本和有效权限生成。页面对照它以处理旧标签，不凭此摘要授权。授权、角色或会话变化时应失效，服务端每次独立核对。切换市场或语言只携带显式目标和语言，未应用的筛选需确认放弃。当前页开关状态筛选只在 sessionStorage 保存 all、on 或 off，按摘要、市场和模块分键。不会读取旧 datagrids 或保存文本草稿。页面离开或隐藏时遮住数据，唤醒、操作前及每 30 秒复核，失败移除界面和定时器。交互签发另受下方 U01 开关限制。
- 隔离复测使用 node admin-shell.mjs B 证据父目录 和 node admin-grid.mjs B 证据父目录。关闭 PC_ADMIN_WORKSPACE 后核对国际 /login 拒绝。停止临时国际实例并重放国内登录、列表、个人账户和旧业务。上一版本验证使用同批临时副本和原后台代码，保留所有本区记录，绝不把该流程应用到生产目录。

## 本区受控授权和一次性签发

### 模块与部署边界

在本区基础迁移之后使用 deploy 身份执行 bootstrap/region-schema.php，将 modules 设为 ["admin.access","admin.transfers"]。第一项已部署时可仅指明第二项。2026_12_30_000003_create_admin_region_transfers 新增下表。

| 表 | 关键字段和索引 |
| --- | --- |
| admin_switch_tickets | digest 与 state_digest 分别唯一。issuer、subject、audience、source_market、target_region、target_market、return_key、origin_session_hash、scope_digest、grant_version、generation 绑定单次交接。expires_at 与 used_at 联合索引，subject 与会话摘要及 revoked_at 联合索引。主体外键限制删除 |
| admin_region_audits | event_ref 唯一，按 request_id、主体时间、市场时间检索。追加记录 subject、market_key、action、target_type、target_ref、result、reason、occurred_at、detail。允许的差异只含动作数量、版本、区域、代次等，不记原始票据、客户内容和自由文本 |

专用后台工作进程新增的表级写权限限 admin_region_grants 和 admin_identity_links 的 UPDATE、admin_switch_tickets 与 business_idempotency_keys 的 INSERT 和 UPDATE、admin_region_audits 的 INSERT。首次审批、迁移和应用身份分开。旧国内后台沿用既有本地连接，禁止增加跨区权限。

### 首次绑定和审批

1. 人员审批按 F05 独立完成。输入只来自本地已审批清单。使用独立受限 deploy 进程，核对 PC_DEPLOYMENT 和本地标记。**不提供 Web 端按邮箱、管理员 ID 或姓名关联身份的功能。**
2. 在受控进程中单独注入 PC_ADMIN_PROVISION_ENABLED=true 和 PC_ADMIN_APPROVAL_SHA256。后者是批准文件原始字节（含文件实际结尾）的 SHA-256，只接受从审批通道独立下发的摘要。审批清单由标准输入送入 php bootstrap/region-admin-manage.php，限制 16 KiB，摘要和审批引用不允许由浏览器提供。清单与部署权限分开管理，生产启用需另行批准。
3. enroll 的 12 项为 region、issuer、mode、approval_ref、approved_by、admin_id、subject、target_region、market_key、actions、valid_from、expires_at。mode 为 enroll。approval_ref 是一次性审批 UUID。approved_by 和 admin_id 使用本区已激活的两个不同管理员，保留审批依据。subject 是外部指定的小写稳定 UUID，禁止推算。每条指明一个市场及权限数组，至少含 regional.enter。起止时间用 UTC 的 YYYY-MM-DD HH:mm:ss，授权上界不含到期点。跨区身份和每一笔本区授权须分别独立审批。重复审批、重绑到他人和覆盖已有市场授权都会失败。审批端是首次信任来源，不能以命令执行成功代替人工审批。
4. 使用同一主体新增其他市场时提升 auth_version 并撤销该主体全部尚未消费的票据。撤销后的旧行不会通过重新执行 enroll 复活。

### 受限管理入口

PC_ADMIN_DEPLOYMENT 在原有字段外可增 transfers 对象。各项默认关闭。manage=true 后，仅为指定范围具有 regional.grants.read 的主体显示顶栏授权操作。国际版只显示当前市场的管理入口。这个入口不增加国内常用菜单。操作必须复核变更前后、版本和审批原因。

- AD06 GET /{admin_url}/regional/v1/grants 支持 market、target_region（缺省当前运行区）、limit（1–50）、cursor、q（限定完整主体 UUID）、sort（oldest）。游标只在同主体、当前授权版本、相同查询和区域内有效。服务端先限定本区批准的目标市场，再分页。返回授权行、可选动作和下一页游标。不得向未授权岗位返回人员目录。
- AD06 PUT /{admin_url}/regional/v1/grants/{ref} 必须使用真实 PUT、当前后台会话、来源、X-CSRF-TOKEN、Idempotency-Key 和 JSON。仅 target_region、market_scope（单个原市场）、actions、version、reason。修改必须有读和写权限。只能管理自身有权的完整范围。禁止自批，禁止变更主体或扩大市场范围。增加动作不得比自己的有效期更长。原因只能是 role_change、market_change、leave、review 或 suspension。空动作数组撤销授权。长期授权的设立或恢复仍需独立审核。
- 在事务内锁定并复核操作人、本地角色、身份及目标，复用 business_idempotency_keys。相同主体、操作、市场和键只产生一份回执，原键异文和版本不符为 409。每次变更同时提升当前授权版本和目标主体版本、失效未用票据、记录原因及脱敏差异。只允许在用户复核原意图后用相同键重试。不缓存票据、state 或会话。

### 受控签发和停发

在 transfers 中分别登记正整数 generation、issue=true 和 peer。peer 登记目标 region、origin、prefix，启用接续时可另列该区签发页面的 source_origin，必须是受控的异区独立 HTTPS 主机和固定后台前缀。仅 testing 可以使用回环临时端口。每次停发后再开使用更高的 generation。不得创建到国内库的国际备用路径。

AD02 POST /{admin_url}/regional/v1/switch 仅接受 JSON 的 target_region、target_market、return_key（dashboard）和 version（AD01 的 grant_version）。当前有多个市场时通过 X-Admin-Market 限定已批准的来源市场。来源与目标均要求 regional.enter 与 regional.switch。受原登录、CSRF 和准确同源校验保护。返回一次 POST 的受控目标、表单字段和失效时间。45 秒内相同会话和目标不重签，失败重试不得重放凭据。禁止在代理、错误监控和访问日志记录请求或响应正文，禁止 URL、缓存、本地存储和通用幂等回执携带原始票据。转区交互在 P02-B 与 P02-C 都验收前隐藏。

回退先在所有本区进程关闭 issue 并撤下相关入口。单独批准 mode=stop 的五字段清单（region、issuer、mode、approval_ref、approved_by），由相同受控审批程序执行，批准人须存在本区映射。确认已失效未用票据数、留存已消费票据和审计。关闭 manage 可隐藏新增管理入口。保留原国内岗位、原登录、既有业务会话和撤权状态，复核原业务请求。不得清空会话或将旧强权限快照覆盖回库。

## 后台接续和撤销

### 安装和运行

- 在每区成功加装 admin.transfers 后，用受限部署进程再装 admin.sessions。2026_12_30_000004_create_admin_switch_sessions 创建 admin_switch_sessions。ref 唯一，subject 引用已批准的本区绑定，direction 为 issued 或 received。ticket_digest 在签发侧唯一。session_hash 只存该端后台会话标识的带密钥摘要。market_key、source_version、local_version、expires_at、activated_at、revoked_at 约束有效范围。revoke_event 唯一，revoke_reason、notified_at 用于撤销重试。另有主体会话、有效期、待通知三组索引。专岗后台和内网身份要有本表 SELECT、INSERT、UPDATE，撤销进程只需本区核验所需的读权和本表 UPDATE。不授予修改旧管理员或角色的权限。
- 设置 transfers.exchange=true 需要两端均完成上述迁移和相互授权。peer.origin 是对端接续工作台的固定 HTTPS 源。对端签发页面源不同才登记 peer.source_origin。仅 testing 使用随机回环端口。主机名、后台前缀和路径由部署控制。旧国内后台可以签发，不暴露接续路由。国内接续用独立的受限主机，禁用密码登录，不能访问原国内后台管理路由。国际专岗仍可使用本区登录。两端都用 bootstrap/region-admin.php，启用 PC_ADMIN_WORKSPACE 及本区开关。保留专用主机名与独立 Cookie，使用受控同站的不同主机，切勿通过代理改写 Origin 或混用现有登录域。
- 内网另设只接收管理请求的进程，固定入口 bootstrap/region-staff-internal.php。只映射下述两个 POST 路径。PC_ADMIN_INTERNAL=true、PC_ADMIN_REGION_SWITCH=true、PC_REGION_ENABLED=true、PC_PROCESS_ROLE=http，部署的 PC_ADMIN_DEPLOYMENT 使用本区后台 origin、签发方、账号和对端登记。网关必须禁止公网和浏览器直连，限制服务身份、方法、包大小和访问频率，使用 TLS。业务主机不映射 /internal 或 bootstrap 文件。禁止记录表单、消息体、会话和凭据。
- 只有独立后台、内网交换和撤销进程按需注入 PC_ADMIN_SERVICE。字段 region、environment、host 与当前 PC_DEPLOYMENT 的区域、环境、ops_host 一致，peer 为对端批准的内网主机名。send 和 receive 分别为两个方向的独立 32 字节随机密钥，按小写十六进制注入，互为对端收发。禁止复用业务密钥、客户令牌和数据库凭据。内网 HTTPS 客户端固定证书验证，禁止跟随跳转、代理和发送浏览器 Cookie。更换密钥先停签，协调两端换钥，未通过签名复核的交换一律拒绝。
- 管理界面可用区域须由 F02、F03、F05、F06 独立批准。跨站严格 Cookie 策略、实际域名、代理部署、证书和密钥轮换另验，不能根据回环测试放量。

### 接口

1. AD05 POST /{admin_url}/regional/v1/switch/accept。只接受指定源提交的 application/x-www-form-urlencoded 三字段 ticket、state、return_key。禁用 URL 参数、方法覆盖、文件、附加角色或来源信息。仅专用池的这条预登录路由免原站 CSRF，依靠受众、来源和一次性 state。已登录的目标会话不能被替换。成功在目标区创建独立会话并 303 到固定工作台和批准的市场。失败不得写入浏览器 Cookie。失败后回原页重新确认，不能粘贴或手工转发任何票据。
2. AD03 POST /internal/region/v1/admin/exchange。在本地事务中锁定签发关联、票据与主体，复核版本、受众、来源会话绑定、角色范围、代次与期限，条件更新并写入审计。只传递核准的身份、授权版本、市场、失效时间和撤销关联，不传用户信息或角色表。目标端再锁主体，按本区实际授权复核并限制到该市场，不能继续签发。两区事务独立，签发已消费而目标端失败时不得恢复旧票。关联有效期不超过 30 分钟和本地会话期限。每次接续权限验证均另用 check、audience 复核原关联状态，不能用此查询办理登录。来源不可用时拒绝关联授权，旧国内会话和国际本地专岗不依赖此查询。
3. AD04 POST /internal/region/v1/admin/revoke。只接收签名的 event_id、subject、auth_version、reason。logout 另需 link 且只关闭目标关联。permission_changed、disabled 撤销该主体不高于指定来源授权版本的接续。同一事件同文返回已处理，异文拒绝。审计保留先于接续到达的撤销证据，后续同版旧票不能再开会话。AD03 和 AD04 使用独立服务认证。封包 data 是按顺序编码的路径、环境、发送主机、接收主机、Unix 秒数、带单次 nonce 的命令数组的 JSON 文本。mac 为对原始 data 的 HMAC-SHA256。每次重试换 nonce，保留同一撤销事件。接受时差上限 15 秒。回包用反向服务密钥签名，目的绑定请求路径和本次请求签名。禁止把撤销回包作为交换凭据。
4. HQ04 GET /{admin_url}/regional/v1/audits。只限 regional.audit，按 market、target_region（默认当前区）、from 和 to（含两日，UTC 日期，最多 31 天）限定。支持精确的 action、request_id、q（事件 UUID）、limit、cursor 与 sort=oldest。仅查本区审计库，明确记录目标区域和市场的行才进入结果。只返回事件标识、动作、目标类型、区域市场、结果、原因、版本、发生时间与请求标识。无主体、关联原值、客户、票据或搜索建议。

### 退出和回退

1. 退出立即在本地使关联失效。修改授权同时提高版本、失效签发和关联。原国内退出不等待对端。独立本区 worker 使用 PC_REGION_ENABLED=true、PC_PROCESS_ROLE=worker、PC_ADMIN_REVOKE=true 和相应区域部署身份运行 php bootstrap/region-admin-revoke.php。每次最多读取 50 条未过期未确认记录，无输入载荷。只发送已激活且已撤销的关联。退出 0 表示本批均已确认，2 表示存在待重发项，1 表示部署核验或执行失败。失败后保留本区状态，恢复通道再执行，持续核对待处理量及最老时间。即便未送达，受控权限仍要经 AD03 复核。过期记录保留不删除。
2. 停止新签发、关闭新交互，按上节执行经批准的 stop 清单。核对未用票据和已撤销会话数，让撤销进程处理完有效关联，随后停接续。继续保留审计、已撤权事实和所有旧国内登录。再次启用前提升代次，先核对授权、入口、通道和时钟。绝不恢复旧关联、复制 Cookie 或把失败的请求转向原后台。
3. 隔离复测在 B/qa/global-pc 执行 node admin-exchange.mjs B 证据父目录。PHP 仍禁外发，仅测试入口替换传输介质，由受限管道转入本批两侧内网 HTTP 进程。数据库事务、浏览器、回包签名、未确认的撤销状态与独立 PHP 进程按真实代码执行。

## 区域后台权限和市场上限

### 登记与限制

A/Providers/AdminServiceProvider 在区域开关开启时读取 A/Config/acl.php 与 menu.php 的区域分支。旧调用仍得到原数组。B/config/admin_route_permissions.php 另设 regional_routes。A1 组仅由 RegionalAuthorization 检查登记和本次身份，路由名、请求实方法、路由模板或权限位缺失或不一致时拒绝。AD05 仍只在专用池校验独立的预登录条件。其他区域请求都要有当前有效身份，岗位与授予动作取交集。旧 all 只满足岗位部分。不能将角色名称、主题、顶部区域选择或已加载的按钮视为授权。

新模块需同时登记动作、路径、专岗工作台允许表和必要的菜单。严格限定到已获准的本区市场或明确的管理目标。查询条件、单个对象、批量所选的每个对象、异步消费和文件获取必须分别复核。不得将 HQ 汇总权限当作明细、导出或付款权限。注册后重跑 P02-C 两卡，单独补充该业务对象的正负样本。本期路由和原三份配置基准可在 B/qa/global-pc 用 php -n policy-registry.php 对照。国内业务有独立授权的变更时应先核实原基线和新版本差异。

### AD07

- PC_ADMIN_DEPLOYMENT 新增可选 market_policy，字段 configure 默认为 false，caps 为按业务代码列出的已批准功能上限。只有已安装 admin.transfers 并显式获准管理时才开放写入。专用后台额外与 PC_DEPLOYMENT.feature_caps 取交集。国内后台进程不读取国际运行配置。区域 PC 入口始终独立执行实际部署上限、市场、服务地、主体和业务供给复核，管理员不能用开关替代商品审核、价格、库存或履约确认。
- GET /{admin_url}/regional/v1/markets?market=... 返回有权市场的配置。每行给出服务地、业务、功能、当前状态、版本、can_enable、blocked 和 editable。blocked 区分无批准上限、未开放市场、营业主体缺失、时间窗外、服务地未开、市场级关闭和未登记规则。配置开启也不构成可售承诺。未具备供应时仍须拒绝报价、交易或交付。
- PUT /{admin_url}/regional/v1/markets/{ref}/features 使用 GET 的本区市场 UUID。要求 market.read 与 market.configure，Origin、CSRF、Idempotency-Key、X-Admin-Market、X-Admin-Scope 及当前会话均有效。JSON 只收 area_key、flow、feature、enabled、value、version、reason。area_key 为 * 或本区服务地代码，entry 固定为 pc。flow 为 rent、buy、skills、develop、parts 或 support，feature 为 display、consult、quote、order 或 fulfill。value 仅接受 {"schema":1}。现有记录传 row_version，首次新建不传版本。reason 只收 approval、suspension、supply_change、rollback。未批准上限允许关闭，不能打开。既有未知规则保留，不能降级覆盖。
- 锁内复核身份、市场、区域开关与当前行。先查本主体、本市场、同操作的回执，相同操作可重取既有结果，冲突或版本过期为 409。变更同时递增开关版本和市场 policy_rev，并在同一事务记录目标、服务地、业务、功能、前后状态、原因和审计。写结果不确定时先刷新状态。切勿换键重发未知操作。专岗仅需额外获得 business_markets 的 UPDATE、market_features 的 INSERT 和 UPDATE。不得授予数据定义或其他市场的跨区连接。
- 已获准的人员从顶栏进入配置与审计。三语弹窗只显示有权目标，逐项复核再保存，切换范围前确认未保存内容。HQ04 按 UTC 日期与请求编号复核，分页游标绑定权限和查询。权限不可复核时清空可见内容。国内不新增常用侧栏菜单。

### 关闭与核验

关闭 market_policy.configure 将使新增写入被拒，不改变现有上限。需要回退一项配置时，先按最新授权、现实供给和原记录复核，再用最新版本及 rollback 原因写一笔新变更。不得自动重开已撤销的资格。关闭相关登记或 PC_ADMIN_REGION_SWITCH 前先按上一节停发、失效接续，保留工作台、原国内入口和审计。用 node admin-matrix.mjs B 证据父目录 核实账号、缺失登记、变更前后值、两库及两个国际市场和旧端回退。真实角色和正式上限待 F01、F05、F06、F08 确认。

## P02-C.2  顶栏切换与审计导出

### 切换

原默认值均关闭。身份映射和市场授权均明确、两端内网校验配置及 AD04 撤权通道已就绪时，可在受控环境设置 transfers.issue、transfers.exchange 和 transfers.interactive 三项为 true。来源市场及目标市场都必须包含 regional.enter 与 regional.switch。接续会话不得继续向外签发。

点击切换时先确认尚未提交的编辑，再由新标签提交 AD05。只允许服务器登记的完整主机和固定路径，目标只收到 ticket、state、return_key。签发使用 X-Admin-Market、X-Admin-Scope、版本、CSRF 和原登录，原页面的记录与输入仍留在原标签。目标无响应时保留来源登录，先看目标可用性及签发有效期，不能回退到来源经营库。停交互先关 interactive 和 issue，再执行前述 stop、撤销投递以及对端确认。

### 本地审计文件

这是 HQ04 的受控导出辅助流程。保留 03 中 HQ04 查阅和 98 组合约的原始统计，另登记以下 3 个专用池接口。原国内后台、旧导出路径和普通 PC 池不挂载这三个入口。

1. 在核准实例按 admin.access、admin.transfers、admin.sessions、admin.exports 的顺序加装模块。最后一个对应迁移 2026_12_30_000005_create_admin_audit_exports。检查任务主键、ref 唯一索引、状态和尝试次数、本地会话及过期索引。运行岗增本区 admin_audit_exports 的 SELECT、INSERT、UPDATE。禁止跨库、表级删除、结构修改。存储只用已核实的本区 exports 私有槽位，禁止目录映射至公开服务。
2. 仅在专用环境打开 transfers.manage 与 transfers.audit_exports，同时具备 regional.audit 和 regional.audit.export 才能导出本区获准市场。每次请求都带当前 X-Admin-Market、X-Admin-Scope。始终拒绝来自另一会话、另一区、另一个市场、失效授权或失效接续的引用。ref 不能代替登录。
3. POST A1/audits/exports 使用同源 JSON、CSRF 和 Idempotency-Key。输入为 UTC 日期 from、to，可选 request_id、q（事件 UUID）、action。最长 31 天，单次最多 5,000 条。状态码 200，返回 ref、status、expires_at 和 replayed。同键异文 409，超量或多余字段 422。同一主体最多 5 个未过期排队请求。入队以本次过滤所得最大本地 ID 限制读取上界。输出只包含事件号、本区域、市场、动作、对象类型、结果、原因代号、版本、发生时间和请求号。
4. CLI 专岗在自身部署登记中使用 worker 角色、本区 staff 账号、同一后台主机、入口、服务签名配置与本区独立资源。启用 PC_ADMIN_EXPORT_WORKER=true，执行 php bootstrap/region-admin-exports.php。单批最多 10 项，按任务行上锁，事务内复核主体和岗位权限。接续任务先复查签发方再复核接收记录。权限或来源不可验证时废止任务。单项处理异常回滚后计次，第三次失败保留失败状态并审计。进程中断后可重新领取，只有 ready 状态和已登记摘要的文件可以取回。任务直接进入专用数据库队列，无须放入旧 jobs。退出 0 表示本批正常结束，1 表示环境或批次未获准，2 表示有单项异常需检查。
5. GET A1/audits/exports/{ref} 返回 queued 或 ready、行数、有效期。GET A1/audits/exports/{ref}/file 复核授权、会话、作用域、市场、本区文件完整性和任务绑定后才返回 UTF-8 CSV，未就绪 409。无权或过期 403，不暴露文件路径。工作台通过状态轮询通知完成，关闭对话框、页面隐藏、查询条件变化时终止上一轮显示。文件加密保存，下载响应不缓存。有效期不超过 10 分钟及本区会话配置时长。退出使该会话待办和成品失效。CLI 只回收已登记过期的本地临时密文，不清任务及审计。
6. 回退先关闭 transfers.audit_exports、隐藏入口，停专用消费进程，保留已登记任务和审计。复核权限、文件、处理水位和有效期后再恢复。不能批量恢复授权或续期。正式文件留存、主机、证书、岗位与并发预算待 F02–F06。

验证入口位于 B/qa/global-pc。先执行隔离预检，再执行 php -n policy-registry.php 及 node admin-matrix.mjs、admin-exports.mjs、admin-tabs.mjs、admin-pressure.mjs。各 Node 脚本单独带 B 绝对路径与证据父目录。仅使用通过预检的回环实例。压力采样应单独运行，用 compare-load.mjs 核对原始窗口和 P00 的六类分布。

### 可选的依赖副本复用

连续测试可先执行 node vendor-slot.mjs create B，使用输出的临时标识给 QA 启动进程单独设置 PC_QA_VENDOR_SLOT。默认不使用。每次仍需完整的实例预检、合成数据、独立应用副本、凭据和区域资源。仅允许同一主机、同一来源依赖、两套实体副本、单批独占。来源、初次复制、取回、归还时逐路径核验内容摘要。遇到同名占用、目录连接、异常类型、额外文件或摘要不匹配立即停用。禁止把标识当作区域授权或传给业务进程。

测试完成后执行 node vendor-slot.mjs dispose 临时标识，仅在无占用、归属正确且内容匹配时回收本批两个依赖目录。不得操作原 vendor。node --test vendor-slot.test.mjs 验证错误来源、副本改动、额外文件、重复占用和异区副本不变。
