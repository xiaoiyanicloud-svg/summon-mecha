# 第二批核心十项快查

后续补测见[单地址与补记恢复](./product-order-recheck.md)。第 66 项原缺的双人复核、入账失败重送与前后库存核对已在独立合成样本上补齐，以下首查结果保留。

2026-12-31 · 从 [06 场景表](../../06-ACCEPTANCE-PROGRESS.md) 第 33 至 81 项抽取，排除 [第一批](./core-10.md) 和[后段十项](./quick-10.md)。

9 项关键断言符合，1 项仅部分核实。按各次运行版本重新读取隔离浏览器、HTTP 和数据库记账记录。未重复运行完整套件，未使用真实支付或生产数据。

| 序号 | 场景 | 结果 | 核查内容 | 对应回执 |
|---|---|---|---|---|
| 41 | T07.6 | 符合 | 静态包私有文件 0，离线六入口无交易动作，503 保留输入且未显示假成功。 | [matrix1](./matrix1.json) [offline1](./offline1.json) [transient1](./transient1.json) |
| 42 | T08.1 | 符合 | 新旧询盘均检查 24 小时边界，窗口内合并，满时另建。 | [contact1](./contact1.json) [conversion1](./conversion1.json) |
| 45 | T08.4 | 符合 | 同号或同键改内容被拒，删除后两次 409，未复活或重复通知。 | [contact1](./contact1.json) [conversion1](./conversion1.json) |
| 46 | T08.5 | 符合 | 二次认领 409，未核验附件 403，过期、错用途和他人读取 404。 | [conversion2](./conversion2.json) |
| 47 | T08.6 | 符合 | 六种无效申请被拒。并发受理仅一份关联，合作申请待审，订单、资金、库存无新增。 | [conversion1](./conversion1.json) [conversion2](./conversion2.json) |
| 49 | T09.1 | 符合 | 小召三语九组均先问服务地。仅有供给的 A 市场返回核实报价，其他两处无商品推荐。 | [knowledge1](./knowledge1.json) |
| 52 | T09.4 | 符合 | 会话重放只生效一次，并发返回 200 和 409。其他会话 404，变更地区后清除失效推荐。 | [advisor1](./advisor1.json) |
| 53 | T09.5 | 符合 | 两区模型关闭或撤权后无外发，无自动建单。 | [advisor1](./advisor1.json) [knowledge1](./knowledge1.json) |
| 65 | T11.5 | 符合 | 模拟凭证提交 202，跨单流水 409，自审 403，错误金额 422，仅一笔确认。未核验附件不可下载，未接真实扫描服务。 | [bank1](./bank1.json) [fulfill4](./fulfill4.json) |
| 66 | T11.6 | 部分核实 | 迟到款未恢复已取消订单，库存释放一次，发货后取消被拒。3 笔差异均有负责人，1 笔关闭，缺 PY04 补记前后完整对账。 | [trade4](./trade4.json) [fulfill4](./fulfill4.json) |

## 证据范围

T11.6 的发货后取消凭据来自 fulfill4 的 shipment-customer.json，订单已发货，取消返回 STATE_CONFLICT。只确认此前提和已记录的差异处理，不能把核查关闭等同于补账完成。T07.6 核验的是离线提示，不涵盖商品详情展示。

保留历史非零退出。matrix1 的布局保存冲突独立于三入口结果。conversion1 的附件和合作流程失败使用 conversion2 的专项复验。advisor1 的地区和合作失败使用 knowledge1 的后续结果。仅统计已有独立断言的部分。

| 运行 | 核心 | 官网 | 退出码 |
|---|---|---|---|
| matrix1 | 7f8253d6fb | eae5473547 | 1 |
| offline1 | 7f8253d6fb | eae5473547 | 0 |
| transient1 | 7f8253d6fb | eae5473547 | 0 |
| contact1 | 7f8253d6fb | 219914b11e | 0 |
| conversion1 | bf7b2091c0 | 219914b11e | 1 |
| conversion2 | bf7b2091c0 | 219914b11e | 0 |
| knowledge1 | 9b752a97b2 | eae5473547 | 0 |
| advisor1 | 7f8253d6fb | eae5473547 | 1 |
| bank1 | 7f8253d6fb | eae5473547 | 0 |
| fulfill4 | b803c7f3d5 | eae5473547 | 0 |
| trade4 | 039f1e82b5 | eae5473547 | 0 |
