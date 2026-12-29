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
- AD01、AD07 成功时 X-Admin-Scope 是不包含凭据的作用域对照摘要。按本区签发方、区域、主体、授权版本和有效权限生成。页面对照它以处理旧标签，不凭此摘要授权。授权、角色或会话变化时应失效，服务端每次独立核对。切换市场或语言只携带显式目标和语言，未应用的筛选需确认放弃。当前页开关状态筛选只在 sessionStorage 保存 all、on 或 off，按摘要、市场和模块分键。不会读取旧 datagrids 或保存文本草稿。页面离开或隐藏时遮住数据，唤醒、操作前及每 30 秒复核，失败移除界面和定时器。切换地区仍须等待 B 与 C 验收。
- 隔离复测使用 node admin-shell.mjs B 证据父目录 和 node admin-grid.mjs B 证据父目录。关闭 PC_ADMIN_WORKSPACE 后核对国际 /login 拒绝。停止临时国际实例并重放国内登录、列表、个人账户和旧业务。上一版本验证使用同批临时副本和原后台代码，保留所有本区记录，绝不把该流程应用到生产目录。
