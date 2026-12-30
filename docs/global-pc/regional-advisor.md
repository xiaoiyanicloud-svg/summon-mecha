# 区域小召知识管理

仅适用于新区域进程。默认不配置。审批前不能设置正式市场参数。

## 受控发布

按区域身份及市场限制 PC_KNOWLEDGE_ADMIN_MARKETS，另用 PC_KNOWLEDGE_WRITE_MARKETS 控制草稿、发布和重建。撤回需保留读权限及专门的 advisor.withdraw。原手机同步和官网旧知识文件均不作为新索引。AI01 侧仅查询 PC_ADVISOR_POLICY 中 knowledge.technical、knowledge.business 获准的范围，并继续核对工具权限。

1. 在许可工作台按市场、domain 单独递增 version。有效时间用 UTC 整秒 ISO 字符串。每版一至三十二条，整体最多 16 KiB。evidence_refs 按条目首次出现次序填入无重复的批准证据 UUID。
2. 每项都有 ref、flow、keywords、evidence_ref。关键词为不含空格的文字、数字及点横线，中文及日文优先使用二至四字词，英文按词匹配。technical 另填 master_uuid、version、digest，只接受 P03 当前获准展示的品牌、机型、参数和技能。business 另填 topic 和三语 guide，限定为 intake、visit、installation、compatibility、manual_quote、returns、maintenance 之一。只放经审查允许公开的本地办理说明，不准出现可售性、报价、履约承诺、个人资料或私有成本。
3. 独立发布人核对三语原文、证据和摘要。在生效窗口确认精确版本。按同市场和知识域替代，撤回不恢复早期记录。重建从当前已批准的不可变加密正文生成局部词条。当前市场不可用、记录过期、索引不可用、技术授权失效时均不得切至其它市场。
4. 确认后再执行 T09，覆盖同词双库、同库双市场、撤回前后对话重放、无权工具、离线降级与跨市场切换。
