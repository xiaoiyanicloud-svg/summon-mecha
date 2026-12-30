# 受控技术目录

## 资料录入与审阅

正式启用前由 F05–F07 指定发布区、审核市场、人员、技术来源、各用途和撤回权。没有这些登记时，所有入口保持关闭。工作台使用本区既有登录和区域权限。部署进程、审核进程各自验证唯一的本区实例，禁止传入目标区库配置。

### 准备

1. 按[区域初始化](./regional-schema.md)安装本区结构，按[权限说明](./regional-admin.md)安装 admin.access、admin.transfers。在发布区对相同部署清单追加模块 catalog.versions、catalog.records，使用 php bootstrap/region-schema.php。再次执行应只校验既有批次。目标区的版本副本仅需 catalog.versions，不复制来源表或总部管理员。
2. catalog.versions 安装 000006。master_releases 每个 UUID 与版本、每个事件、每个连续流序号分别唯一。catalog.records 安装 000007。master_records 以 kind、source_key 唯一，源键由 registry、proposal 或 archive 之一加冒号和不可复用的来源 UUID v4 组成。它只对应经过提名的技术记录，不能拼接商品编号、SKU、客户信息或文件位置。首次提交分配独立随机 master_uuid，后续迭代沿用。master_drafts.ref 唯一，关联本区管理员主体、记录、提交所用行版本与正式版本。三表均无远端外键。旧表未改动。
3. 区域授权通过[后台本区开通顺序](./regional-admin.md)办理。所有操作需区域入口权及同一审核市场授权。提案人与冻结人员分别需要 catalog.master.stage、catalog.master.freeze。审批人浏览需 catalog.master.read。只有明确批准的技术提案进入这个流程。真实系统需在提交前检查标题与来源确实为公开技术内容，字段形状校验不能识别所有自然语言中的个人信息或商业秘密。

### 提交和冻结

- 部署专岗配置 PC_CATALOG_DESK，字段 publisher_region、environment、market、issuer 均与本区登记匹配。PC_CATALOG_INPUT_SHA256 由受信执行端核准每份输入文件的原始字节摘要，包含换行。不能接受网页提供的摘要作为审批。仅在需要提交时打开 PC_CATALOG_INTAKE=true，冻结通路由独立 PC_CATALOG_FREEZE=true 控制。入口为 php bootstrap/region-catalog-draft.php，标准输入一份 UTF-8 JSON，至多 16 KiB。成功退出 0，拒绝退出 1。不得把实际身份资料、密钥或未批准的商品行传入。
- mode=stage 输入 region、market、subject、draft_ref、version、kind、source_key 和 data。subject 来自本区有效身份映射，draft_ref 是本次提案唯一随机 UUID v4，version 首次为 0，后续采用 RL05 返回的当前行版本。完全相同的提案重试返回原提案状态，不会新增版本。变更已受理内容需另行提交。每份主档同时最多保留一份待审稿。
- mode=freeze 只提交 region、market、subject、draft_ref 和当前 version。停收提案时仍可单独启用冻结。已冻结版本不可再申请发布。行版本随冻结和重新提交增长，正式版本只在正式发布或撤回时增长。冻结没有撤回已发布版本的效力。
- data 只允许 titles、technical、scope、valid_until。titles 采用 zh、en、ja 三个短标题，待审时允许缺译，缺失语言在 RL05 明列。scope 以获准的 CN、INTL 为键，值为 display、sale、delivery 的非空无重复子集，不推导其他用途。展示不能授权交付。valid_until 必须为 UTC 整秒时间 YYYY-MM-DDTHH:mm:ssZ，到达该秒即失效。schema=1，带类型、主档 UUID、拟发布版本等一并计算摘要。编码采用 UTF-8、对象键按字节序排序、用途按上述顺序、无空白、中文与斜杠不转义的 JSON。内容只使用整数，不使用浮点数。
- 技术内容按以下表格校验。每行只接受列出的字段。所有 `*_ref` 为随机 UUID v4，`*_sha256` 为 64 位小写十六进制，真实许可、实际字节及可交付性仍需分别验证。联系方式、经营价格、库存、销量、源包、原文件名和目录禁止写入。

