# 新接口、入口和权限索引

[返回交付报告](./DEVELOPMENT-HANDOFF.md) · [原接口契约](./03-API-CONTRACT.md)

按源码声明整理，未运行应用路由命令。原契约有 98 组、123 个方法与路径组合。按方法和路径结构对应，省略参数名称差异，路径存在不证明字段、权限、异常或兼容性已验收。重复使用同一客户入口的身份和所有权规则详见原契约与各卡回执。

## 官网 PC

P 表示 `/pc-api/v1/{market}`。[PC 路由声明](../../my-bagisto-store/packages/Webkul/Shop/src/Routes/pc.php) 共 64 项。所有入口由部署身份绑定本区，市场须另行核对。会话列仅标注 PcSession 中间件范围，具体游客、登录、重验和持有者资格取决于处理器和业务策略。

| 契约 | 方法和路径 | 处理器 | 会话 |
| --- | --- | --- | --- |
| G01 | `GET /pc-api/v1/markets` | `ContextController@markets` | 边界入口 |
| G04 | `GET P/service-areas` | `ContextController@areas` | 边界入口 |
| CA01 | `GET P/categories/tree` | `CatalogController@read` | 边界入口 |
| CA02 | `GET P/brands` | `CatalogController@read` | 边界入口 |
| CA03 | `GET P/products` | `CatalogController@read` | 边界入口 |
| CA04 | `GET P/products/{ref}` | `CatalogController@read` | 边界入口 |
| CA05 | `GET P/products/{ref}/related` | `CatalogController@read` | 边界入口 |
| SU01 | `GET P/offerings/{ref}` | `SupplyController@show` | 边界入口 |
| SC08 | `POST P/projects/{ref}/acceptance` | `ProjectActionController@acceptance` | 本区会话 |
| SC09 | `POST P/projects/{ref}/actions` | `ProjectActionController@actions` | 本区会话 |
| 工程扩展 | `POST P/projects/{ref}/decision` | `ProjectActionController@decision` | 本区会话 |
| SV01 | `POST P/service-tickets` | `ServiceTicketController@create` | 本区会话 |
| 工程扩展 | `GET P/service-tickets` | `ServiceTicketController@index` | 本区会话 |
| SV01 | `GET P/service-tickets/{ref}` | `ServiceTicketController@show` | 本区会话 |
| SK03 | `GET P/entitlements/{ref}/downloads/{download}` | `SkillPackageController@download)
                ` | 本区会话 |
