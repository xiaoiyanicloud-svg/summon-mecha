# 独立区域进程

仅供账号和网络边界均已核实的受控部署。原站入口保持 public/index.php。原手机 API、国内后台和历史任务不会加载本节启动检查。独立池单独映射 bootstrap/region-http.php，文档根目录不得指向项目根。由网关限定完整主机、路径、来源、速率与超时，只向运维网开放就绪查询。不得经公网转发运维请求。

## 登记与接入

- 独立池的进程环境显式设置 PC_REGION_ENABLED=true、PC_REGION、PC_PROCESS_ROLE、PC_RELEASE。配置键为 pc.region_enabled、pc.region、pc.role、pc.release。开关缺省关闭。保留现有单一 DB_CONNECTION=mysql 和各 DB_* 变量，独立 APP_KEY、APP_ENV，调试关闭。进程拿不到对区账号。
- 外部部署控制面向该进程注入 PC_DEPLOYMENT，单行 JSON 对象。使用系统环境，不能从 .env、应用配置缓存、请求头或任务消息取值。仅给运维检查程序提供独立高熵随机凭据的原文。禁止与手机、原内部工具或其他区域复用。
- 启动顺序为载入外部登记，核对准备读取的配置缓存，加载并比对应用配置，约束连接工厂，核对实际连接和数据库授权，读取单例，再启动业务。失败摘除该进程。禁止切换默认库、读写分库和断线后自动改连。长驻消费者使用 RegionRuntime::attach 在内核启动之前绑定指定用途，按任务调用 run，主体按次设置，成功与抛错后均释放。异常连接退出后由进程管理器重启。
- G03 仅接受登记 ops_host 的 GET /internal/region/v1/readiness，无查询串、Cookie 或用户授权信息，Authorization 使用 RegionProbe 和一段 64 位十六进制随机令牌。依赖就绪为 200，不匹配为 503，开关关闭或校验未授权为 404。只返回 ready、schema_rev、release 与 checks。接入前先在受控网络限制探针来源并配置 TLS、限流与超时。返回 200 不代表有可售市场、生产资质或具备放量条件。

| 部署登记字段 | 约束 |
| --- | --- |
| region、environment、release、role | CN 或 INTL、应用环境、构建版本、用途 http / worker / schedule / import / export / report，另设仅用于受控迁移的 deploy。与独立进程绑定值逐一相等 |
| host、port、database、user、account_host | TCP 地址、整数端口、库名、登录名和 MySQL 授权主体的主机部分。均取本区登记。禁止 root、通配账号地址、命名管道、动态 DB_URL 参数和读写重定向 |
| uuid、schema_rev | 本次获准实例的 @@server_uuid 和已完成验证的迁移版本。空标记、未复核、恢复到其他实例或存在多条均不接流 |
| key_sha256、config_digest | 对部署注入的 APP_KEY 完整字符串取 SHA-256 小写十六进制。配置无缓存用 uncached，有缓存使用本区构建文件准确字节的 SHA-256。暂拒绝路由缓存。整个制品和缓存以只读方式挂载 |
| ops_host、probe_sha256 | 仅运维网可达的精确主机，及字符串 ops:readiness:{region}:{ops_host}:{token} 依次替换三项后的 SHA-256 小写十六进制，不含大括号 |

应用账号仅接受 USAGE、精确本库 SELECT 和按表授予的必要 SELECT、INSERT、UPDATE、DELETE。库名含下划线时按 MySQL 权限规则逐一转义。不得授予 region_identity 的写权限，不给全库写入、建表、授权、管理权限或对区权限。只读账户可按表缩小范围。部署身份独立管理迁移与标记，不通过业务 API 操作。旧端账号不交给区域服务。生产登记、权限核查、配置文件保护、网络边界及恢复审批属于接入前置条件。

## 在隔离副本中复查

在 my-bagisto-store/qa/global-pc 目录按 README.md、MOBILE.md 准备 PHP、MySQL 与只含合成资料的临时证据父目录。设置 PC_QA_MYSQLD 为已验证的 MySQL 5.7 mysqld 二进制路径。以下参数 B、W 分别替换为核心后端目录和官网根目录，两个工作区保持独立。不可指向真实服务或数据目录。

