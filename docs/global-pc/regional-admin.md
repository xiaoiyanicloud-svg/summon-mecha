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