| kind | technical | 范围 |
| --- | --- | --- |
| brand | brand_code | 公开品牌代码 |
| category | category_code | 公开分类代码 |
| model | model_code、brand_ref、category_ref | 机型与相应技术主档 |
| spec | model_ref、measurements | 有限整数字段 height_mm、width_mm、depth_mm、weight_g、reach_mm、payload_g、battery_wh、runtime_min、speed_mm_s、degrees_of_freedom |
| media | asset_ref、role、mime、content_sha256、license_ref | public_media，限定 JPEG、PNG、WebP 或 MP4 |
| skill | model_ref、skill_version、channel、license_mode、compatibility_sha256、asset_ref、role、content_sha256、license_ref | finished_package 仅作成品摘要。通道限定 stable 或 beta，许可限定 per_device。待审核通道不自动获得交付资格 |

### RL05

PC_ADMIN_DEPLOYMENT 的 catalog 需显式配置 review=true、publisher_region 及 market。只在本区登记的审核市场可读。访问 A1/masters 和 A1/masters/{ref} 使用 GET、原管理员 Cookie、AD01 返回的 X-Admin-Scope 和明确的 X-Admin-Market。ref 为 master_uuid。列表可按 q 查名称、主档 UUID、来源键和类型，source 指定来源类型，state 限 pending、frozen、published、withdrawn，sort 为 newest 或 oldest。按主档创建顺序翻页，默认 24、至多 48，next_cursor 为空即止。筛选、语言、授权范围或资料行版本变化会使旧游标失效。state 为主档状态，draft_status 为最近提案状态。待审用途、缺失语言、有效期、正式审批用途、最新版本及目标签收分别展示。详情含最近提案与已登记版本。不会输出本地行号、所有人、原始来源键或内部凭据。未签收不能推导目标已应用、已上架或可交易。

回退先停录入，冻结涉及的待审稿，关闭 review，保留资料、签收、审计与版本。不得删表、修改旧产品或用较早资料解除撤回。重新启用前复核发布区登记、来源许可、语言、有效期和岗位。

## 发布与紧急撤回

### 开通边界

1. 在获准的总部发布实例先核对上文的主档、权限、发布版本，再安装 catalog.stream 和 catalog.approval。000008 增 catalog_sync_cursors，用 stream 与 consumer 唯一约束定位水位。000009 增 catalog_release_decisions，事件和提案各有唯一索引，本区外键指向 master_releases、master_drafts 和 admin_identity_links。该表保留本地审核主体与说明，禁止复制给目标区。未获授权的实例不得装载发布配置。
2. 只在 PC_ADMIN_DEPLOYMENT 的 catalog 对象中显式开通对应动作。保留 publisher_region、market 和 review，新增 publish、withdraw 两个独立布尔值。caps 仅指定允许新发布的区域及用途上限。例如隔离样本可按 "INTL" 对应 ["display"] 限制技术展示，不能代替真实许可。未配置时拒绝新发布。每个目标都要在草稿与上限之内，管理端不代填授权。紧急撤回不依赖普通发布开关、当前发布上限或目标在线。
3. 只给获批主体配置 catalog.master.read，按需分别增加 catalog.master.publish、catalog.master.withdraw。经办人不能发布自己的提案。旧 all、管理其他岗位和总部汇总权限均不自动开放这些动作。原国内工作台顶栏的区域面板和专用工作台沿用同一技术资料对话框，不改国内常用菜单。审核时查阅缺译、变更字段、正式版本、目标用途及待签收状态。使用工作台的审核语言与记录中三语内容相互独立。
4. 工作台按操作者当前区域、市场和最新授予范围复核。查询不得跨区域，更新须发送同源 POST、JSON、原后台的 CSRF 令牌、X-Admin-Market、X-Admin-Scope 和 Idempotency-Key。不在链接中传提案、说明或密钥。仅在相同意图下保留原键重试。出现 409 时先重读主档、比对实际版本再决定是否生成新意图。已撤回后重放原正常回执不能恢复许可。

### 请求和事实

