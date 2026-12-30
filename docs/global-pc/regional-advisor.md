# 区域小召知识管理

仅适用于新区域进程。默认不配置。审批前不能设置正式市场参数。

## 受控发布

按区域身份及市场限制 PC_KNOWLEDGE_ADMIN_MARKETS，另用 PC_KNOWLEDGE_WRITE_MARKETS 控制草稿、发布和重建。撤回需保留读权限及专门的 advisor.withdraw。原手机同步和官网旧知识文件均不作为新索引。AI01 侧仅查询 PC_ADVISOR_POLICY 中 knowledge.technical、knowledge.business 获准的范围，并继续核对工具权限。

1. 在许可工作台按市场、domain 单独递增 version。有效时间用 UTC 整秒 ISO 字符串。每版一至三十二条，整体最多 16 KiB。evidence_refs 按条目首次出现次序填入无重复的批准证据 UUID。
2. 每项都有 ref、flow、keywords、evidence_ref。关键词为不含空格的文字、数字及点横线，中文及日文优先使用二至四字词，英文按词匹配。technical 另填 master_uuid、version、digest，只接受 P03 当前获准展示的品牌、机型、参数和技能。business 另填 topic 和三语 guide，限定为 intake、visit、installation、compatibility、manual_quote、returns、maintenance 之一。只放经审查允许公开的本地办理说明，不准出现可售性、报价、履约承诺、个人资料或私有成本。
3. 独立发布人核对三语原文、证据和摘要。在生效窗口确认精确版本。按同市场和知识域替代，撤回不恢复早期记录。重建从当前已批准的不可变加密正文生成局部词条。当前市场不可用、记录过期、索引不可用、技术授权失效时均不得切至其它市场。
4. 确认后再执行 T09，覆盖同词双库、同库双市场、撤回前后对话重放、无权工具、离线降级与跨市场切换。

## 模型与工具授权

000031 增 advisor_tool_policies、advisor_policy_history。PC_ADVISOR_POLICY_MARKETS 允许有 advisor.policy 授权的操作员按市场查看、登记关闭项及禁用，开放还需 PC_ADVISOR_GRANT_MARKETS。先登记 guest 或 customer，action 限 technical.read、business.read、supply.lookup、order.status、model.extract，scope 为 flows 清单和 UTC 整秒 ISO expires_at。知识开关、business_tools、model 分别与有效策略相交。未配置拒绝。订单状态仅 customer 可用，提交 tool.action 与 tool.object_ref，拒绝原始自增编号和跨主体信息。

PC_ADVISOR_MODELS 按本市场配置 zone、approval_ref、processing=local_extract、port、credential、consent_rev、until（UTC 秒时间戳）。凭据只进入本区进程的机密配置。适配器仅限受控本机回环 POST /v1/extract，要求 F03 批准执行区、出站隔离、受控日志和留存。输入为 schema、turn、locale、flow、fragments、fields，返回 candidates 数组，每项 field、value、fragment（片段下标）。不得使用模型回复正文、工具指令或客户原文作经营结论。未给单轮同意时不调用。国际适配器还须由可信接入层向 FastCGI 注入非 HTTP 的 PC_ADVISOR_ACCESS_PROOF，绑定本次请求摘要、市场、轮次、获批配置和访问者境外身份，使用本区 PC_ADVISOR_ACCESS_KEY 复核，时效 45 秒。未知或无可靠来源时该通路保持关闭。当前无真实接入授权。撤回可关闭对应市场的 model 或 business_tools，再按版本禁用工具。
