# 官网后台经营移交

本清单衔接 [原 54 个接口](./legacy-operations.md) 与 [写入交接](./legacy-writer.md)。新增 POST /api/admin/legacy/archive 只查询独立的脱敏处置索引，不访问总部或本区经营库。没有签收数据时该入口关闭。所有退出及复原仅支持独立合成环境，本次未实际执行。

## 逐项批准

- 保留 auth、brand、site、traffic、logs、errors、backups。既有登录、同源、会话、静态资源鉴权继续有效。无权通过签收文件取消这些基础能力。保留备份调度不授予混合导入或导出。
- 其余十二类逐类登记。使用与写入交接相同的隔离目录、追加工具、版本、前序散列、独立审批和到期限制。operation 为 retire，mismatches 为 0，all_processes_fenced 和 requests_drained 为 true。item 指定 group、destination、scope 为 complete_source。先 read_only（需要 compatibility_read 为 true、read_until），再 archived。恢复时可以单独批准兼容查看，不能重启旧写或缩短保留期。未满足来源、替代、备份、撤权、差异或恢复条件的项目维持原归属。
- replacement_accepted 与 recovery_rehearsed 均要为 true。按原清单中该组每个方法和路径独立填入 signoffs，逐行登记 method、pathname、acceptance_ref、owner_ref、differences 为 0。登记 reconciliation_ref、audit_ref、backup_ref、recovery_ref、recovery_owner。此处只核对受控审批材料的完整性，不能代替人工执行和验收证据。
- U03 接 products，核对主档、伙伴、商品和服务资格。U04 接 leads、leadExport、privacy、model、knowledge、rules、notify，按受理、明细、导出、隐私、通知和经营资料逐权签收。U07 接 reporting、conversion、snapshotExport、snapshotImport，HQ02 只读已批口径，HQ03 查差异，HQ04 查审计，不能用明细或整包文件补缺项。U05 资金及 U06 履约在旧后台没有等效写入口，须在核心后台按原授权独立核对并记录订单、款项、交付及服务证据。官网管理账号不能据此获得这些权限。
- 线索整项签收前，原入口的三种类别及所有已登记市场须移交至本区或停在受控冻结状态。部分移交时旧站仍守逐条版本，批次包含只读记录时整批拒绝。涉及已移交线索的混合导出、隐私转写或整包覆盖必须暂停。未移交项目中独立的维护功能继续可用。
- 证据缺失或解读失败时经营操作拒绝，仍能维护原官网。查看只读结果不能触发同步、测试、模拟、批量编辑、回滚、清除或导出。PC 业务开关、授权角色、本区写入版本和恢复责任相互独立。

## 受限档案

item 的 archive_ref 指向 DATA_DIR 下 .legacy-archives 目录的同名 JSON 文件，archive_digest 固定原字节 SHA-256。档案只接收 synthetic 为 true、匹配的 group、archive_ref 及 rows。每项只投影 record_hash、整秒 UTC 的 at、正整数 version 及 retained、deleted、quarantined、transferred、revoked 中一个 state。原件另行受限保管。

查阅必须持有原管理员会话、关联本组 subject_ref 以及单独签发的限时许可。item 中只记录 grant_digest、grant_until、retention_until，整秒 UTC，授权不得越过保留期。通过旧后台的获准档案查询输入本项许可，许可仅在请求头 X-SM-Archive-Grant 临时使用。每页 25 条，翻页重验，关闭或超时清屏。查询、拒绝与操作限制记入本地审计。撤销时追加已批准的替代许可或归档登记，保留原审计链。保留期到期只拒绝访问，不自动删档。
