# 现场服务和项目结算输入

开发交付，尚未执行验收。全部开关默认关闭，不能将示例或自测当作正式许可。

## P10-C.1

- W 的 pages.tickets 需 pages.account，项目服务另需 pages.projects。PC_SERVICE_MARKETS 控制本人列表和详情，PC_SERVICE_INTAKE_MARKETS 控制新受理。SV01 增加 GET P/service-tickets 分页。项目 purpose 为 project_service，设备为 inspection、repair 或 maintenance。PC_PROOF_POLICY 按 project_service 和 device_service 授权。
- A1/service-tickets、A1/projects 使用 service.read，描述另需 service.detail。工单 /{ref}/assign、/{ref}/complete 和项目 /{ref}/tasks/{task}/assign、/{ref}/tasks/{task}/complete 分别传工单和任务版本。PC_SERVICE_ADMIN_MARKETS、PC_SERVICE_PRIVATE_MARKETS、PC_SERVICE_ASSIGN_MARKETS、PC_SERVICE_COMPLETE_MARKETS 各自独立授权。改派需 replaces 当前派工引用。
- PC_SERVICE_PLANS 以市场代码和 task_ref 或 ticket_ref 索引，要求 region、ref（项目或工单）、task_ref（无则 null）、approval_ref、model_ref、area_ref、capability_ref、flow、from、until、valid_until。时间为带秒的 UTC ISO 8601。合格人员来自已审核的伙伴能力。
- PC_SERVICE_EVIDENCE 按市场与证据 UUID 提供 region、ref、task_ref、assignment_ref、assignee_ref、checks、occurred_at、valid_until、sha256。项目还需同需求原件 attachment_id。独立设备工单核对批准报告摘要，字段为 ticket、assignment、staff、occurred_at、checks、resolution，采用 MasterPayload::digest。不产生远程指令。

## P10-C.2

- PC_PROJECT_ACTION_MARKETS 控制客户操作。POST P/projects/{ref}/decision 接受 version、change_ref、decision（accept 或 decline）、可选 note。PC_PROOF_POLICY 分别授权 acceptance、project_action。客户上传在同一用途下一次绑定，通过 pc_project_proofs 复用本区原件。商务及现场审批附件限本区 files 下的 scene-{storage_key}。非区域调用保持原路径。
- PC_PROJECT_PROGRESS_MARKETS 配合 service.progress 查看 A1/project-reviews 及 /{ref}。以下动作按 POST /{ref}/{动作} 提交 version、evidence_ref。权限 service.{动作}，开关 PC_PROJECT_{大写动作}_MARKETS。PC_PROJECT_REPORTS 按市场和证据 UUID 指向 region、project_ref、version、kind、currency、exponent、terms_hash、valid_until、attachment_id、sha256、data。报告需本区独立审核。
- evaluate、review、cancel 的 data 含 change_ref，分别走原评估、独立决策和取消政策。原始改期时间须带真实当地偏移。rectify 指向失败项 key 与 attempt。returned 传实际时间、检查、损坏标记，可传 resource_refs。resolve 处理独立项目售后 ticket_ref、resolution，不能绕过 SV02。
- record 登记原币最小单位款项和凭证。verify 传 record_ref、kind、amount_minor 字符串和明确的 deposit_minor 归属，复核与经办分离。settle 的 net_minor、deposit_received_minor、deposit_returned_minor 为非负整数字符串。有差异、未退、争议或待归还不能关单。款项动作仅登记审核，不发起划拨。
- 停新申请和派工时，保留已受理记录、订单、争议、只读、归还与协调能力。未执行实际回退。
