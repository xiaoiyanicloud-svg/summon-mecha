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
