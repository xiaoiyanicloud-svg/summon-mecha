# PC 与原商家库存衔接

变更前以 P00-B.1 手机请求样本、P04-B.2 仓储路径和原代码为准。TobOrderController 在正式下单时锁定并汇总实物库存。Bagisto manageInventory 后续另记渠道预占。最小冲突为同一受管单仓仅剩一件，PC 已成交预占一件，实物仍为一件，原手机路径再次按一件放行。商家路径另有 SKU 和扩展数量锁，不能重复扣减。在原 API 或商家整单取消时只更新商家记录及父单并派发 sales.order.cancel.after，仓库预占可能仍未释放。后台 OrderRepository::cancel 已经过 returnQtyToProductInventory，不能再释放。

先准备 qa/global-pc/co-sell.mjs。确认验收后在 P00 双实例中采集全关对照及合成争用结果，使用原 mobile、compareMobile 请求与状态断言。不得连接现用开发库。原规则、响应、游客识别和预览不变。仅正式下单有共售且未释放 PC 记录时，校验原渠道预占。取消仅限来源已核实的本区 PC 订单。启用前由负责人核对所有国内进程有相同配置并验收。关闭新建后先保留共售保护至关联库存全部交割。

PC_SHARED_INVENTORY 为受控 JSON，region 为 CN，instance_tag 必须匹配本库 region_identity，approval_ref 为独立批准引用，channels 用渠道 ID 映射本地获准商品 ID 数组。无配置不访问扩展表。账户与有效市场、渠道和单库绑定仍须独立检查。严禁在国际区复用。PC_CANCEL_MARKETS 限新取消申请，资金不明确只能留下审核单。管理端需单独核对原资金事实，并通过原授权的线下业务处理解除冻结。