- RL01 使用 POST A1/masters/{ref}/publish。输入为 RL05 的主档行 version、draft_ref、digest、approved_scope 和本地 release_note。说明 1–400 字，拒绝控制字符和 HTML 标记。未授权、用途扩大、自审返回 403。缺译、失效或格式错误为 422。摘要或行版本不一致为 409。发布只批准所选用途。若收窄已发布版本有效范围，先完整撤回旧版，再单独提交新提案。这样原本可见、未再被授权的目标也有明确的撤回事实。
- RL02 使用 POST A1/masters/{ref}/withdraw。提交当前行 version、reason 和 scope。原因只允许 license、safety、correction、compliance。scope 必须对应当前版本的全部已批准用途。避免旧标签意外影响另一版本。撤回没有可外发的技术正文，版本递增并冻结同一主档的在审修改。存量合同由相应区域人工核对，禁止删除订单、回执或历史许可记录。
- RL01 返回 201，RL02 返回 200。共同字段有 ref、master_uuid、status、version、replayed、event_id，另分别含 release_version 或 withdrawn_version。version 是本地行版本，其他两者是不可变的正式版本。RL05 的历史项含本地变更说明、范围、事件、版本、摘要和签收进度。代理重放只取原操作回执，仍需当前岗位和入口允许。
- 发布、撤回在同一事务执行主体和主档锁定、版本校验、游标推进、正式版本追加、提案变更、审批留痕、business_outbox 事件写入、区域审计与命令回执。技术公共流为 catalog.v1，发送侧 publisher 行以事务内行锁分配连续序号。数据库自增 ID 不代表连续水位。catalog.publish、catalog.withdraw、skill.release.publish 和 skill.release.withdraw 只供专用目录消费者处理。聚合 ID 为本地主键，跨区身份为主档 UUID。待投递事件只含路由、标识、版本和摘要，禁止外发整行。本区操作成功不等于目标签收，签收不等于当地上架。

### 局部回退

关闭 catalog.publish，保留 review、withdraw、既有审核岗位和撤回通路。核验新发布拒绝，查询当前版本、范围和事件序号，必要时提交获批撤回。保留已受理事件、去重键、签收、冻结记录和审计。若事务失败，先按请求号与原键查证，确认版本、水位、审批和事件一致再恢复。禁止重置游标、删除证据或重新放行已撤回版本。测试入口为 B/qa/global-pc 下 node catalog-publication.mjs B绝对路径 证据父目录，依赖原隔离预检与浏览器环境。

## 本地商品映射

### 安装与职责

在本区按前文校验原渠道字典、地区身份、admin.transfers 和 catalog.versions 后显式安装 catalog.local。000010 新增 local_catalog_links 与 local_catalog_reviews。前者以 local_kind 和 local_id 联合唯一，public_ref 唯一，master_uuid 和 accepted_version 指向本区 master_releases。后者以 ref 唯一，按市场、状态与申请号以及链接、市场和状态索引，关联本区申请人、复核人及成功链接。隔离的申请没有有效链接。一个主档可对应本地多条 SKU，国内和国际各有自己的商品号和公开编号。没有任何跨库外键。

只映射已有实物商品。渠道、分类、品牌选项、商品平铺、SKU 和商品 ID 在本区复核。旧官网 sourceSkuId 可作 source_sku_id 一并保留，不能单凭此字段、同名商品或公共 UUID 反推所有权。产品的基础状态、渠道、售价、库存及客户资料不会从主档导入。映射状态 unlisted 不会关闭原有商品，也不能成为 PC 端上架凭据。商品上架和可售资格有单独的区域策略。

### 审批输入