| 工程扩展 | `GET P/entitlements/{ref}` | `SkillPackageController@details` | 本区会话 |
| 工程扩展 | `POST P/entitlements/{ref}/risk-acknowledgments` | `SkillPackageController@acknowledge` | 本区会话 |
| SK02 | `POST P/entitlements/{ref}/delivery` | `SkillPackageController@delivery` | 本区会话 |
| SK04 | `POST P/entitlements/{ref}/installation-report` | `SkillPackageController@report` | 本区会话 |
| SK01 | `GET P/skills/{ref}/eligibility` | `SkillAccessController@handle` | 本区会话 |
| SC04 | `POST P/quotes/{ref}/convert` | `ProjectOrderController@convert` | 本区会话 |
| SC07 | `GET P/projects/{ref}` | `ProjectOrderController@show` | 本区会话 |
| SC05 | `GET P/requests` | `ProjectQuoteController@index` | 本区会话 |
| SC05 | `GET P/requests/{ref}` | `ProjectQuoteController@show` | 本区会话 |
| SC02 | `GET P/quotes/{ref}` | `ProjectQuoteController@quote` | 本区会话 |
| SC06 | `POST P/requests/{ref}/supplements` | `ProjectQuoteController@supplement` | 本区会话 |
| SC03 | `POST P/quotes/{ref}/accept` | `ProjectQuoteController@accept` | 本区会话 |
| SC06 | `POST P/quotes/{ref}/reject` | `ProjectQuoteController@reject` | 本区会话 |
| OR08 | `POST P/orders/{ref}/after-sales` | `OrderClaimController@store` | 本区会话 |
| OR10 | `GET P/after-sales/{ref}` | `OrderClaimController@show` | 本区会话 |
| OR06 | `POST P/orders/{ref}/payment-attempts` | `OrderPaymentController@start` | 本区会话 |
| OR07 | `POST P/orders/{ref}/corporate-notices` | `OrderPaymentController@notice` | 本区会话 |
| OR09 | `GET P/orders/{ref}/payment-attempts/{attempt}` | `OrderPaymentController@query` | 本区会话 |
| OR05 | `POST P/orders/{ref}/cancel` | `CancelOrderController@handle` | 本区会话 |
| OR02 | `POST P/orders` | `CheckoutController@store` | 本区会话 |
| OR01 | `POST P/orders/preview` | `CheckoutController@preview` | 本区会话 |
| AI02 | `POST P/advisor/events` | `AdvisorController@events` | 本区会话 |
| AI01 | `POST P/advisor/turn` | `AdvisorController@handle` | 本区会话 |
| AI03 | `GET P/advisor/sessions/{ref}` | `AdvisorController@handle` | 本区会话 |
| 工程扩展 | `POST P/inquiries/{ref}/claim-intent` | `ConversionController@handle` | 本区会话 |
| IN03 | `POST P/inquiries/{ref}/claim` | `ConversionController@handle` | 本区会话 |
| IN04 | `POST P/inquiries/{ref}/convert` | `ConversionController@handle` | 本区会话 |
| SC01 | `POST P/requests` | `ConversionController@handle` | 本区会话 |
| IN08 | `POST P/attachments` | `ProofController@upload` | 本区会话 |
| IN08 | `GET P/attachments/{ref}` | `ProofController@read` | 本区会话 |
| IN07 | `GET P/inquiries` | `InquiryController@handle` | 本区会话 |
| IN02 | `GET P/inquiries/{ref}` | `InquiryController@handle` | 本区会话 |
| IN01 | `POST P/inquiries` | `InquiryController@handle` | 本区会话 |
| AC05 | `GET P/me` | `CustomerController@handle` | 本区会话 |
| AC06 | `GET P/me/addresses` | `CustomerController@handle` | 本区会话 |
| AC06 | `POST P/me/addresses` | `CustomerController@handle` | 本区会话 |
| AC06 | `PUT P/me/addresses/{ref}` | `CustomerController@handle` | 本区会话 |
| AC07 | `GET P/me/assets` | `CustomerController@handle` | 本区会话 |
| AC08 | `POST P/me/favorites` | `CustomerController@handle` | 本区会话 |
| AC08 | `DELETE P/me/favorites/{ref}` | `CustomerController@handle` | 本区会话 |
| OR03 | `GET P/orders` | `CustomerController@handle` | 本区会话 |
| OR04 | `GET P/orders/{ref}` | `CustomerController@handle` | 本区会话 |
| AC01 | `POST P/auth/login` | `AccountController@handle` | 本区会话 |
| AC03 | `POST P/auth/register` | `AccountController@handle` | 本区会话 |
| AC02 | `POST P/auth/logout` | `AccountController@handle` | 本区会话 |
| AC04 | `POST P/auth/password-reset` | `AccountController@handle` | 本区会话 |
| AC09 | `POST P/auth/link` | `AccountController@handle` | 本区会话 |
| SU02 | `POST P/availability` | `SupplyController@check` | 本区会话 |
| G02 | `GET P/context` | `ContextController@context` | 本区会话 |

## 统一后台

A1 表示 `/{admin_url}/regional/v1`。下表 113 项来源于 [权限登记](../../my-bagisto-store/config/admin_route_permissions.php)，另见 [区域路由](../../my-bagisto-store/packages/Webkul/Admin/src/Routes/regional.php)。登记动作还受原管理员登录、会话、地域、市场和功能门控约束。普通国内管理员不自动拥有国际、财务、导出、客户明细或总部权限。

