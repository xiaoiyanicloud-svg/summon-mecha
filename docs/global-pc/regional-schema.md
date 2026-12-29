# 区域结构安装与增量升级

本说明用于隔离验收。正式实例的地址、角色、备份、资源权限、市场和操作窗口均未批准。遵守[进程登记](./regional-runtime.md)，不将生产连接参数复制到测试环境。

## 依赖与路径

原框架 285 条迁移按原顺序执行。只读清单见 [RegionalBaseline.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalBaseline.php)。清单按文件路径索引，安装器按原文件名核对迁移记录，禁止在原库重放基础种子。

| 来源 | 迁移数 |
| --- | ---: |
| B/database/migrations | 8 |
| K/Attribute | 12 |
| K/BookingProduct | 8 |
| K/CMS | 3 |
| K/CartRule | 7 |
| K/CatalogRule | 5 |
| K/Category | 4 |
| K/Checkout | 9 |
| K/Core | 20 |
| K/Customer | 9 |
| K/DataGrid | 1 |
| K/DataTransfer | 2 |
| K/GDPR | 1 |
| K/Inventory | 1 |
| K/Marketing | 7 |
| K/Notification | 1 |
| K/Product | 32 |
| K/Sales | 21 |
| K/Shop | 122 |
| K/Sitemap | 2 |
| K/SocialLogin | 1 |
| K/Tax | 3 |
| K/Theme | 3 |
| K/User | 3 |

新结构只在独立部署命令中按批次执行。常规 migrate 不递归发现 S/Database/RegionalMigrations。第一批为 [2026_12_30_000001](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000001_create_regional_runtime.php)。既有 channels.id、admins.id 为无符号 INT，新增本地主键除单例以外均为无符号 BIGINT，外键禁止级联删除。

| 顺序 | 表和用途 | 索引与约束 |
| --- | --- | --- |
| 1 | region_identity，进程校验的库内登记 | id 主键固定为 1。仅部署登录主体可新增或更新，禁止删除，3 个 BEFORE 触发器阻止旧广权限应用账号改写 |
| 2 | business_markets，市场、渠道、三语名称、时区、币种、精度、签约归属与上限版本 | ref 与 code 各自唯一，status + country、channel_id 索引 |
| 3 | service_areas，服务范围、地域、方式、状态和有效期 | ref 唯一，market_id + area_code + mode 唯一，market_id + status + city_code 索引 |
| 4 | market_features，市场、服务地、入口、业务、版本化配置值与操作人 | market_id + area_key + entry + flow + feature 唯一，changed_by 索引，enabled 默认关闭 |

## 分区安装要求

1. 每区独立启动。沿用原框架结构或在全新目标上先建立基础结构。不得从经营快照派生测试资料。国内既有目标跳过空库初始化。部署进程使用独立的 PC_PROCESS_ROLE=deploy 与同名用途登记，PC_REGION_ENABLED=true，schema_rev 为 pc-1。库、端口、实例 UUID、缓存摘要、环境、密钥摘要及部署版本必须校验。只接受实际登录者与 MySQL CURRENT_USER() 一致的精确账号。不得使用共享账号或通配登录。
2. 仅在本区准确库名上给临时部署账号 SELECT、INSERT、UPDATE、DELETE、CREATE、ALTER、INDEX、REFERENCES、TRIGGER。禁止 DROP、全局或可转授权限。业务池不接受该凭据。部署身份需稳定保留为触发器定义者，退出部署窗口时收回进程凭据。更换定义者或目标实例需重新审批，不能让恢复库照搬单例。
3. 对已安装核心字典的库不提供 dictionary。专用空结构路径才在外部部署登记中配置 dictionary，字段 locales 和 currencies 是经审核、依优先级排列的非空代码数组。此次国际样本使用 en、ja、zh_CN 和 USD、JPY，仅作隔离技术演练。原框架渠道、库存、客户、商品、订单、管理员等任一已存在即拒绝。只允许系统迁移 2023_09_20_102635 形成的唯一 manage_stock 初值，原字典种子将其映射到 id 28。在没有业务引用时建立框架属性、根分类、语言、货币、国家地区、客户组、角色和空渠道关系。
4. 隔离验证通过 QA 的 deploy.php 调用和 B/bootstrap/region-schema.php 相同的 RegionRuntime、RegionalSchema 逻辑，并额外核实目标进程、磁盘标志及权限。命令只在已登记的专用 CLI 上可用。用库级命名锁串行化。执行前确认 285 条基础记录和四表不存在。对已完成同版只校验，不自动修正错误标记，不重复写入。校验结构、触发器和字典后再持久化本实例的单例。运行时同时检查版本、原迁移日志、关键列和单例。
5. 全部新增能力关闭时回放国内原业务。部署核实无误后才允许探针接入，仍不代表已开放经营。PC 网关与迁移工具分别受控。

## 明确排除

- 不执行整个 Installer DatabaseSeeder、User/AdminsTableSeeder、样例商品和主题、CMS、社交登录、示例库存、配置中心示例、真实财务、客户、历史对话、外部令牌或密钥导入。保留框架原迁移自动登记的 Birthday 事件类型，不生成营销活动、客户或外发。
- 原 ChannelTableSeeder 会关联固定库存源，原库存种子会写入启用的示例地点。新字典改为建立只有币种、语言、根分类的频道关系，库存源为空。RolesTableSeeder 仅在确认管理员和角色为空后用于基础角色字典，不生成登录身份或跨区授权。
- 旧框架原有清表式种子不适用于非空库。任何未列明的旧库数据、合同、账户、业务资料及开放规则不进入新实例。正式供应和币种未获批时不开放销售。

## 失败与回退

MySQL DDL 可能分步提交。任一步失败即停止接入，保留迁移记录和已经创建的对象。已出现同名表却未完成该批、标记缺失、触发器缺失、非本区实例或字典冲突时不得自动补登记。对比本区迁移记录、结构、外键、旧业务摘要和日志后另做经批准的修复迁移。原国内池可保持运行。回退使用入口和兼容应用版本，不执行 down 删除结构，不改写订单、队列、退款或审计。