- 命令为部署岗使用本区受控输入执行 php bootstrap/region-catalog-map.php。仅 CLI，已验证的 PC_REGION_ENABLED、PC_PROCESS_ROLE=deploy、PC_DEPLOYMENT、PC_CATALOG_LOCAL_DESK、PC_CATALOG_INPUT_SHA256 和 PC_CATALOG_IMPORT=true 缺一不可。LOCAL_DESK 指定 region、market、issuer、environment，须与本地运行身份及管理授权相符。使用前文的带外审批规则，由岗位受控通道按单条批准的原始字节注入 SHA-256。不得把通用部署凭据给操作员，或把未经核验的请求自行算摘要后代签。输入由标准输入读取，UTF-8 JSON，至多 16 KiB。
- 共同字段为 mode、region、market、subject 和 ref。submit 要求 catalog.local.submit，另提交 item。approve 要求 catalog.local.approve，另提交上一步返回的 digest，由不同的获授权主体复核本次申请。每次重新检查授权。同一申请人、相同 ref、相同申请内容可以重放，换内容返回冲突。复核回执也仅原复核人可重放。在旧版本、不一致摘要、缺译、越权或关联无效时不得改用其他市场数据补全。
- item 包含 origin、local_id、sku、brand_id、category_id、source_sku_id（允许 null）、master_uuid、release_version、digest 与 version。version 为当前映射行版本，初次为 0。linked 必须指定最新正式机型发布的 UUID、版本、规范化摘要，且目标区域的展示许可仍有效、三语标题齐全。local_only 的三项主档字段须全为 null，要求本地渠道平铺有完整三语。两类来源不能相互覆盖，不能强行替换已关联主档。没有反向写主档、发消息或同步交易数据的路径。
- 校验失败的申请区分无权、请求错误和单条映射隔离。pending 复核后返回 approved 或 quarantined，只有成功时赋予 public_ref。隔离后应先核实本区事实，修正后用新申请号重新报审。事务内保存审批决定、审计和映射，已撤回版本不得靠重试恢复。权限或导入开关关闭时命令退出 1。

### 本区查看与回退

按需在本地管理员进程 PC_ADMIN_DEPLOYMENT 的 catalog 中设置 local_review=true。RL05 沿用 GET A1/masters 及 GET A1/masters/{ref}，显式 source=linked 或 source=local_only，另需 catalog.master.read、catalog.local.read、匹配的 X-Admin-Market 与 X-Admin-Scope。只返回该市场批准过且仍属于本渠道的链接，明细只接受 source。列表可按 q 精确匹配 SKU、旧来源键或公开标识，state 支持 unlisted 或 withdrawn，sort 支持 oldest 或 newest，limit 为 1 到 48，默认 24。游标与作用域、筛选及修订绑定。needs_review 提醒 SKU 变化、审批版本或摘要不一致及撤回，不能作为交易授权。

回退关闭 PC_CATALOG_IMPORT，保留已审批关系、审计、撤回标记和专用撤回通道。按需关闭 local_review。核对已受理申请、商品原价、销售状态和渠道不变，复验原国内请求。恢复前先核对最新撤回水位和许可，再按 ref 查证或重新送审。Q 下 node catalog-links.mjs B绝对路径 证据父目录 使用单独的合成版本与撤回水位测试本地投影，跨区签收另行验证。

## 本区受控素材

### 部署与授权

在 catalog.local 之后按需装载 catalog.assets。迁移 000011 仅增加 catalog_asset_receipts。ref 唯一，每市场、主档和版本仅一个接收凭据。asset_ref 与 state 联合索引，master_uuid 与 version 关联本区正式资料表。skill_asset_id 只用于本区现有资产复核，不在旧资产表上增约束。存储与数据库沿用本区进程登记，未配置时拒绝。素材凭据记录接收事实，不能替代即时的资格检查。

命令 php bootstrap/region-catalog-asset.php 仅限独立部署岗，沿用上一节的区域、市场、审批摘要及标准输入要求。给本地授权人员分别授予 catalog.asset.accept、catalog.asset.verify、catalog.asset.freeze。PC_CATALOG_ASSET_ACCEPT、PC_CATALOG_ASSET_VERIFY、PC_CATALOG_ASSET_FREEZE 均只识别明确的 true。接收与复核必须配置正整数 PC_CATALOG_ASSET_MAX_BYTES，按本区批准的容量限制单个文件。停发时保留冻结开关和对应人员。无需开通旧后台菜单或任何客户路由。

