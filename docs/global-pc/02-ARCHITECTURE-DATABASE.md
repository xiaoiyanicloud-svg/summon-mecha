# 02｜运行架构、数据字典与事务设计

[00 接手入口](./00-START-HERE.md) · [01 产品](./01-PRODUCT-SPEC.md) · **02 数据** · [03 接口](./03-API-CONTRACT.md) · [04 页面](./04-PC-UI-SPEC.md) · [05 任务](./05-ENGINEERING-TASKS.md) · [06 验收](./06-ACCEPTANCE-PROGRESS.md) · [总计划](../global-pc-dual-region-implementation-plan.md#approved-decisions)

**文档状态**　总计划 v1.1 的详细设计。第 2 节是源码事实，其他章节是待实现的设计和验证要求。没有创建数据库、迁移、模型、接口或配置。新表的逻辑字段和索引供实施评审使用，同义能力经核实后可以复用。不得将文档转换为整批建表脚本直接执行。

<a id="topology"></a>
## 1. 运行边界

```mermaid
flowchart TB
    PC["官网三语页面"] --> EDGE["受控入口与市场清单"]
    EDGE --> CONTENT["公开技术投影和原有内容服务"]
    EDGE -->|指定国内路由| CP["CN PC 进程池"]
    EDGE -->|指定国际路由| IP["INTL PC 进程池"]
    M["旧手机三端"] --> OLD["国内旧接口"]
    ADM["同一后台入口"] --> CA["国内原后台"]
    ADM -->|当地登录或授权切换| IA["国际后台"]
    subgraph CN["国内运行环境"]
        OLD --> CS["本区业务服务"]
        CP --> CS
        CA --> CS
        CS --> CD[("国内原经营数据库")]
        CS --> CQ["本区缓存、队列、锁、会话、模型、文件与备份"]
    end
    subgraph INT["国际运行环境"]
        IP --> IS["同版业务服务与国际策略"]
        IA --> IS
        IS --> ID[("国际独立经营数据库")]
        IS --> IQ["本区缓存、队列、锁、会话、模型、文件与备份"]
    end
    CS -->|批准的技术版本与撤回| REL["版本投递"]
    REL -->|核验后落本地| IS
    REL --> CONTENT
    CS -->|聚合快照| REPORT["总部只读视图"]
    IS -->|聚合快照| REPORT
    ADM -->|独立权限| REPORT
```

### 1.1 启动与请求顺序

1. 同一份业务代码生成带版本的产物，各区单独部署和回退。每个 Web、Worker、调度、导入、报表进程启动前绑定唯一运行区、应用密钥和所属区数据库身份。进程没有对区数据库账号。国内旧入口继续用原配置，新增入口校验独立，不让旧请求为查开关访问新表。
2. 核对运行区、配置缓存来源、`DB_URL` 与分字段配置的最终值、实际实例标识、当前库标记及账号范围。比较外部部署登记和库内标记，从备份恢复出来的库不得只凭复制来的标记接流量。启动不一致或迁移未就绪时，新增进程报告未就绪、停止消费，保留国内旧路径。
3. 官网优先匹配现有 HTML/资源及明确保留的 Node 端点。按公开可用市场表把 `/pc-api/v1/{market}/…` 路由到受控目标，清理外部转发头，固定允许的源和主机。受理区复核市场、主机、渠道、会话和受众。客户端无数据库选择权，禁止在请求或任务中切换默认数据库。
4. 区内解析 `market → service_area → channel → locale → actor → policies`。未映射市场、缺失渠道、已暂停城市或跨市场对象均拒绝对应业务。国际区必须在查询前带上市场范围，不能取出全库后在客户端过滤。已停新售市场保留本区历史订单、回调及售后路径。
5. 首次进入后台保留国内旧账户体验。国际专岗只能进入授权主机与市场。切区经一次性凭证到目标主机登录，目标区本地会话不改变原标签页。总部看板走汇总接口，不能借浏览器同时连接两库。`W/server/index.js` 现有 `/admin` 和 `/api/admin/*` 继续按旧维护路径隔离，核心管理端使用受控后台主机。
6. 路由异常时只允许降级到中立公开内容或已确认归属的本区咨询。不得将业务入口、回调、任务、客户令牌和模型上下文改投另一区。国内 PC 进程若过载，单独限流或摘流，预留旧端数据库、连接池、锁和队列容量。

### 1.2 模块落点与资源所有者

| 范围 | 拟增或适配位置 | 所有权和调用限制 |
| --- | --- | --- |
| PC 入口 | B/`config`，S/`Providers/ShopServiceProvider.php`、拟增 `Routes/pc.php`、`Http/Middleware` 中的新校验和拟增 `Services/Region` | 独立注册公开读、客户写、管理、内部和回调组。旧 `Routes/api.php` 不增加全局市场要求 |
| 目录与可交付 | S/`Services/Catalog`、拟增 `Services/Market` | 只读本地发布与供给，返回结构化证据，不能替代交易加锁。公开静态内容无私有经营字段 |
| 客户与项目 | 拟增 S/`Services/Inquiries`，复用 `Services/Scenes` | 联系、历史归档、正式需求与签约事实分别管理，不直接向投影写订单 |
| 小召 | S/`Services/Ai`，W/`server/advisor` 兼容层 | 同一业务判断服务。经营知识、向量或全文索引、工具、模型配置、配额、会话、审计均按区。本地无证据则拒绝 |
| 交易 | S/`Services/Merchant`、`Services/Payment`、`Services/SkillDelivery`、K/`Sales` | 按配置注册适用策略，国内原服务默认不变。国际禁止调用未适配的 CNY 判断。交易核心由 Laravel 本区执行 |
| 后台 | A/`Providers/AdminServiceProvider.php`、`Routes`、`Config`、`DataGrids`、`Resources/views`，B/`config/admin_route_permissions.php` | 国内按最小入口扩展。国际路由逐项登记，所有查询和写操作核验本地角色、市场及对象权限 |
| 任务与文件 | B/`config/queue.php`、`cache.php`、`session.php`、`filesystems.php` 和 `bootstrap/app.php` | 任务队列、失败记录、批次、调度互斥、备份恢复目录、下载域、密钥均独立。同区涉及同库存或同业务去重的锁必须共享，不能按设备类型另起锁 |
| 官网 | W/`server/public.js`、`static.js`、`dochead.js`、`contact.js`、`media-proxy.js` 和 `assets/js` | 渲染及协议适配。不能把一个公共 DATA_DIR 用作两区新客户、经营知识或会话的存储。日志和浏览器错误上报先去除正文、凭据、表单和隐私参数 |

缓存键至少区分环境、区、市场、语言、渠道、服务范围与内容版本，涉及客群价格还需客群或禁止共享缓存。价格、地址、订单、私有媒体及对话按主体授权并禁止公共缓存。用户切换服务地或市场或中止请求时校验响应的当前上下文。旧接口的会话、缓存与加密格式保持不变。

<a id="legacy"></a>
## 2. 旧库兼容基线（已从源码定位，实库未核实）

以下按迁移初始定义和服务引用列出。不能据此认定某次迁移已执行。P00 核对实际引擎、事务、字段类型、非空、字符集、时区、唯一索引、历史空值及重复值，尤其核对后续迁移和本地定制。

| 现有表或服务 | 已核对的细节 | 对新增设计的约束 |
| --- | --- | --- |
| `customers / admins / roles / channels / categories / products / orders / order_items` | K 各包 `src/Database/Migrations` 建表采用 `increments('id')`。客户初始 email/phone 唯一且可空，管理员 email 唯一 | 本地引用匹配无符号 INT，禁止统一改成 BIGINT。检查跨渠道的现行约束。同一国际库客户只存一份本地身份，市场运营仍按业务关系过滤 |
| `customers`、`order_corporate_payments` | S 迁移 `2026_12_29_000001` 增加可空唯一 wechat_openid，wechat_unionid 是索引，非唯一。银行凭证唯一键为 order_id 与 bank_reference，金额为 amount_cents，初始 submitted | 不凭 unionid 或邮箱自动合并。凭证不等于已收，不能仅凭此唯一键防跨订单复用同一流水 |
| `wishlist_items / ecosystem_favorites` | `K/Customer/src/Models/Wishlist.php` 21 明确指向 wishlist_items，K/Customer 迁移 `2023_05_26_213105` 含 channel_id、product_id、customer_id。`S/Database/Migrations/2026_10_20_000001_create_ecosystem_favorites_table.php` 按 customer_id 与 target_type、target_key 存活动和资讯 | 国内商品复用原客户与原商品渠道，不能只复用客户 ID 后新分配一个空渠道。原收藏按三元组判断，新 PC 操作按目的状态幂等。两张表分开读。不要按名称选旧 wishlist 表 |
| 客户地址与资料 | `K/Customer/src/Models/CustomerAddress.php` 19–39 有 address_type=customer 作用域，`S/Http/Controllers/API/AddressController.php` 38–65 拼接多行地址并维护默认地址。`CustomerController.php` 229–285 有微信关联及系统生成的占位邮箱，388–396 仍有国内手机校验 | 地址簿不得包含订单地址快照。国内默认地址与原账一致。国际同库多市场场景要先限定地址归属，不能重用会清空该客户其他市场默认项的全局更新。占位邮箱不作可投递的找回渠道 |
| `merchant_settlements / merchant_settlement_items / merchant_settlement_adjustments` | S 迁移 `2026_11_01_000003` 199–222 与 `2026_12_27_000001` 54–62，`OrderFunds::assertBill`、`MerchantTenantService::confirmSettlement` 基于本地商户单与分单位审核 | 国内只读原账。国际先对照合同、退款调整和账户币种逐项做对账。金额语义或伙伴归属不匹配时不复用分字段自动结算，不把确认对账单当作实际出款 |
| `products / product_flat / product_attribute_values / product_channels / product_categories` | `products.sku` 库内唯一。`product_flat` 按 product_id、channel、locale 唯一。`catalog_brands` 为大整数主键 | 跨库用技术 UUID 和本地映射。单独验证平铺索引、类别、品牌和渠道，不能仅查 ID。S/`Services/Catalog/CatalogBrandService.php` 含订单销量聚合、默认品牌和人民币格式 |
| `merchant_product_exts / merchant_product_skus / merchant_rental_plans / merchant_warehouses` | S 迁移 `2026_11_01_000002/000003`。扩展按 product_id 唯一，SKU 按 seller_id+sku_code 唯一，仓库按 seller_id+code 唯一。商家对象使用大整数 | 一条扩展不能当多市场多卖方价目表。`MerchantLineTerms::resolve` 缺少 SKU 时可能选第一条。PC 多规格须明确选择，海外必须明确仓源 |
| `orders / order_items / order_payment / addresses` | K/Sales 建表 `2018_09_27_113154/113207`。`increment_id` 库内唯一。价格与订单总额含 DECIMAL(12,4)，有 base、channel、order 各币种字段 | 不把小单位整数直接填入十进制总额。整数部分最多 8 位，小数最多 4 位，超限拒绝。新来源另存扩展表，保留旧订单状态和关联 |
| `order_submissions` | S 迁移 `2026_12_27_000001`。`submission` 长 64 为主键，另有 payload_hash 与可空 receipt。`TobOrderController.php` 125–161 按主体和提交键去重并锁行 | 不更改旧摘要算法。PC 外层幂等与旧订单引擎须共用单个事实回执，避免内外各建一单 |
| `payment_transaction / merchant_cash_records / merchant_price_approvals` | S 迁移 `2026_10_15_000001` 约束 out_trade_no 单列唯一，amount 为 DECIMAL(12,4)。`2026_12_27_000001/000003` 现金审核 reference 唯一、active_key 可空唯一，议价 approval_ref 唯一，金额字段以分计 | 不能将两个商户相同外部号直接映射到旧表。`OrderFunds::paid` 按分核验，不能作为任意币种通用判据。国内原议价和实收规则保留 |
| `merchant_orders / merchant_inventory_locks / merchant_order_devices / merchant_after_sales_tickets / after_sale` | 商家单单号唯一。`merchant_order_devices.occupied_serial` 可空唯一。`2026_12_27_000002` 有逐台归还、检验、损坏、超期和关联 binding，售后有 affected_qty | 明确部分归还和部分退款。商家行与 Bagisto 行不可按同一数字 ID 认领。空释放状态需审计 |
| `business_idempotency_keys / business_outbox / business_event_receipts` | S/`Database/Migrations/2026_10_20_100001_create_scene_workflow_foundation.php`。唯一键为主体+操作+键摘要，事件 UUID，消费者+事件 UUID。aggregate_id 为无符号 BIGINT | 可复用基础结构。`SceneOperationsService::consumeOne/replay` 只处理 `scene.*`，不得让旧消费者处理新品类。服务的业务唯一性仍需独立约束 |
| `scene_requests / scene_quotes / scene_quote_acceptances / scene_resources / scene_reservations / scene_projects` | 场景主键使用大整数。报价按 request_id+version，接受按 quote_id，预约按 quote_id+resource_id+hold_group 唯一。`2026_10_21_100008` 增加资源 identity_hash 唯一、SKU 映射及商务关联 | 三列唯一不能防重叠时间，需资源锁及时间判定。转单还依赖 `scene_order_links` 和可能的 `scene_order_parts`。`2026_12_29_100010/100011` 有逐台返库 returned_at 和商务 deposit_minor，保留历史 |
| `skill_versions / skill_assets / skill_entitlements / devices / device_binding` | S 迁移 `2026_09_30_000001`、`2026_10_13_000002`、`2026_10_15_000010/000012`。主键为 INT。商品+版本、非空权益订单行、did 等有本库唯一约束，存在无订单权益路径 | 不据空订单行推定免费许可。每个库唯一不等于全球唯一。`devices` 不能替代确权。`skill_blocklist` 和资格检查始终优先 |
| `ai_conversations / ai_analytics_events` | S 迁移 `2026_10_20_100001_create_ai_conversation_and_analytics_tables.php`。客户与 client_id 组合唯一，分析 event_id 唯一 | 不将 PC 匿名会话塞进旧手机表。独立 PC 会话需要区、市场、主体和版本 |
| 官网文件存储 | W/`server/store.js` 的热文件、归档、变更与删除标记，`store/lead-lookup.js`，`instance.js`。`server/index.js` 启动涉及认证、实例锁与存储初始化 | 先离线折叠和比对，不能启动第二个生产实例作为“只读扫描器”。禁止只搬热文件或导出 CSV 覆盖完整历史 |

## 3. 数据字典约定

**以下全部为拟增或逻辑映射。** P00 先搜索真实迁移、已存在索引与所有消费方。有等价表时记录映射，不为匹配文档机械重复建表。区域库彼此不设外键，表名在两区可以相同。文中字段未特别声明时必填，无默认业务授权。

| 记号 | 含义 |
| --- | --- |
| `u32 / u64 / i64 / bool` | 无符号 INT / BIGINT、有符号 BIGINT、布尔。`→表` 指向本区该表主键，类型同实库。`→表.字段` 同该字段类型 |
| `vN / code / uuid / hash` | VARCHAR(N)，code 为区分大小写的 ASCII VARCHAR(48)，UUID 为 CHAR(36)，摘要为 CHAR(64)。公开资源默认使用随机 `ref:uuid` 唯一，关联 ID 只在内部使用 |
| `time / date / json / enc` | UTC 精确时间、当地日历日期、带 schema 版本的 JSON、按本区密钥加密的敏感载荷含密钥版本。只记录必要字段。时区用 IANA 名称。金额用最小单位整数，币种为大写 CHAR(3)，精度用无符号小整数 |
| `? / U / I` | 可空、唯一键、普通组合索引，括号内按顺序。复合唯一键不依赖多个可能为空的列，缺省范围用非空标准化标识，不能直接用 NULL 表示全区 |
| 通用列 | 除明确单例、游标、关系键外，默认有 `id:u64` 本地主键、`created_at:time`。可变记录加 `updated_at:time`、`row_version:u64=1`，写入带原版本并在同事务递增。经 API 访问的业务对象加 `ref:uuid U`。追加事实只追加、纠错靠新记录 |
| 作用域 | `market_id→business_markets`，`area_id→service_areas`。市场资源查询先依市场和主体过滤。不能只靠裸 ID。`key` 类字段含实体类型时必须限制类型并在事务里核验目标。`actor` 由服务端身份给出 |

本地历史关系默认限制级联删除，账户删除和资料保留按批准政策脱敏或封存。索引长度按目标 MySQL 校验，长请求、规范化范围与高基数外部标识可用定长摘要索引，发生不一致时核对原值后阻止写入，不静默覆盖。

<a id="tables"></a>
## 4. 按阶段设计数据结构

### 4.1 P01–P02　区域、市场与管理员

| 表与位置 | 核心列 | 约束、索引及使用方式 |
| --- | --- | --- |
| `region_identity` 两区 | `id:u32=1, region:code, instance_tag:uuid, environment:code, schema_rev:v64, verified_at:time?` | 单例。仅部署身份写入。region 限 CN/INTL，实例身份与外部清单联合核对，禁用业务接口修改 |
| `business_markets` 两区 | `code:code, country:v2, channel_id→channels, currency:v3, exponent:u32, timezone:v64, seller_org_ref:uuid?, status:code, policy_rev:u64` | U(code)，I(status,country)。市场码在受控入口清单只能归属一个区。停用不清历史。未确认签约主体不得成交 |
| `service_areas` 两区 | `market_id, area_code:v80, subdivision:v80?, city_code:v80?, label_i18n:json, timezone:v64, mode:code, valid_from:time, valid_to:time?, status:code` | U(market_id,area_code,mode)，I(market_id,status,city_code)。mode 为 onsite/remote/shipping，远程不能默认为全球 |
| `market_features` 两区 | `market_id, area_key:v80, entry:code, flow:code, feature:v96, value:json, enabled:bool=false, effective_at:time, expires_at:time?, changed_by→admins` | U(market_id,area_key,entry,flow,feature)。区域上限、市场、服务地和业务权限取交集，显式拒绝优先。默认关闭只约束新路径 |
| `admin_identity_links` 两区 | `issuer:v80, subject:uuid, admin_id→admins, status:code, auth_version:u64, revoked_at:time?` | U(issuer,subject)，U(admin_id)。映射需单独核准。禁止按邮箱自动关联，国际专岗没有国内业务身份 |
| `admin_region_grants` 各授权区 | `subject:uuid, target_region:code, market_key:code, permissions:json, grant_version:u64, valid_from:time, expires_at:time?, revoked_at:time?, approved_by→admins` | U(subject,target_region,market_key)，I(target_region,market_key,expires_at)。明细、汇总、切换、导出、复核不同权限。总部汇总不继承明细 |
| `admin_switch_tickets` 签发区 | `digest:hash, state_digest:hash, issuer:v80, subject:uuid, audience:v120, target_region:code, target_market:code, origin_session_hash:hash, grant_version:u64, expires_at:time, used_at:time?, revoked_at:time?` | U(digest)，U(state_digest)，I(expires_at,used_at)。单次条件更新消费，受众、当前会话及授权版本必须匹配。票据不入链接和日志 |
| `admin_region_audits` 各区 | `event_ref:uuid, subject:uuid, market_key:code, action:v96, target_type:code, target_ref:v96?, result:code, reason:code?, request_id:uuid, occurred_at:time, detail:json` | 追加，U(event_ref)，I(subject,occurred_at)，I(request_id)。只留脱敏差异、授权版本和结果，禁止记录原始票据及客户载荷 |

**市场归属缺口。** 国内原对象按旧链路读取，不给旧记录强填新列。国际同一客户可在授权市场内分别产生订单、线索、工单。优先从订单上下文、询盘或项目事实推导作用域。若国际旧对象无可检索归属，拟增条件表 `regional_object_scopes`，含 `market_id, object_type:code, object_id:u64, ref:uuid, relation:code, origin_ref:uuid, status:code`，U(market_id,object_type,object_id,relation)，I(object_type,object_id,status)，ref 唯一。只作范围索引，展示前复核原归属。没有对应事实时拒绝查询。市场员工看到必要业务资料，不由客户表连带读出其他市场的订单和地址。

### 4.2 P03　版本和本地映射

| 表与位置 | 核心列 | 约束与读取 |
| --- | --- | --- |
| `master_records` 总部发布区 | `master_uuid:uuid, kind:code, source_key:v120, current_version:u64, status:code, owner_id→admins` | U(master_uuid)，U(kind,source_key)。kind 仅 brand/category/model/spec/media/skill，来源键固定，SKU 变更不改 UUID |
| `master_releases` 总部原件及目标签收副本 | `master_uuid:uuid, version:u64, stream_seq:u64, event_id:uuid, action:code, schema_version:u32, payload:json, digest:hash, approved_actor_ref:uuid, published_at:time, valid_until:time?, reason:code?` | 追加，U(master_uuid,version)，U(event_id)，U(stream_seq) 限单一批准公共流。action 为 publish/withdraw。目标只存获准投影和版本元数据，不建立远端外键 |
| `local_catalog_links` 两区 | `origin:code, master_uuid:uuid?, local_kind:code, local_id:u64, accepted_version:u64?, digest:hash?, source_sku_id:v128?, public_ref:uuid, withdrawn_version:u64?, state:code` | U(local_kind,local_id)，U(public_ref)，I(master_uuid,accepted_version)。一个主档可有多本地 SKU。local_only 允许无 master_uuid。linked 禁止缺发布证据 |
| `catalog_sync_cursors` 发送与接收区 | `stream:code, consumer:v60, contiguous_seq:u64, last_event_id:uuid?, last_ok_at:time?, gap_from:u64?, last_error:code?, lease_until:time?` | U(stream,consumer)。发送端事务锁定序列，接收端只推进连续段，乱序撤回先建立禁用屏障。不能用有跳号的数据库自增值断定遗漏 |

获准共享字段为品牌、分类、型号、参数、批准翻译、兼容证据摘要、许可范围、公开媒体标识和技能版本摘要。不得复制成本、经营价、库存、私有备注、销售记录、供应商联系方式、客户、设备确权或授权记录。技术合作需传私有包时，先验证许可和包摘要，再在本区受控存储落地。公开接口不返回可用下载地址。国际本地新增资料如需总部共享，仅提交审核后的技术提案，不能把本地经营记录自动反推到国内。

### 4.3 P04–P05　上架、供给、库存与翻译

| 表与位置 | 核心列 | 约束与索引 |
| --- | --- | --- |
| `site_listings` 两区 | `market_id, channel_id→channels, product_id→products, link_id→local_catalog_links, flow:code, release_rev:u64, status:code, live_from:time?, live_to:time?, reviewed_by→admins?, rank:i64` | U(market_id,channel_id,product_id,flow)，I(market_id,flow,status,rank,id)。每次发布提升版本，核实本地源及三语投影 |
| `regional_partners` 国际 | `market_id, partner_code:v64, legal_ref:uuid, display_name:v200, profile:enc, merchant_shop_id→merchant_shops?, status:code, approved_at:time?, expires_at:time?` | U(market_id,partner_code)，I(market_id,status,expires_at)。签约信息私有。国内复用现有已审核商家，单纯合作申请无供给权限 |
| `partner_capabilities` 两区 | `market_id, partner_kind:code, partner_id:u64, area_id, flow:code, scope_key:v100, mode:code, limits:json, evidence_ref:uuid, status:code, valid_from:time, valid_to:time?, reviewer_id→admins?` | U(market_id,partner_kind,partner_id,area_id,flow,scope_key,mode)，I(market_id,area_id,flow,status)。国内关联本区店铺，国际关联已审伙伴。上限不是可扣库存 |
| `market_offers` 两区 | `market_id, listing_id→site_listings, capability_id→partner_capabilities, sku_kind:code, sku_id:u64, seller_key:v80, source_kind:code, source_key:v96, price_source:code, service_mode:code, state:code` | U(listing_id,capability_id,sku_kind,sku_id,source_kind,source_key)，I(market_id,listing_id,state)。sku_kind 指本地 product/merchant_sku 或已批准服务映射。仅一条库存扣减路径 |
| `offer_prices` 国际 | `offer_id→market_offers, version:u64, tier:code, kind:code, currency:v3, exponent:u32, amount_minor:u64?, deposit_minor:u64?, unit:code, tax_mode:code, tax_bps:u32?, terms:json, valid_from:time, valid_to:time?, approved_by→admins, state:code` | U(offer_id,tier,version)，I(offer_id,tier,state,valid_from,valid_to)。锁供应项后排除有效期重叠。参考价、可成交价与询价分开，未知不能填 0。国内读取原价源 |
| `offer_stock_allocations` 可选 | `offer_id→market_offers, stock_key:v96, warehouse_key:v80, quota:u64, valid_from:time, valid_to:time?, status:code` | 仅多仓或配额确有需要时启用，U(offer_id,stock_key,warehouse_key)，I(stock_key,status)。配额限制可分配数量，实物仍从唯一源扣减 |
| `catalog_localizations` 两区 | `link_id→local_catalog_links, content_rev:u64, locale:v16, title:v200, body:json, seo:json, media:json, status:code, reviewer_id→admins?` | U(link_id,content_rev,locale)，I(locale,status,link_id)。已存在翻译按字段复用。三语必填缺一即隔离，公开 HTML 用受信内容 |
| `catalog_url_aliases` 两区公开投影 | `locale:v16, path:v255, link_id→local_catalog_links, kind:code, canonical_path:v255?, status:code` | U(locale,path)，I(link_id,locale,status)。发布时校验唯一正本、禁止重定向环。公开跨区同路径若指向不同机型先阻断发布，本地独有需全站唯一公开标识 |

销售与租赁可共享产品资料但须分开确认可售量、租期、押金、服务和计费单位。内部日租单位统一为 `unit_day`，单件为 `unit`，服务为 `project`。不把“同名品牌 + 首个 SKU + 首个仓源”组合成隐式供给。服务地、供应项、伙伴、仓源和价格必须在同一市场内可互相核验。

### 4.4 P06–P07　询盘、会话与经营知识

| 表与位置 | 核心列 | 约束与索引 |
| --- | --- | --- |
| `pc_inquiries` 两区 | `market_id, area_id?, kind:code, flow:code?, origin_key:code, source:v120, locale:v16, spam:bool, received_at:time, dup_count:u32=0, last_merged_at:time?, customer_id→customers?, guest_proof_hash:hash?, guest_expires_at:time?, submission_id:v128?, fingerprint:hash, contact:enc, facts:enc, consent_rev:v80?, catalog_rev:v80?, knowledge_rev:v80?, stage:code?, status:code, assignee_id→admins?, first_followed_at:time?, first_quoted_at:time?, deleted_at:time?` | U(origin_key,submission_id) 对非空项目编号有效，限定原来源命名空间且不可随换区重建。I(market_id,status,created_at,id)，I(customer_id,market_id,created_at)，I(market_id,fingerprint,received_at)。项目必填提交号，普通联系用窗口去重。删除后保留必要的去重标记 |
| `inquiry_followups` 两区 | `inquiry_id→pc_inquiries, seq:u64, actor_id→admins, from_status:code, to_status:code, from_stage:code?, to_stage:code?, reason:code?, note:enc?, occurred_at:time, event_id:uuid` | 追加，U(inquiry_id,seq)，U(event_id)，I(actor_id,occurred_at)。跟进更新与首触时间同事务 |
| `inquiry_links` 两区 | `inquiry_id→pc_inquiries, target_kind:code, target_id:u64, linked_by:v96, consent_rev:v80, linked_at:time` | U(inquiry_id,target_kind)，U(target_kind,target_id)。允许的类型仅本区场景需求、合作申请、项目。合作前提与场景前提分别核对 |
| `legacy_import_map` 本地迁移目标 | `source:code, source_ref_hash:hash, source_rev:v96, kind:code, target_ref:uuid?, batch_ref:uuid?, source_digest:hash, tombstone:bool, writer:code, applied_at:time` | U(source,kind,source_ref_hash)，I(batch_ref,tombstone)。原始 ID 与提交号需去重时分不同 kind。保存最新可核对版本，删除标记禁止重放恢复。无归属记录留在原受限位置 |
| `advisor_knowledge_releases` 两区 | `market_id, domain:code, version:u64, digest:hash, index_ref:v160, evidence:json, valid_from:time, valid_to:time?, status:code, approved_by→admins, withdrawn_at:time?` | U(market_id,domain,version)，I(market_id,status,valid_from)，锁市场后切换有效版本。检索索引必须可按已批准版本重建 |
| `advisor_tool_policies` 两区 | `market_id, role_key:v80, tool:code, action:code, allowed:bool=false, scope:json, policy_version:u64, expires_at:time?` | U(market_id,role_key,tool,action)，未登记拒绝。与真实身份、可见对象及业务开关取交集 |
| `advisor_sessions` 两区 | `market_id, area_id?, customer_id→customers?, subject_hash:hash, locale:v16, flow:code, facts:enc, history:enc, consent_rev:v80?, knowledge_rev:u64?, expires_at:time, ended_at:time?` | I(market_id,subject_hash,updated_at)，I(expires_at)。未登录由本区受控访客凭据确定主体。历史限长度及保存期。换主体需重新核验而非仅传会话号 |
| `advisor_decisions` 两区 | `session_id→advisor_sessions, turn_ref:uuid, session_version:u64, knowledge_rev:u64?, tool_policy_rev:u64, evidence_refs:json, decision:code, reason_codes:json, request_id:uuid, duration_ms:u32` | 追加，U(session_id,turn_ref)，I(request_id)。记录引用和结果，不保存原始提示、令牌或联系人。通过授权和当前撤回检查后才允许重放回复 |

**询盘去重和接收方**

- W/`server/contact.js` 63–159 与 `server/store/lead-lookup.js` 23–36 的普通联系按原 receivedAt 而非最后合并时间计算。小于 24 小时且同归一邮箱、来源、角色、语言、正文与垃圾标记才合并。已到 24 小时不合并。原项须有 ID 与来源，排除项目。原子增加重复次数和最近时间，不能拼正文。不同的新请求键触发业务窗口判断，网络原键重放只读回执，不再次加重复数。
- 本区以带密钥的规范指纹进行检索和互斥，锁定后重查有效窗口。首条并发没有可锁业务行时需先争取同一指纹的稳定锁对象，例如在本区幂等存储建专用互斥记录。不能按自然日分桶切断跨午夜的 24 小时窗口。反滥用状态由接收方判定，不信任客户端标记。垃圾项只作受限处置，不通知、不进入正常线索统计。
- 旧项目指纹按 W/`server/advisor/project.js` 120–137 保留原规范化规则。项目提交编号在同一受理来源内唯一，`origin_key` 是服务端分配的固定接收命名空间，旧官网使用同一来源，不允许用用户提交的 source 或切市场另造编号空间。新 PC 键绑定已确定的接收方、市场和主体。重放先核实访问资格，再比较原受理结果，不允许更换提交号绕过删除标记。
- P06 只接收有明确归属的新流量。旧 `/api/contact` 保留受限的提交号查重及原收据查询，已受理记录不向两库广播。P11 对每个已签收来源分区记录唯一写入方、版本和水位。入口与最终写入端都检查分区版本，切换期间拒绝新写或明确暂缓，不在未知结果下改投。若原服务无法阻止并发旧写，先保持原写入方，不能仅凭 Node 本机文件锁宣告切换完成。

**附件归属**　S/`Services/Scenes/SceneAttachmentService.php` 与 `SceneAttachmentUploadService.php` 依赖真实 request_id、策略、扫描、过期与撤销，已有场景附件仍走旧域。不能为上传临时材料伪造场景需求。对尚无等价存储的询盘、核款、售后材料，按需增 `pc_private_attachments`，含 `market_id, owner_type:code, owner_ref:uuid, subject_hash:hash, purpose:code, object_key:v255, digest:hash, bytes:u64, media_type:v100, scan_state:code, policy_rev:v80, expires_at:time, revoked_at:time?`，U(object_key)，I(market_id,owner_type,owner_ref,purpose)，I(scan_state,expires_at)。只关联已存在且有权访问的受理、订单或其他允许对象。隔离区写入后扫描，标记通过才可读取。扫描失败或记录写失败按受控保留策略处理孤立文件，已封存的证据不可自动回收。

### 4.5 P08–P09　订单与国际资金

| 表与位置 | 核心列 | 约束与索引 |
| --- | --- | --- |
| `pc_order_contexts` 两区 | `order_id→orders, market_id, area_id?, source:code, flow:code, channel_id→channels, customer_id→customers, submission_hash:hash, preview_digest:hash, policy_rev:u64, terms_hash:hash, currency:v3, exponent:u32, totals:json, service_timezone:v64, source_quote_id→scene_quotes?` | U(order_id)，U(market_id,customer_id,submission_hash)，I(market_id,flow,created_at,id)。旧国内订单可没有扩展行。普通单摘要绑定单一命令。场景按报价、版本与固定分单标识派生每个子单摘要，整组复用原场景幂等与关联，不能让两个子单共用相同唯一键 |
| `pc_order_line_snapshots` 两区 | `order_item_id→order_items, context_id→pc_order_contexts, offer_id→market_offers?, source_line_key:v96, sku_snapshot:json, quantity:u32, unit:code, rate_rev:v96, amounts:json, schedule:json?, terms:json, digest:hash` | U(order_item_id)，I(context_id,source_line_key)。服务行可使用已验证场景来源。不得根据商品后来改价重算历史明细 |
| `market_payment_accounts` 国际 | `market_id, provider:code, account_ref:uuid, merchant_digest:hash, credentials_ref:v160, currencies:json, methods:json, state:code, accept_new:bool=false, accept_callbacks:bool` | U(provider,account_ref)，I(market_id,state)。只保留本区密钥引用。外部账号固定回调区与主体，停新单不停止存量安全回调 |
| `payment_attempts` 国际 | `account_id→market_payment_accounts, order_id→orders, operation:code, original_id→payment_attempts?, attempt_key:hash, merchant_order_no:v64, amount_minor:u64, currency:v3, exponent:u32, status:code, expires_at:time?, provider_ref:v128?, reviewed_by→admins?, recorded_by→admins?, proof:enc?` | U(account_id,merchant_order_no)，U(order_id,operation,attempt_key)，I(order_id,status)，I(account_id,provider_ref)。一次退款关联原实收。线下核款使用登记与独立审核。客户凭证与财务实收分离 |
| `payment_event_receipts` 国际 | `account_id→market_payment_accounts, event_key:hash, payload_digest:hash, attempt_id→payment_attempts?, provider_tx:v128?, verified_at:time, received_at:time, status:code, result_code:code?, event_type:code` | U(account_id,event_key)，I(attempt_id,event_type)。仅可信事件进入业务收件箱。相同事件号不同内容冻结核查。不同通知号的同一资金事实还需下一层唯一约束 |
| `regional_money_entries` 国际 | `order_id→orders, attempt_id→payment_attempts, account_id→market_payment_accounts, external_fact_key:hash, original_entry_id→regional_money_entries?, kind:code, signed_minor:i64, currency:v3, exponent:u32, occurred_at:time, source_receipt_id→payment_event_receipts?, reviewer_id→admins?` | 追加，U(account_id,external_fact_key,kind)，I(order_id,currency,occurred_at)。按真实资金交易及分项生成稳定键，不按通知号记账。收款拆净商品款和押金，退款、退押、冲正分别引用原项 |
| `reconciliation_cases` 国际 | `market_id, case_key:hash, order_id→orders?, attempt_id→payment_attempts?, reason:code, expected:json, observed:json, owner_id→admins?, status:code, resolution:enc?, closed_at:time?` | U(market_id,case_key)，I(market_id,status,created_at)。待核查事实不触发履约。关闭需记录责任人、复核结论与后续调整关联 |

本表“国际”指国际初始适配范围。国内标准租赁 `TobOrderController.php` 624、755–757、920 将总额与押金分列，`OrderFunds::assertPaid` 另查押金到账。订单网关以原订单应付为准，押金走原商家复核记录。国内对公、网关、退款、现金凭据继续由原账务链路负责，不新建镜像资金台账。新增支付方式只有确认现有结构不足时才引入本区独立映射并验证旧报表与权益判断，禁止双计收入。

### 4.6 P10–P11　项目、技能与总部

| 表与位置 | 核心列 | 约束与索引 |
| --- | --- | --- |
| `project_market_terms` 两区 | `project_id→scene_projects, market_id, area_id, locale:v16, quote_id→scene_quotes, terms_hash:hash, policy_rev:u64, currency:v3, exponent:u32, snapshot:json` | U(project_id)，U(quote_id)，I(market_id,area_id,created_at)。只补原项目缺少的市场上下文，原接受事实仍在场景域 |
| `service_assignments` 两区 | `market_id, project_id→scene_projects, task_id→scene_project_tasks, capability_id→partner_capabilities, assignee_ref:uuid?, starts_at:time, ends_at:time, timezone:v64, status:code, revision:u64, active_key:hash?, evidence:json?` | U(task_id,revision)，U(active_key) 仅生效行非空，I(capability_id,status,starts_at)。改派保留历史，复核人员占用，不可替代资源预约 |
| `skill_market_grants` 两区 | `market_id, skill_version_id→skill_versions, model_key:v96, delivery_channel:code, license_scope:json, asset_digest:hash, evidence_ref:uuid, valid_from:time, valid_to:time?, state:code, reviewer_id→admins` | U(market_id,skill_version_id,model_key,delivery_channel,valid_from)，I(market_id,state,valid_to)。此处 delivery_channel 是获准交付方式，独立于发布通道。许可不替代 `skill_entitlements` |
| `migration_batches` 迁移目标 | `source:code, market_id, partition_key:v80, start_mark:v160, end_mark:v160, manifest_digest:hash, totals:json, state:code, checked_by→admins?, checked_at:time?, writer_epoch:u64` | U(source,partition_key,start_mark,end_mark)，I(market_id,state)。无归属隔离数量按源汇报，禁止把未知客户内容写到目标库 |
| `regional_metric_snapshots` 两区 | `region:code, market_id, day:date, timezone:v64, currency_key:v8, metric:code, definition_version:u64, revision:u64, value:i64, as_of:time, coverage:code, digest:hash` | 追加，U(region,market_id,day,timezone,currency_key,metric,definition_version,revision)，I(market_id,day,as_of)。无币种指标使用固定非空标记。新版本替代旧快照，不累加历史修订 |

总部读取按批准维度生成的快照，主键按外部区域码、市场码、业务日、币种、指标和版本解释，不拿两区数字 market_id 合并。无第三套经营库。按本区口径计算订单数、实收、退款、押金、净额与交付，明确分单去重与业务日。每份汇总注明口径版本、最近完整时间和缺失片段。

<a id="transactions"></a>
## 5. 事务、并发与恢复

### 5.1 命令、重放与跨区消息

- 每次命令先校验当前权限，再按区、市场、主体、操作及幂等键取得唯一记录。旧 `business_idempotency_keys` 的 principal_scope、operation 上限为 100、80，超长范围使用稳定摘要。摘要绑定规范化业务载荷、资源和预期版本，排除重新生成的追踪 ID 与 CSRF 令牌。重复请求只读同主体已有回执，冲突返回 409。不缓存敏感凭证或在重放时绕过撤权。
- 对成功命令在同一事务内写业务事实、必要审计、结果引用和 outbox。业务拒绝必须回滚所有副作用，超时未知先查同键事实。幂等键生命周期覆盖客户端与队列重试，过期后仍以订单、报价、资金事实等业务唯一键防重复。匿名查询凭据在同一已验证主体的会话中管理。
- 复用 `business_outbox` 时消息需含 event_id、origin_region、target、aggregate_type、数字 aggregate_id、aggregate_seq、schema_version、occurred_at、公开稳定标识及 digest。仅登记的命名空间可以发送。`scene.*` 仍由原消费者独占。新 PC、发布、撤回和统计分别配置消费与失败重放权限，队列作唤醒信号，定期扫表兜底。
- 每个消费者先按受众和结构校验，再在**目标本地事务**中写 `business_event_receipts(consumer,event_id)`、本地投影和游标，提交后确认。发送方不以远端 HTTP 成功替代已签收事实。崩溃后按租约重试。多个目标使用独立投递记录或独立签收位置，单一 processed_at 不代表全部到达。
- 顺序示例。目标收到 v3 撤回、v1 发布、重复 v3、补到 v2。先记禁止使用至 v3 的版本屏障，补齐连续游标后仍不恢复 v1/v2。只有后续明确批准的更高版本才可重新发布。相同版本异摘要停止处理并报警。合法全量空集合须带完整性证明与审批，网络空响应不能解释为删除所有商品。
- 受控通信只传获准技术版本与撤回、必要的管理员身份交换、汇总指标及其回执。跨区设备转移是后续能力，首期不传完整确权、客户或申请信息。跨区业务失败只能停在待核实状态，不执行跨库两阶段提交。

### 5.2 交易与资源互斥

| 场景 | 本区原子范围 | 冲突、崩溃或撤销 |
| --- | --- | --- |
| 普通预览 | 只读重算价格、税、押金、时间、SKU 和能力。短期预览绑定本区客户或访客、业务上下文与版本，可使用本区会话或缓存 | 不占库存。预览失效要求重算。访客转登录后重新验证，不把旧凭据升级为下单权限 |
| 标准单 | 先查同键成功回执，再核验当前预览。沿用旧事务锁序，按稳定顺序锁定产品、对应库存、扩展与商家 SKU、价目和必要批准，核实最新状态。调用 `K/Sales/src/Repositories/OrderRepository.php` 的 `createOrderIfNotThenRetry`，保存扩展、锁账、回执及出站事件 | 仓储会发事件且已调用 `manageInventory`。不得为同一库存再减一次。嵌套仓储不重试外层，必要时仅外层以相同键对可重试并发异常有限重试。失败无半单、无新授权、无孤立锁 |
| 共享物理设备 | 沿用 `SceneAssetGuard` 及 `SceneReservationService::lockAndCheck` 对应确权、资源和占用锁。对同一物理设备不同库存视图需映射到同一排他资源 | 区间冲突为已有开始早于新结束且已有结束晚于新开始。有效 held、confirmed 和逾期未返库均按现有规则处理。跨路径互斥无法证明时只询价 |
| 取消与部分归还 | 锁订单、关联商家行、原库存和受影响序列号。核实当前状态、已释放数量、返库与检验逐台记录。维修冻结和可用状态分开 | 只释放该单该批次实际未释放数量。取消、超时和回调竞争后已收款异常进入人工复核，不自动重新发货 |
| 需求转项目 | 通过 `SceneOrderConversionService` 锁定需求与报价，检查接受记录及摘要、商务、必要占用组，建立项目、服务单及可选技能单、关联和市场条款 | 同报价重投返回同一组关联。条款、占用、签约或任一分单失败整体回滚。`SceneOrderTransactionGuard` 不可关闭 |

**锁序以旧端实测为准。** 在 P00 确认 MySQL 隔离级别、引擎、索引与现有锁顺序。不得为 PC 单独添加一把手机端永远不会取得的互斥锁当作并发保护。不要在持有行锁时等待支付、AI、ERP 或文件网络调用。

### 5.3 收付款与技能权益

1. **发起。** 在本区事务创建尝试记录，冻结商户、订单、金额、币种和有效期。提交后才调用外部渠道，超时标记结果待查，以同一外部编号查账。未确认前不自动改走另一渠道再次扣款。国内按既有 `payment_transaction` 与 `order_corporate_payments` 流程执行。
2. **接收。** 由网关和账户定位本区。对原始请求核验签名与商户，按可信外部单号反查本地尝试和订单，不使用请求体提供的内部订单 ID。按现有锁顺序锁定相关订单和尝试，验证币种、金额、状态和可入账额度，消费唯一事件并记录一次资金事实。原始敏感报文不得出现在通用日志。
3. **判款。** 国内 `OrderFunds`、`PaymentCallbackController` 和商家核款规则保持原义。国际建立等价的分区资金判定，映射给实物发货、项目、`SkillEligibility::funded` 和售后。`order_payment` 只表明付款方式，`order_corporate_payments.status=submitted` 尚未复核。国际交易不能直接走写死 CNY 的 `SceneOrderWriter::prepare`。
4. **异常。** 签名失败不进入业务台账。已核验但金额、币种、状态或映射异常的事件记录差异，禁止自动履约。重复通知按原处理结果确认，异号同款按外部资金事实去重。已撤销订单收到真实款项保留资金证据，进入复核，不能以拒收回调掩盖事实。
5. **退款。** 合同金额、已收、已实退、已提交待处理退款和押金余额分别核对。锁定原资金行及退款占用，余额不足拒绝，失败确认后解除占用。真实成功才回写原域退款与对应权益结果，不因为支付通知重复而重发包。撤销和审计使用追加事实。
6. **权限。** 保留 `S/Providers/EventServiceProvider.php` 的创建、取消、场景守卫与技能监听器。`skill_entitlements.order_item_id` 唯一仅保护有订单行的权益。未实收、退款、设备归属改变、失效或被禁用时按当前资格重新判定。原有合法免费和试用通路各自验证，不能由 PC 伪造零价或虚构订单。

### 5.4 设备归属与技能的独立保护

1. `S/Http/Controllers/API/DeviceController.php` 179–187 的登记可调用 `DeviceBindingService::ensureForDevice` 补建记录，`AgentController::register` 另有设备入口。`S/Services/SkillDelivery/DeviceBindingService.php` 168–193 的 `resolveForCustomer` 在历史自报设备没有 binding 时仍可能返回 ok=true。PC 的 GET 只能读，不传 heal=true，不触发确权修复。单看 ok、SN、设备行、登记或订单状态均不授予有效许可。
2. 对要求本区确权的人工交付，至少核验设备属于本客户、binding 存在、为 bound、绑定设备和 owner 匹配，并复查有效 DID、当前绑定时点、适配、授权、实收和禁用。`SkillEligibility.php` 43–62 对设备和元数据有独立规则。原允许的自报登记或人工报告保留语义，不能扩展成已确权、新下载或远程许可。
3. 两个库分别唯一不能证明全局唯一。首期 PC 不提供自动跨区认领接口。国际仅允许有可核验的排他归属依据、在本区有效且获许可的设备。若旧登记、设备注册、批量导入或人工补建仍可在另一区创建同一有效确权，不能对有重叠风险的设备启用国际新增确权和受其约束的交付。记录阻塞并仅提供技术说明、询盘和人工复核，不改变原手机登记路径。
4. 后续 F12 获批后另验转移。候选流程为“申请并核对最小标识 → 原区锁定争议与新授权 → 审批 → 原区停止有效归属并留凭证 → 目标区凭一次性转移凭证复核生效 → 回执对账”。每个阶段按同一申请号幂等，失败保持冻结并核实最后成功环节。恢复原归属前须证明目标未生效或已失效。不得同时激活，不能复制客户、会话或整份权益表。该方案尚未实施，覆盖所有写入入口与跨区信息最小化尚待专项验证。

### 5.5 国际市场、后台和分析的一致性

- 身份交换由签发端原子消费一次票据并签发限定受众的断言。目标端查本地链接和有效市场权限，创建新会话，绑定授权版本。撤权事件先令受影响的新权限失效，受影响区无法取得有效授权证据时拒绝敏感动作，不能因此阻塞国内旧登录。异步导出、下载链接和重放均再查权限。
- 区内所有写入都核对市场与本地对象链。通过订单查客户、从服务单查附件、从 AI 读项目、从通知跳转时均需同样范围。仅有市场 A 权限时，用户搜索、下拉提示、总数、导出和已签链接都不能暴露市场 B。
- 汇总按定义版本计算。已批准指标逐币种各自合计，押金单列。没有完整数据就显示截至时间和缺失。修订按唯一维度覆盖投影，不把旧批次与重算结果相加。历史报表保留 `A/Helpers/Reporting/Sale.php` 的原有口径，基础开票减退款不能直接解释为新现金口径。

<a id="migration"></a>
## 6. 迁移、兼容与恢复操作单

| 时点 | 先决证据与操作 | 停止与回退条件 |
| --- | --- | --- |
| P00 | 记录两仓版本、环境、迁移记录、表引擎、索引、数量级、敏感配置来源、慢查询及连接基线。测试预检先于框架写入 | 同一实例伪装双库、真实连接不明、测试库名冲突未解决时不进行写测 |
| P01 国际从空开始 | 在获准的隔离实例演练从受检结构、必要字典到新表。检查 K/Installer 的初始化清单和 B/`database/seeders`，明确区分渠道、空角色、合法基础配置和示例数据 | 任一国内管理员密码、客户、默认商家、演示订单或未审核供给进入国际环境即停止。禁止克隆国内经营库 |
| P01–P10 国内增量 | 每个功能独立迁移，先增表与必要索引，再上兼容代码，开关关闭，最后按需小批补录。评估锁表与磁盘，旧主键、唯一约束和原默认值保持。查询计划覆盖市场、状态、游标与锁定列 | 旧进程读取失败、锁等待影响国内交易、默认旧路径依赖新表即退应用并停新写。避免删除已提交记录 |
| P03 技术资料 | 分类型生成候选清单，以正式 UUID 匹配本地 ID，核对原 sourceSkuId、品牌、媒体、翻译和许可。首轮只预览差异 | 重复映射、缺失许可、空批次、版本倒退或媒体不可验证时隔离该条，不整批覆盖 |
| P06/P11 询盘 | S0 保存受限来源快照和水位。S1 按源顺序折叠热文件、归档、更新和删除标记。S2 按证据分区并去重，不能判区留原处。S3 预演及比对。S4 经授权暂停该分区旧写、补增量、核对、移交唯一写入方、旧端只读 | 超时按首次受理来源查询。接收新数据后优先回退展示层，不直接恢复旧写。确需回切先停新写、反向核对增量与回执再移交。禁止跨区广播查询 |
| 每次放量 | 按区记录路由、开关、应用与事件版本、迁移批次、上一个可兼容版本、队列积压、水位、待处理付款和回退责任人 | 停新增入口，保存原域回调、退款、撤回和在途履约。若旧版不能理解新事实，保留兼容处理器并向前修复 |

**核对等式**　按最终业务 ID 计数，源有效记录 = 已成功映射的有效记录 + 有明确原因的未迁移记录。删除标记、重复折叠和非法记录另表核对。逐笔核对同项目回执、跟进时间、通知次数、未支付、实收、退款、押金及库存占用，不以总行数相同代替明细核验。所有纠正留依据。`2026_10_20_100002`、`2026_12_27_000001` 和 `2026_12_29_100010/100011` 等迁移包含数据保留约束，回滚不能依赖强制执行 down。

**退出标准**　每次提交设计时附本区实体关系、旧端影响清单、按实际运行版本制定的迁移与回退操作、脱敏的前后对账以及 [06 中 T01/T04/T10–T15](./06-ACCEPTANCE-PROGRESS.md#cases) 的适用证据。上线前在独立恢复目标演练，不能把生产库当作恢复试验场。