| 契约 | 方法和路径 | 必要动作 | 路由名 |
| --- | --- | --- | --- |
| AD01 | `GET A1/contexts` | `regional.enter` | `admin.regional.contexts` |
| AD02 | `POST A1/switch` | `regional.switch` | `admin.regional.switch` |
| AD05 | `POST A1/switch/accept` | `regional.accept` | `admin.regional.switch.accept` |
| AD06 | `GET A1/grants` | `regional.grants.read` | `admin.regional.grants.index` |
| AD06 | `PUT A1/grants/{ref}` | `regional.grants.write` | `admin.regional.grants.update` |
| AD07 | `GET A1/markets` | `market.read` | `admin.regional.markets` |
| AD07 | `PUT A1/markets/{ref}/features` | `market.configure` | `admin.regional.markets.update` |
| 工程扩展 | `POST A1/audits/exports` | `regional.audit.export` | `admin.regional.exports.create` |
| 工程扩展 | `GET A1/audits/exports/{ref}` | `regional.audit.export` | `admin.regional.exports.status` |
| 工程扩展 | `GET A1/audits/exports/{ref}/file` | `regional.audit.export` | `admin.regional.exports.file` |
| RL05 | `GET A1/masters` | `catalog.master.read` | `admin.regional.masters.index` |
| RL05 | `GET A1/masters/{ref}` | `catalog.master.read` | `admin.regional.masters.show` |
| RL01 | `POST A1/masters/{ref}/publish` | `catalog.master.publish` | `admin.regional.masters.publish` |
| RL02 | `POST A1/masters/{ref}/withdraw` | `catalog.master.withdraw` | `admin.regional.masters.withdraw` |
| SU03 | `GET A1/partners` | `partner.read` | `admin.regional.partners.index` |
| SU10 | `GET A1/partners/{ref}` | `partner.read` | `admin.regional.partners.show` |
| SU03 | `POST A1/partners` | `partner.create` | `admin.regional.partners.create` |
| SU10 | `POST A1/partners/{ref}/review` | `partner.review` | `admin.regional.partners.review` |
| SU04 | `PUT A1/partners/{ref}/capabilities` | `partner.capability` | `admin.regional.partners.capability` |
| SU05 | `GET A1/listings` | `listing.read` | `admin.regional.listings.index` |
| SU05 | `POST A1/listings` | `listing.create` | `admin.regional.listings.create` |
| SU06 | `POST A1/listings/{ref}/publish` | `listing.publish` | `admin.regional.listings.publish` |
| SU06 | `POST A1/listings/{ref}/withdraw` | `listing.withdraw` | `admin.regional.listings.withdraw` |
| SU07 | `GET A1/offers` | `offer.read` | `admin.regional.offers.index` |
| SU07 | `POST A1/offers` | `offer.create` | `admin.regional.offers.create` |
| SU08 | `POST A1/offers/{ref}/prices` | `pricing.write` | `admin.regional.offers.prices` |
| SU09 | `GET A1/resources` | `resource.read` | `admin.regional.resources.index` |
| SU09 | `POST A1/resources/{ref}/pause` | `resource.pause` | `admin.regional.resources.pause` |
| SU11 | `GET A1/customers` | `customer.read` | `admin.regional.customers.index` |
| SU11 | `GET A1/customers/{ref}` | `customer.read` | `admin.regional.customers.show` |
| IN05 | `GET A1/inquiries` | `inquiry.read` | `admin.regional.inquiries.index` |
| IN05 | `GET A1/inquiries/{ref}` | `inquiry.read` | `admin.regional.inquiries.show` |
| IN06 | `POST A1/inquiries/{ref}/followups` | `inquiry.follow` | `admin.regional.inquiries.follow` |
| 工程扩展 | `GET A1/partner-applications` | `partner.read` | `admin.regional.cooperations.index` |
| 工程扩展 | `GET A1/partner-applications/{ref}` | `partner.read` | `admin.regional.cooperations.show` |
| 工程扩展 | `POST A1/partner-applications/{ref}/review` | `partner.review` | `admin.regional.cooperations.review` |
| AI05 | `GET A1/advisor/knowledge` | `advisor.read` | `admin.regional.advisor.knowledge` |
| 工程扩展 | `GET A1/advisor/knowledge/{ref}` | `advisor.read` | `admin.regional.advisor.knowledge.show` |
| 工程扩展 | `POST A1/advisor/knowledge/drafts` | `advisor.draft` | `admin.regional.advisor.draft` |
| AI04 | `POST A1/advisor/knowledge/publish` | `advisor.publish` | `admin.regional.advisor.publish` |
| AI05 | `POST A1/advisor/knowledge/{ref}/withdraw` | `advisor.withdraw` | `admin.regional.advisor.withdraw` |
| 工程扩展 | `POST A1/advisor/knowledge/{ref}/reindex` | `advisor.reindex` | `admin.regional.advisor.reindex` |
| AI06 | `GET A1/advisor/tools` | `advisor.policy` | `admin.regional.advisor.tools` |
| 工程扩展 | `POST A1/advisor/tools` | `advisor.policy` | `admin.regional.advisor.tools.create` |
| AI06 | `PUT A1/advisor/tools/{ref}` | `advisor.policy` | `admin.regional.advisor.tools.update` |
| SU12 | `GET A1/orders` | `order.read` | `admin.regional.orders.index` |
| SU12 | `GET A1/orders/{ref}` | `order.read` | `admin.regional.orders.show` |
| 工程扩展 | `GET A1/payment-accounts` | `finance.read` | `admin.regional.finance.accounts` |
| 工程扩展 | `POST A1/payment-accounts` | `finance.account.record` | `admin.regional.finance.enroll` |
| 工程扩展 | `POST A1/payment-accounts/{ref}/review` | `finance.account.review` | `admin.regional.finance.confirm` |
| 工程扩展 | `GET A1/payments` | `finance.read` | `admin.regional.finance.payments` |
| 工程扩展 | `POST A1/payments/{ref}/record` | `finance.record` | `admin.regional.finance.record` |
| PY03 | `POST A1/payments/{ref}/review` | `finance.review` | `admin.regional.finance.review` |
| PY04 | `GET A1/reconciliation` | `finance.read` | `admin.regional.finance.cases` |
| PY04 | `POST A1/reconciliation/{ref}/resolve` | `finance.resolve` | `admin.regional.finance.resolve` |
| 工程扩展 | `GET A1/order-claims` | `after_sale.read` | `admin.regional.refunds.claims` |
| 工程扩展 | `POST A1/order-claims/{ref}/review` | `after_sale.review` | `admin.regional.refunds.decision` |
| 工程扩展 | `POST A1/payments/{ref}/bank-return` | `finance.review` | `admin.regional.refunds.bank` |
| PY02 | `POST A1/orders/{ref}/refunds` | `finance.refund` | `admin.regional.refunds.store` |
| 工程扩展 | `GET A1/fulfillments` | `fulfillment.read` | `admin.regional.fulfillments.index` |
| 工程扩展 | `GET A1/fulfillments/{ref}` | `fulfillment.read` | `admin.regional.fulfillments.show` |
| FU01 | `POST A1/fulfillments/{ref}/assign` | `fulfillment.assign` | `admin.regional.fulfillments.assign` |
| FU02 | `POST A1/fulfillments/{ref}/ship` | `fulfillment.ship` | `admin.regional.fulfillments.ship` |
| FU03 | `POST A1/fulfillments/{ref}/handover` | `fulfillment.handover` | `admin.regional.fulfillments.handover` |
| FU04 | `POST A1/fulfillments/{ref}/return` | `fulfillment.return` | `admin.regional.fulfillments.return` |
| FU04 | `POST A1/fulfillments/{ref}/inspect` | `fulfillment.inspect` | `admin.regional.fulfillments.inspect` |
| FU05 | `POST A1/fulfillments/{ref}/complete` | `fulfillment.complete` | `admin.regional.fulfillments.complete` |
| 工程扩展 | `GET A1/settlements` | `settlement.read` | `admin.regional.settlements.index` |
| 工程扩展 | `GET A1/settlements/{ref}` | `settlement.read` | `admin.regional.settlements.show` |
| 工程扩展 | `POST A1/settlements/{ref}/prepare` | `settlement.prepare` | `admin.regional.settlements.prepare` |
| 工程扩展 | `POST A1/settlements/{ref}/review` | `settlement.review` | `admin.regional.settlements.review` |
| 工程扩展 | `POST A1/settlements/{ref}/void` | `settlement.review` | `admin.regional.settlements.void` |
| 工程扩展 | `POST A1/settlements/{ref}/ack` | `settlement.ack` | `admin.regional.settlements.ack` |
| SC10 | `GET A1/requests` | `scene.read` | `admin.regional.scene.requests` |
| SC10 | `GET A1/requests/{ref}` | `scene.read` | `admin.regional.scene.request` |
| 工程扩展 | `POST A1/requests/{ref}/proposals` | `scene.design` | `admin.regional.scene.proposals` |
| 工程扩展 | `POST A1/requests/{ref}/proposal-review` | `scene.design.review` | `admin.regional.scene.proposal-review` |
| SC11 | `POST A1/requests/{ref}/quotes` | `scene.quote` | `admin.regional.scene.quotes` |
| 工程扩展 | `POST A1/requests/{ref}/quote-transition` | `scene.quote` | `admin.regional.scene.quote-transition` |
| 工程扩展 | `POST A1/requests/{ref}/quote-review` | `scene.quote.review` | `admin.regional.scene.quote-review` |
| 工程扩展 | `GET A1/quotes` | `scene.read` | `admin.regional.scene.commitments` |
| 工程扩展 | `GET A1/quotes/{ref}` | `scene.read` | `admin.regional.scene.commitment` |
| SC12 | `POST A1/quotes/{ref}/holds` | `scene.reserve` | `admin.regional.scene.commitments.hold` |
| SC12 | `POST A1/quotes/{ref}/release` | `scene.reserve` | `admin.regional.scene.commitments.release` |
| 工程扩展 | `POST A1/quotes/{ref}/commercial-record` | `scene.commercial.record` | `admin.regional.scene.commitments.record` |
| SC13 | `POST A1/quotes/{ref}/commercial-review` | `scene.commercial.review` | `admin.regional.scene.commitments.review` |
| 工程扩展 | `GET A1/skill-decisions` | `skill.read` | `admin.regional.skills.decisions` |
| 工程扩展 | `POST A1/skill-decisions/licenses` | `skill.license.review` | `admin.regional.skills.license` |
| 工程扩展 | `POST A1/skill-decisions/claims` | `skill.device.review` | `admin.regional.skills.device` |
| 工程扩展 | `POST A1/skill-decisions/{ref}/freeze` | `skill.freeze` | `admin.regional.skills.freeze` |
| 工程扩展 | `GET A1/service-tickets` | `service.read` | `admin.regional.service.tickets` |
| 工程扩展 | `GET A1/service-tickets/{ref}` | `service.read` | `admin.regional.service.tickets.detail` |
| 工程扩展 | `POST A1/service-tickets/{ref}/assign` | `service.assign` | `admin.regional.service.tickets.assign` |
| 工程扩展 | `POST A1/service-tickets/{ref}/complete` | `service.task.complete` | `admin.regional.service.tickets.complete` |
| 工程扩展 | `GET A1/projects` | `service.read` | `admin.regional.service.projects` |
| 工程扩展 | `GET A1/projects/{ref}` | `service.read` | `admin.regional.service.projects.detail` |
| 工程扩展 | `POST A1/projects/{ref}/tasks/{task}/assign` | `service.assign` | `admin.regional.service.projects.assign` |
| SV02 | `POST A1/projects/{ref}/tasks/{task}/complete` | `service.task.complete` | `admin.regional.service.projects.complete` |
| 工程扩展 | `GET A1/project-reviews` | `service.progress` | `admin.regional.service.reviews` |
| 工程扩展 | `GET A1/project-reviews/{ref}` | `service.progress` | `admin.regional.service.reviews.detail` |
| 工程扩展 | `POST A1/project-reviews/{ref}/evaluate` | `service.evaluate` | `admin.regional.service.reviews.evaluate` |
| 工程扩展 | `POST A1/project-reviews/{ref}/review` | `service.review` | `admin.regional.service.reviews.review` |
| 工程扩展 | `POST A1/project-reviews/{ref}/cancel` | `service.cancel` | `admin.regional.service.reviews.cancel` |
| 工程扩展 | `POST A1/project-reviews/{ref}/rectify` | `service.rectify` | `admin.regional.service.reviews.rectify` |
| 工程扩展 | `POST A1/project-reviews/{ref}/returned` | `service.returned` | `admin.regional.service.reviews.returned` |
| 工程扩展 | `POST A1/project-reviews/{ref}/resolve` | `service.resolve` | `admin.regional.service.reviews.resolve` |
| 工程扩展 | `POST A1/project-reviews/{ref}/record` | `service.record` | `admin.regional.service.reviews.record` |
| 工程扩展 | `POST A1/project-reviews/{ref}/verify` | `service.verify` | `admin.regional.service.reviews.verify` |
| 工程扩展 | `POST A1/project-reviews/{ref}/settle` | `service.settle` | `admin.regional.service.reviews.settle` |
| HQ02 | `GET A1/hq/summary` | `hq.summary` | `admin.regional.hq.summary` |
| 工程扩展 | `GET A1/migration-batches` | `migration.audit` | `admin.regional.migration.index` |
| HQ03 | `GET A1/migration-batches/{ref}/reconciliation` | `migration.audit` | `admin.regional.migration.reconciliation` |
| HQ04 | `GET A1/audits` | `regional.audit` | `admin.regional.audits` |