- 所有命令携带 mode、region、market、subject、master_uuid 与正式版本 version。accept 和 verify 另提供 digest（规范化的正式版本摘要）、asset_ref、license_ref、purpose 和 skill_asset_id。freeze 仅另提供接收凭据 ref。同一主体仅能在已登记的本区市场操作，凭据不带文件路径、公开链接或下载口令。
- 媒体用 display、public_media 与空 skill_asset_id，实际类型须符合审批。图片验证格式和尺寸头，MP4 要求对应类型和 ftyp 头。这里只验证文件类型、大小和内容摘要，正式媒体的版权、审核及安全扫描需另有证据。官网原 /media/main 仍仅负责其允许的旧图片，禁止借用它传输私有对象。
- 技能用 delivery 和 finished_package。本地先审核对应版本、资产和机型，填入获准的本区 skill_asset_id。要求已发布、通道与正式版本一致、per_device、已声明 manual、有效的交付范围及机型。复用既有禁用和成品审核，传统文件也须显式为通过状态。源文件摘要、非文件载体、未审目标、机型冲突、待审或禁用时均不能接收。接收不创建技能版本、设备、绑定、客户权益、任务或下载凭证。
- 操作岗通过已批准的受控渠道将待核字节放到本区私有 files 槽位的 catalog-in-加资产 UUID 文件。禁止网络路径、符号链接、硬链接别名或经由公开存储中转。接收检查最新版本、用途、授权和内容，按市场及版本摘要生成本区对象名，以独占方式建档并重新核验。目标对象不能原地替换。事务回滚时若已经生成私有对象但没有接收记录，不能访问该对象。仅相同版本与摘要的有效重试可复核后登记，部分写入或损坏的对象先隔离核查，不能直接覆盖。
- verify 只在本区受控进程重新读取已接收对象并比对，返回审核状态和长度，不传包。每次都重新检查有效期、最新正式版本、角色、许可、审批与文件。到期、撤回、禁用、篡改或冻结时不得凭旧接收回执重新取件。此处不授予客户 SK03 下载、跨区设备许可或远程交付。

### 回退与自测

停 PC_CATALOG_ASSET_ACCEPT 和 PC_CATALOG_ASSET_VERIFY，保留 PC_CATALOG_ASSET_FREEZE、紧急撤回、审计及既有接收事实。按受影响市场和版本冻结，原 ref 重试不重复操作。冻结不可通过重新导入同版解除。复核未影响的素材、原站代理、手机端与国内后台。恢复需重新核验现行批准版本，不因回退恢复已失效的许可。

在 Q 下分别执行 node catalog-assets.mjs B绝对路径 证据父目录 和 node catalog-media.mjs W绝对路径。前者使用合成数据及私有文件，后者通过 W 的 global-pc-lab.mjs 配置全新站点副本与回环上游。真实许可、实际用户取包与交付、跨区投递分别验收。

## 目录专用事件和接收回执

### 运行进程与权限

沿用 catalog.v1 这一条批准流，一个部署环境只指定一个发布方。发布端安装 catalog.approval，所有接收方（含兼任接收方的发布区）在 catalog.stream 与 catalog.assets 之后加装 catalog.consumer。000012 增 catalog_inbox。stream_seq、event_id、主档 UUID 与版本组合分别唯一，另按 confirmed_at 与 stream_seq 索引。技术投影沿用 master_releases，发布区核对原件，外区只追加已核验副本。每区只有本区数据库身份，不能切换成指定的远端连接。

| 进程 | 入口和开关 | 本区读权限之外所需权限 |
| --- | --- | --- |
| 发布方内网服务 | PC_PROCESS_ROLE=http，专用 bootstrap/region-catalog-internal.php，PC_CATALOG_INTERNAL=true。普通发布页另需 PC_CATALOG_FEED=true | catalog_sync_cursors 插入更新、business_event_receipts 插入、business_outbox 更新 |
| 接收方独立进程 | PC_PROCESS_ROLE=worker，PC_CATALOG_WORKER=true，独立运行 php bootstrap/region-catalog-worker.php。普通接收另需 PC_CATALOG_CONSUME=true | catalog_sync_cursors 与 catalog_inbox 插入更新，master_releases 与 business_event_receipts 插入，local_catalog_links 与 catalog_asset_receipts 更新 |