```text
node preflight.test.mjs
node outbound.test.mjs W
node identity.mjs B 证据父目录
node schema.mjs B 证据父目录
```

从 P01-B.1 开始使用[独立区域迁移](./regional-schema.md)与 deploy 角色，业务探针使用只读 region 角色，旧 app 和 schema 权限断言保持不变。日志仅保留拒绝类别、指纹、数量和 HTTP 状态。遇到无法核实的实例、权限、缓存或回收条件时停止，不修改真实环境以迁就测试。

## 回退

先从入口摘除本版独立池，停止分发新任务。保留原国内服务和本区域的数据、队列位置及审计记录。下次启动撤销 PC_REGION_ENABLED 并移除运维路由映射。只用本区已兼容且通过同一检查的制品重新接入。恢复库需要新的实例登记和核对，不能直接复用原快照中的单例。

## PC 入口和会话

专用 HTTP 进程使用外部 PC_DEPLOYMENT 追加以下字段。pc_host 是本区客户服务精确主机，须不同于 ops_host。public_origin 是唯一获准的官网 HTTPS Origin，不能含路径或末尾斜线。markets 为本区市场代码至本区渠道代码的对象，缺省无可见市场。示例用 test-cn、test-a、test-b，仅供本批隔离测试，正式值由 F01、F02、F03、F08 决定。官网受控前缀与登记要求见官网 README 第 9d 节。

- currency_exponents 仅登记本区已确认币种代码及其整数精度。新市场还必须关联本区真实存在的渠道及其启用的币种，精度和时区均须有效。登记为空时无可见市场。渠道、国家、语言或客户端传入参数均不授权本地价格、汇率或交易。
- feature_caps 以 rent、buy、skills、develop、parts、support 为键，值为明确批准的 display、consult、quote、order、fulfill 子集数组。缺省全部关闭。例 `{"rent":["display"]}` 仅对测试允许展示。市场还需在 market_features 以星号登记上限，服务地按 area_code 登记同名允许项，两层都须已生效且未过期。order、fulfill 还须有签约主体。最终供给、主体权限、合同和库存另行判定。暂停保留历史上下文，G01 隐藏，G02 不再选新服务地，G04 拒绝新查询。
- 策略或有效范围变化时，在同一事务递增对应市场 policy_rev。市场停用、上限收紧或依赖异常均不得改投其他区域。恢复前核实 F01、F08、F10 和 F11。隔离样本不可导入生产。

| 入口 | 条件 |
| --- | --- |
| GET /pc-api/v1/markets | G01，按登记渠道与已发布状态取本区公开选项。官网只合并受控目标的公开字段 |
| GET /pc-api/v1/{market}/context | G02，核对可选 area_ref 和语言。在每市场独立路径建立仅限当前主机的 Secure、HttpOnly、SameSite=Lax Cookie。返回 CSRF 令牌，不写入公有缓存 |
| GET /pc-api/v1/{market}/service-areas | G04，按市场、时效、有效状态和条件过滤服务地。分页游标绑定区、市场、查询、语言及策略版本，变更返回 409 |
| /internal/region/v1/readiness | G03 仅登记运维身份。客户主机不得访问。其他内网、后台和支付回调在各自专用入口核验，未启用时隐藏 |

区内先匹配市场码和已绑定渠道，再核验服务地、主体和动作。服务地及市场两级上限均生效才返回对应能力，未选服务地时 context 的 features 为空。上限不代表报价或履约承诺。关闭新售不等于撤销有效历史身份。若触发 401 SESSION_EXPIRED，先重新建立会话并确认主体，不自动重试写入。浏览器写入必须带原站 Origin、有效市场 Cookie 和 X-CSRF-TOKEN，旧手机 API 例外不适用。测试专用 session-proof 不在业务路由内。

应用池内文件会话和缓存锁必须按区独立，切勿挂载到另一区。单机测试不构成多节点会话、弹性伸缩或可用性证明。前置网关应限制正文、连接与超时。回退时先摘掉独立 PC 池和对应新路由。保留原国内入口、资料、会话与合法存量业务，禁止把故障请求发往对区。

