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