两岗都需启用 PC_REGION_ENABLED 和预检通过的区域配置。仅在独立进程的密钥配置中注入 PC_CATALOG_SERVICE，环境字段 environment，指定发布区 publisher、该区内网 ops_host 对应的 host，以及 channels。channels 以 CN 或 INTL 为键，包含各自独立的 request 和 reply 两个 32 字节随机密钥，均为 64 位小写十六进制。接收进程只持有本区的通道。不得与管理、登录、探针或应用密钥复用。内网网关限制服务来源和请求大小，固定转发到该入口，校验证书，不转发浏览器凭证、用户信息或代理来源头。

### 技术接口

- RL03 为 GET /internal/region/v1/catalog/releases。consumer 必填，cursor 为上次确认的连续位置，默认 0。limit 为 1 到 48，默认 24。withdrawals=1 只取安全撤回，使用独立位置。对正常页，非授权范围内的记录只占一个序号，标记 omitted，不外发主档标识或内容。返回 stream、consumer、cursor、next_cursor、high_water、withdrawals、complete 和 items。完整性标记指当前读取窗口内是否到达发布水位，不表示空包可以删除旧记录。
- 实际投递逐条核对主档、版本、事件、类型、结构、摘要、用途、匿名批准引用和发布时间。只允许 catalog.publish、catalog.withdraw、skill.release.publish 和 skill.release.withdraw。发布方本地的数字聚合 ID 仅与 business_outbox 核对。非目标区不能取到来源键、经办人、审批说明、库存、销售或设备资料。业务表不作整行导出。
- RL04 为 POST /internal/region/v1/catalog/receipts，JSON 传 consumer、event_id、stream_seq、result、local_revision、digest 和可选 gap_from。result 使用已保存的动作 publish 或 withdraw，local_revision 为对应主档正式版本。返回 accepted 与 contiguous_seq。每个目标分别以 catalog.applied.加区域名登记。所有目标的回执已登记才设置对应 outbox 的 processed_at。发布区本身属于目标时也必须有本地签收。
- 服务身份由 CatalogChannel 按环境、主机、方向、双方区域、方法、路径、秒级时间、随机数、规范化请求及响应共同签名。X-Catalog-Time、X-Catalog-Nonce、X-Catalog-Signature 仅供内网，20 秒校验窗口。回包为 data 和 signature，绑定此次请求。接收端执行固定 HTTPS 访问，禁止重定向、代理、Cookie 和用户头。连接 1 秒、总计 3 秒超时。未授权访问隐藏为 404，超限 429，版本冲突 409，未就绪 503。禁止记录密钥、完整报文及私有技术内容。

### 租约与恢复

1. 由本区受管进程周期触发单次 Worker。每次先领 90 秒租约，行版本识别旧进程。撤回与普通页每批最多各 12 个序号，回执最多 12 个。积压时按回执和水位重复运行。部署时另行确认轮询间隔、对时、告警、容量和密钥交接。退出 1 需检查错误码，依赖不可用时退避后重试。
2. withdrawals 水位只代表撤回扫描进度，receiver 才是本区连续进度。先到的撤回先落本区版本，禁用不高于撤回版本的商品映射和素材，并记 gap_from。普通页需逐序号补齐，不允许直接跳到撤回所在位置。原本获准且已撤回的旧版补到时只留历史。乱序插入不会把旧版认作新版本。
3. 在同一事务中写入接收凭据 catalog.received.加区域名、技术版本、去重记录和对应水位。提交后才在网络上确认。应答丢失时以未确认的原记录重发。崩溃时待租约超时后重新领取，不能手工推进连续水位或修改摘要。同版冲突以 VERSION_CONFLICT 留在 receiver.last_error，暂停普通接收。先核查发布原件、接收记录和合法审批，再按独立恢复方案处理，禁止覆盖历史或重置撤回。
4. 局部回退先停 PC_CATALOG_FEED 和 PC_CATALOG_CONSUME。保留内网端点、撤回扫描、已受理回执、既有去重和审计。紧急停单个进程前先确认仍有获批撤回路径。复核原场景队列与原国内请求。故障恢复后先比较两区水位、缺口、撤回、待签收和许可，再恢复普通接收。不得把国际请求转向国内经营入口。