## P01-C.1 独立挂载和运行配置

只在新增进程启用。每个区域分别提供数据库、凭据、APP_KEY、日志接收、备份和文件访问身份。不可把两个区的私有磁盘挂给一个业务进程。旧手机、原后台和原任务继续使用自己的原配置。独立池当前实现为本地私有磁盘、文件会话与锁、区域 MySQL 队列。多节点部署前须验证同区锁与会话存储的一致性。外部缓存、搜索集群、云桶和生产监控均须依据 F02、F03 单独接入及验收。

1. 独立工作区外设 PC_RESOURCE_ROOT，使用文件系统 canonical 绝对路径，末段固定为 `pc.<environment>.<region 小写>`。Windows 先转长路径。PC_DOWNLOAD_HOST 为本区固定下载主机，不得与客户或运维主机混用。使用 CACHE_STORE=file、SESSION_DRIVER=file、QUEUE_CONNECTION=database。当前禁止沿用未单独复核的 APP_PREVIOUS_KEYS。
2. 在受控卷上为下表每个槽位建立同名子目录，业务进程能读写所需内容。每个子目录随挂载提供仅由部署方维护的只读文件 `.region-pin`。按 UTF-8 无 BOM 保存四行，使用三个 LF，无末尾空行。顺序为资源根末段、该区实例 UUID、槽位名、单独生成的 16 字节随机数的小写十六进制。禁止目录别名、路径跳转和链接。生产通过独立系统身份、挂载和 ACL 限制替换，不依赖应用摘要代替权限边界。
3. 外部 PC_DEPLOYMENT 增加 resources 对象，root 与 download_host 分别精确等于以上独立配置。bindings 为每个槽位名到其标记完整文件 SHA-256 小写十六进制的对象。不得在启动时采信磁盘现值自动补录。独立复核后注入，禁止向客户或对区暴露内容。实例恢复、换卷或更换身份时须重新登记。缺失、串区、重复、损坏以及不匹配均使新增进程无法就绪。
4. 切换前以 G03 检查各区运行状态，再按市场以 G02 建会话。先摘流，再切换文件会话格式，原测试 PC 会话可能需要重新建立。老手机及国内管理 Cookie 无变化。定期在本区回收过期 PC 会话，禁止批量清空缓存、锁、有效会话或待办。

| 槽位 | 使用范围 |
| --- | --- |
| cache、locks | PC 文件缓存及其锁。公开键含环境、区、市场、币种、渠道、策略、语言、服务地、内容版本和筛选，禁止存放私价、地址、订单、私有对话 |
| sessions、views | 市场子目录的 PC 加密会话和本区编译模板，按主机、区域和市场路径约束 Cookie |
| files、exports | 私有文件和导出，未给出公开 URL。RegionalFiles 使用市场、对象、用途和版本定位，签发与读取均需在线核对用户和业务权限。短票有效期 60 秒，不放在 URL、日志或公开缓存。上传扫描和资格由具体功能另行核准 |
| search、knowledge | 搜索投影和本区经营知识的私有本地存储，不跨区查询。业务索引、模型与召回另按专项验收 |
| logs、monitor | 默认运行日志仅保留允许事件和级别，禁止正文、令牌、请求参数和异常详情。本区健康观测目录与运行日志分开 |
| schedule、backup | 专用调度缓存与互斥，任务领取不共享 scene.*。备份目录独立，真实备份介质、保留期限和恢复指标另行验收 |

新增队列的名称为 `pc.<environment>.<region 小写>.events`，只使用已验证的 mysql 连接及本区 jobs、job_batches 和 failed_jobs。新增进程设置 after_commit=true，旧应用保持原值。应用账号按实际用途登记表级权限。老手机下单已在 product_inventories 行上加锁，PC 同库存需用同一数据库行和相同库存源，不可依靠各自缓存互斥。

本区资源失配时仅暂停使用该资源的新入口与消费者，保存业务记录和暂未送达的事件。恢复已核实的上一组资源挂载及对应版本，复核 G03、G02 和旧链路后再逐项接入。禁止回退到对区、自动加载旧凭据或扩大写权限。
