# 旧站线索离线预演和分批接收

本工具限定合成资料。先按 P00-C 隔离要求核验两库、进程身份、部署清单、资源和官网临时目录。禁止指定真实 DATA_DIR、混用区域或拷贝生产快照。本轮没有执行下列流程。

## 来源

W 的 `_tools/legacy-projection.mjs` 只读取传入独立目录下的 snapshot.json。目录只放本次合成资料。输入需要 synthetic 为 true、source 为 website.contact、region、market、kind（client、partner 或 project）、单次 UUIDv4 batch_ref 与 approval_ref、正整数 writer_epoch、从 0 起严格衔接的 start_mark 和 end_mark。水位是受控快照序号，非系统时间。files 按从早到晚放入每个归档及最后的 leads.jsonl，逐项给出 name、jsonl 及其 UTF-8 sha256。每次用完整折叠快照追差量。owners 以原 id 为键，只登记可证实的 region、market、kind、proof_ref、consent_rev，可选有依据的 area_ref 与 flow。禁止从 IP、语言和联系方式推定归属。

目录内新建独占 projection 子目录。source-only.json 含原端待处理的散列、原因及删除状态，只留原端。regional.json 仅发送到唯一指定的本区 worker。未判归属的数量可能在多个分区报告出现，禁止相加为全站数字。来源以原 id 核对去重。保留旧站归档、更新顺序、版本与摘要，按 F03/F14 审批保管与清退。每份不超过 5000 条、16 MiB，超限拒绝，不截断。

## 区域受理

在合成隔离环境使用 000054 pc.migration。明确开启 PC_MIGRATION_WORKER 的本区测试 worker 从标准输入读取原始 regional.json 字节，入口为 `bootstrap/region-migration.php`。用进程私有 PC_MIGRATION_APPROVAL 单独批准 mode、region、market、kind、approval_ref、batch_ref、writer_epoch、manifest_digest（文件原字节 SHA-256）与 expires_at（整秒 UTC，Z 结尾）。先 preview，只计算差异，不推进版本或写入资料。再独立批准同摘要 apply。异常退出不向另一区重试。未知删除、损坏行、无证消失、归属冲突、首次时间或历史前缀变化均须先在源端澄清。完整重放命中原批，窗口冲突拒绝。提交后以授权账号的 migration.audit 和 PC_MIGRATION_AUDIT_MARKETS 查 HQ03。成功映射与隔离之和等于有效来源，删除另算。预演无入库批号，只看当次结果。

每个市场和类别独立签收。暂停旧写后再出最终快照。网址、旧回执查询、主管复核、切换批准和恢复演练需另记。停 worker 只停新批次，保留已受理事实。禁止以旧备份覆盖增量。