在 Q 下执行 node catalog-stream.mjs B绝对路径 证据父目录。测试使用独立接收进程，本批回环桥承载签名请求到真实隔离 HTTP 服务，不访问线上主机。真实 TLS、正式服务账号、生产调度与密钥交接需另验。

## 初始化、完整性核对和失联

### v0 与 catalog.v1 的边界

W/docs/MAIN-CONTRACT.md 的 v0 商品草案仍是旧站独立能力。旧 server/catalog-sync.js 处理整批 products 和历史文件。server/product-schema.js 的人工编辑允许空列表，同步流程另行拒绝空源。不要把 RL03 的技术事件交给旧同步器，也不要把旧 sourceSkuId 作为签收凭据或恢复授权的依据。官网首页、原咨询和旧目录不依赖内部新服务。旧官网回退遵循自己的版本历史，不能改变区域技术许可。

### 重建与复核

1. 目标区先校验部署身份，备齐获准的角色、模块与当前流配置。新实例由空收件表从位置 0 拉取带签名的历史，逐页落地。先扫撤回，始终维护正常连续位置和撤回扫描位置。没有完整性证明的空响应不得应用。首次确有空集合，仅在发布水位为 0、收件表与正式资料表都为空、响应签名与完整性通过时允许。另需运维按审批单单次注入 PC_CATALOG_EMPTY_APPROVAL（UUID），核对后移除。该标识只用于传递带外批准依据，不能替代审核。
2. 正常增量复用 receiver。失联后保留接收表、连续位置、撤回位置、审批和未确认事件，在恢复连接后继续拉取。不要中断后从头覆盖。若恢复的发布端水位低于现有接收进度，停止并核对两侧记录，禁止空库替换和手工跳过缺失记录。
3. 需要完整复核时，在本区接收 Worker 额外注入一次核对任务的 PC_CATALOG_RESCAN（UUID）。以 verify.加任务编号作为独立复核位置。在普通接收完整后从 0 分页重读，按原序号比对已存指纹、版本、摘要、事件、目标收件凭据和省略标记。使用同一编号运行到 rescan.complete 为真，再移除配置。中断使用原编号继续。新的核对任务使用新编号。这条路径只写自身核对位置与运行状态，不删除、覆盖或重发原有业务。若需要真正重建数据库，须在全新核验过的独立目标实例执行初始化，并对比原库与恢复结果，不能在有业务的库重置。
4. 观测 receiver.last_error、gap_from、last_ok_at、withdrawals 位置、未确认条数及最新撤回结果。只有完整普通页更新有效核对时间。确认冲突或缺口先保留证据，不动历史。若安全撤回先到，其冻结效果不能由后到的旧发布或备份取消。

### 新经营资格与局部回退

在使用已签收技术资料的进程上配置 PC_CATALOG_MAX_AGE_SECONDS，以本区获批的最大核对间隔为准。未配、非整数、非正值以及超过当前 86400 秒技术上限均拒绝。正式间隔和调整上限仍需 F04、F07 的依据。核对超时、上游连接失败、普通页未收齐、缺口或冲突时，CatalogAuthority 停止新经营资格。恢复审批不能仅依赖浏览器展示的历史版本。

CatalogAuthority::authorize 按稳定 UUID、正式版本、规范化摘要和用途检查本区许可，要求签收凭据、可用时限和当前版本有效。目录消费者已安装时，本地商品映射和素材接收、复核也调用同一检查。后续经营层仍需另验 SKU、上架、实际市场、客户和设备权益。每次新售或交付前须再次检查，不得用临时复核结果生成长期下载地址。

显式选择上一版本时，使用受控调用的 prior 参数及确切的已批准版本和摘要。要求当前版及选定版都仍有效、均已领取、用途匹配、类型及许可标识一致，且中间未出现撤回。任何条件不满足均拒绝。不会因网络故障自动启用旧版。回退时停普通导入、撤销新经营入口，保留撤回和复核证据。不得修改客户历史订单或把新权益回填到旧站。

Q 下 node catalog-recovery.mjs B绝对路径 证据父目录 可验证核心链路，node catalog-site.mjs W绝对路径 检查旧站同步、回退及三语浏览器。网站测试只读既有仓库，写入限定在本批标记过的临时目录。
