# 本区统计口径与总部投影

P11-A.1 仅开发，F03/F05/F13 未签收，真实统计与总部共享默认关闭。未替换 AbstractReporting 的时间区间或 Sale 旧开票报表。所有命令须在获准隔离环境经预检后运行，本次未启动。

## 输入

区域 worker 的 PC_METRIC_WORKER 开启后，以 bootstrap/region-metrics.php 刷新 PC_METRIC_WINDOW 指定的单一 market、from、to、definition_version。日期含首尾，最多 31 天，本地零点及下一天零点分别换算为 UTC，旧表按经确认的数据库会话时间 legacy_timezone 读取。当前日仅截至刷新时点。已结束日遇迟到款或删除按原日重算。

PC_METRIC_POLICY 需要 region、audience、approval_ref、basis 为 pc_direct_v1、definition_version 正整数、valid_until 为 UTC 秒级 ISO 8601、markets 对象。每个获批市场必须列 currency、exponent、timezone、legacy_timezone、metrics 白名单。相同市场同版本不允许修改口径，变更时另开版本。每个维度只取最新修订，数值不变只更新时间水位。缺失或冲突输出 null，不填零。

## 定义

| 名称 | 来源及去重 |
| --- | --- |
| inquiries | pc_inquiries 的首次 received_at，排除垃圾与已删除，每条正式回执一次 |
| orders | pc_order_contexts 按本市场直销 pc.cn 或 pc.intl 的唯一订单及创建日统计，不把付款和重试算新单 |
| receipts、refunds | 国内支付交易已付、已回调成功退款，或独立经办复核的母单与商家售后商账，母单或售后主键去重，交叉冲突标不完整。转账意向、未复核和模拟通道不计入。国际按本地账户和 external_fact_key 计 regional_money_entries 的 payment 和 refund |
| deposits、deposit_returns | 国内商家子单已复核押金与退押，国际 deposit 与 deposit_return。退回按正值表示 |
| net_goods | 同日直销实收减实际退款，不含押金，不折算币种 |
| delivered | 国内全部商家子单完成的母单，按最后 completed_at 计一次。国际按实际 complete 动作的母单去重。不把下单、收款或发货视为完成 |
| projects、project_receipts、project_refunds | 项目单按 project_market_terms 单列。按批准的报价及项目凭证复核日、报价号与凭证摘要去重，复用 SceneFinancialMetrics 对账。项目现金口径含押金，不进入直销净额 |

仅覆盖可核实市场的 PC 事实。无归属的旧端订单、跨币种本位币汇总和未批准业务均不在该口径内。

## HQ01

PC_METRIC_INTERNAL 只允许独立内网进程把 GET /internal/region/v1/metrics/snapshots 映射到 bootstrap/region-metrics-internal.php。PC_METRIC_SERVICE 配置 environment、publisher、host、channels 按受众设独立 request 与 reply 密钥，禁复用目录、员工或付款密钥。TLS、方向、环境、专用主机、方法、时间、完整查询和响应共同校验。拒绝浏览器身份、未知字段和自由搜索。只发布批准的市场、统计维度、版本、时点与完整性标志。翻页期间来源变化须重新从首批请求。