## 内部入口与新支付回调

I 表示 `/internal/region/v1`。内部服务分受众和目的，拒绝浏览器通行。H 由独立的 `bootstrap/region-payment-hook.php` 接收，仅限已批准的隔离模拟通道，实际渠道、签约和账户未开。

| 契约 | 方法和路径 | 核心处理位置 |
| --- | --- | --- |
| G03 | `GET I/readiness` | `RegionHttp.php` |
| AD03 | `POST I/admin/exchange` | `StaffChannel.php` |
| AD04 | `POST I/admin/revoke` | `StaffChannel.php` |
| RL03 | `GET I/catalog/releases` | `CatalogChannel.php` |
| RL04 | `POST I/catalog/receipts` | `CatalogChannel.php` |
| PY01 | `POST /payment-hooks/v1/sandbox/{account}` | `GatewayInbox.php` |
| HQ01 | `GET I/metrics/snapshots` | `MetricChannel.php` |

## 旧站及旧端

- W 同源 `/pc-api/v1` 只分发明确绑定的目标，旧 `/api/contact` 仍识别旧提交、删除标记和原回执。已移交的类别禁止旧写。旧站 `/admin` 与原 54 项后台操作详见 W 的 `docs/global-pc/legacy-operations.md`。独立的 `POST /api/admin/legacy/archive` 须满足旧站会话、同源及独立限时许可，未配置时关闭。
- 原手机端 API、游客凭据、支付回调及默认地址继续按既有契约。受共售、租期和项目影响的共享路径应按 [交付报告](./DEVELOPMENT-HANDOFF.md) 单独回归。不能将此声明表视为最终路由可用性或权限测试结果。
