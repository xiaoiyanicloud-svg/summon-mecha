# 写入权交接

只供获准的合成隔离环境使用。本轮未执行切换、迁移、验收或演练。P06 独立的新 PC 来源按原规则运行。开始移交的市场和类别共用下列停写边界，不能新增第二个写入方。

## 准备

1. 遵守 P00-C 预检，先完成 P11-B.2 的初始合成批次。未移交的官网继续按旧协议受理。W 仅限 NODE_ENV 为 test、系统临时目录下的独立 DATA_DIR，禁用 OFFSITE_DIR。目录中独立 .synthetic-website.json 需有 synthetic 为 true、精确 data_dir、唯一 instance_ref。M 只允许固定测试库的 worker，先登记 pc.migration 和 pc.writer。实际市场、生产进程、历史资料、审核人与保留策略一律待 F03、F05、F14 确认。
2. 同一市场和类别分别形成 market.kind。旧表单缺少地区，old_entry 仅用于确有证据的原入口，一个类别最多映射到一个市场。其余资料按已批准的 lead_hashes（来源工具的 lead 散列）分区。无证据禁止接管。暂停前要求所有写端撤权、进程退出、队列与未知结果请求追查完成。单台锁无法替代跨节点撤权，无法证明时维持原归属。不得让旧制品在可写旧目录上运行。
3. W 通过 `_tools/legacy-handover.mjs` 接收独立命令的绝对文件名和已批准的原字节 SHA-256。命令含 synthetic、instance_ref、revision（从 1 递增）、previous（从空串 SHA-256 开始）、新的 approval_ref、operator_ref、独立 reviewer_ref、evidence_ref、expires_at、operation 为 writer、all_processes_fenced 和 requests_drained 为 true、mismatches 为 0。partition 内填 region、market、kind、old_entry、lead_hashes、writer、writer_epoch、batch_ref、watermark 字符串、manifest_digest。每次登记获得新的 revision、digest。仅追加 .legacy-controls 日志和 .legacy-controlled 标志，不向外披露，保留在合成隔离目录中。损坏或不连续时停止写入。
4. M 临时开启 PC_TRANSFER_WORKER，以 PC_TRANSFER_APPROVAL_DIGEST 固定独立审批的输入字节摘要。入口 `bootstrap/region-writer.php` 从标准输入读取 synthetic、ref、region、market、kind、writer、previous_epoch、batch_ref、manifest_digest、watermark、source_digest、gateway_digest、delta_count、delta_digest、approval_ref、operator_ref、reviewer_ref、evidence_ref、expires_at、mismatches、all_processes_fenced、requests_drained、reverse_receipt。时间用 UTC 整秒 Z，引用用独立 UUIDv4。前次版本、水位和差量从本区授权 HQ03 读取。非接收状态 gateway_digest 置 null，非反切时 reverse_receipt 置 null。所有命令均需受控进程和独立审批，程序只核对已批准的摘要与引用，不证明外部人员已实际签收。

## 顺序与回退

- W 先从 website 版本 1 进入 paused 版本 2。M 以该条 W 命令 digest 作 source_digest，同步进入 paused。封存排空后的全量折叠快照，按暂停版本生成并复核最后差量。含缺失和待确认删除的批次不放行，隔离项保留在原端单独核对。
- 用新的批号和水位从 M 切至 regional 版本 3，仍绑定上述暂停记录。gateway_digest 为本区临时网关随机凭据（64 个小写十六进制字符）的文本 SHA-256。W 的 .legacy-gateway.json 只放本区按 market.kind 固定的 region、host、origin、writer_epoch、key，禁止纳入仓库与客户响应。隔离网关只接受回环目标。W 最后登记 regional，包含 gateway_digest、source_digest、M 回执 receipt 及其紧凑 JSON 的 receipt_digest。不可将测试凭据用于正式服务。
- 受理端验证版本、凭据与事务锁，再同步登记新增、合并、跟进的差量。已完成的幂等请求按原端、原会话与请求体重放。旧项目提交号仍由旧站查重，删除不复活。普通旧咨询保留原 24 小时热文件匹配规则，无可靠回执时暂缓，不自动另投。旧端禁止再写入已移交记录，混合覆盖导入和自动淘汰也停止。
- 需要回退先回切兼容展示，保留新写入方与旧入口只读。确需暂停先 W 再 M 进入 held，版本逐次加一。维持区域受理可再核对后以新版本与新凭据恢复 regional。恢复旧写必须先对齐新增资料、撤回、删除与回执并另获签收。reverse_receipt 为紧凑 JSON 数组 [分区键、held 版本、字符串水位、差量数、差量链摘要、反向签收证据 UUID] 的 SHA-256。M 先停本区写入并登记 website，W 再据 M 回执及 reverse_evidence_ref、reverse_receipt 恢复。没有真实反向核对执行凭据不得反切。暂停尚未切出可用 M 的 website 回执解除暂停。每次启用任一写入方，source_digest 必须对应 W 最近一次暂停或冻结记录。失配保持只读，禁止直接回滚目录或水位。
