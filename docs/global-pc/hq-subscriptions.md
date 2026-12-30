# 总部只读订阅

P11-A.2 待验收。统计来源和口径见 [本区指标说明](./regional-metrics.md)。不设置第三套明细数据库。

- PC_HQ_POLICY 含总部本地 region、approval_ref、UTC valid_until、max_age_seconds（60 至 604800）及 sources，后者以 CN 或 INTL 为键，逐一固定对应统计定义，异区受众必须指向本区。两端单独保管方向专用密钥。F13、F03、F05 未签收前不启用正式数据。
- PC_HQ_WORKER 仅本区独立 worker 可启动 bootstrap/region-hq.php。PC_HQ_WINDOW 传获准异区 source、from、to。只向固定的 HQ01 内网端点发送签名读请求。完整批次校验后才替换对应本区汇总投影，离线或回退失败保留末次成功结果及失败标识。恢复后先补齐受影响日期，再检查版本和缺数。
- PC_HQ_SUMMARY 与 PC_HQ_MARKETS 控制入口，还需当前区域身份及当前市场 hq.summary，再按各来源区域、市场分别取允许的 hq.summary 权限。无国际授权的国内角色无法借总部查询获得国际明细。HQ02 无导出或客户链接，HQ04 保持单独审计授权。
- GET A1/hq/summary 要求 from、to，最多 31 个自然日；可选 region、market、metric、currency、definition_version。响应按经营区、市场、日期、时区、口径、指标和原币种分行，NONE 代表计数；保留修订、as_of、stale、missing、offline，过大查询需缩小日期范围。不将缺数或过期值作为实时合计。定义切换后须新增版本并重新订阅。
- 回退先关闭汇总入口和订阅，不删除已核投影、审计或历史版本。默认仪表盘无异区请求。以上未在浏览器或运行环境验证。
