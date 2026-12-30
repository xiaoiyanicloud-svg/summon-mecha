<?php

/*
|--------------------------------------------------------------------------
| Admin 自定义路由 → 权限位注册表（Fail-Closed）
|--------------------------------------------------------------------------
|
| Bagisto 原生 Bouncer 中间件仅校验在 config/acl.php 里按单个 route 字段登记的路由。
| 本表补齐所有未在 config/ecosystem_admin.php 或 scene-workflow-routes.php 中托管的
| 召唤机甲自定义路由（包含详情读、AJAX 检索、以及全部 POST/PUT/DELETE 写入动作）。
|
| 当管理员所属角色非超级管理员（permission_type != 'all'）时，访问本表登记的任意路由
| 均由 Bouncer 前置拦截并返回 HTTP 403（fail-closed）。
*/

return [
    // 仅限 /{admin_url}/regional/v1。与区域 ACL 和真实路由交叉核对后，由控制器继续校验市场和对象。
    'regional_routes' => [
        'admin.regional.contexts' => ['GET', 'contexts', 'regional.enter'],
        'admin.regional.switch' => ['POST', 'switch', 'regional.switch'],
        'admin.regional.switch.accept' => ['POST', 'switch/accept', 'regional.accept'],
        'admin.regional.grants.index' => ['GET', 'grants', 'regional.grants.read'],
        'admin.regional.grants.update' => ['PUT', 'grants/{ref}', 'regional.grants.write'],
        'admin.regional.markets' => ['GET', 'markets', 'market.read'],
        'admin.regional.markets.update' => ['PUT', 'markets/{ref}/features', 'market.configure'],
        'admin.regional.exports.create' => ['POST', 'audits/exports', 'regional.audit.export'],
        'admin.regional.exports.status' => ['GET', 'audits/exports/{ref}', 'regional.audit.export'],
        'admin.regional.exports.file' => ['GET', 'audits/exports/{ref}/file', 'regional.audit.export'],
        'admin.regional.masters.index' => ['GET', 'masters', 'catalog.master.read'],
        'admin.regional.masters.show' => ['GET', 'masters/{ref}', 'catalog.master.read'],
        'admin.regional.masters.publish' => ['POST', 'masters/{ref}/publish', 'catalog.master.publish'],
        'admin.regional.masters.withdraw' => ['POST', 'masters/{ref}/withdraw', 'catalog.master.withdraw'],
        'admin.regional.partners.index' => ['GET', 'partners', 'partner.read'],
        'admin.regional.partners.show' => ['GET', 'partners/{ref}', 'partner.read'],
        'admin.regional.partners.create' => ['POST', 'partners', 'partner.create'],
        'admin.regional.partners.review' => ['POST', 'partners/{ref}/review', 'partner.review'],
        'admin.regional.partners.capability' => ['PUT', 'partners/{ref}/capabilities', 'partner.capability'],
        'admin.regional.listings.index' => ['GET', 'listings', 'listing.read'],
        'admin.regional.listings.create' => ['POST', 'listings', 'listing.create'],
        'admin.regional.listings.publish' => ['POST', 'listings/{ref}/publish', 'listing.publish'],
        'admin.regional.listings.withdraw' => ['POST', 'listings/{ref}/withdraw', 'listing.withdraw'],
        'admin.regional.offers.index' => ['GET', 'offers', 'offer.read'],
        'admin.regional.offers.create' => ['POST', 'offers', 'offer.create'],
        'admin.regional.offers.prices' => ['POST', 'offers/{ref}/prices', 'pricing.write'],
        'admin.regional.resources.index' => ['GET', 'resources', 'resource.read'],
        'admin.regional.resources.pause' => ['POST', 'resources/{ref}/pause', 'resource.pause'],
        'admin.regional.customers.index' => ['GET', 'customers', 'customer.read'],
        'admin.regional.customers.show' => ['GET', 'customers/{ref}', 'customer.read'],
        'admin.regional.inquiries.index' => ['GET', 'inquiries', 'inquiry.read'],
        'admin.regional.inquiries.show' => ['GET', 'inquiries/{ref}', 'inquiry.read'],
        'admin.regional.inquiries.follow' => ['POST', 'inquiries/{ref}/followups', 'inquiry.follow'],
        'admin.regional.cooperations.index' => ['GET', 'partner-applications', 'partner.read'],
        'admin.regional.cooperations.show' => ['GET', 'partner-applications/{ref}', 'partner.read'],
        'admin.regional.cooperations.review' => ['POST', 'partner-applications/{ref}/review', 'partner.review'],
        'admin.regional.advisor.knowledge' => ['GET', 'advisor/knowledge', 'advisor.read'],
        'admin.regional.advisor.knowledge.show' => ['GET', 'advisor/knowledge/{ref}', 'advisor.read'],
        'admin.regional.advisor.draft' => ['POST', 'advisor/knowledge/drafts', 'advisor.draft'],
        'admin.regional.advisor.publish' => ['POST', 'advisor/knowledge/publish', 'advisor.publish'],
        'admin.regional.advisor.withdraw' => ['POST', 'advisor/knowledge/{ref}/withdraw', 'advisor.withdraw'],
        'admin.regional.advisor.reindex' => ['POST', 'advisor/knowledge/{ref}/reindex', 'advisor.reindex'],
        'admin.regional.advisor.tools' => ['GET', 'advisor/tools', 'advisor.policy'],
        'admin.regional.advisor.tools.create' => ['POST', 'advisor/tools', 'advisor.policy'],
        'admin.regional.advisor.tools.update' => ['PUT', 'advisor/tools/{ref}', 'advisor.policy'],
        'admin.regional.orders.index' => ['GET', 'orders', 'order.read'],
        'admin.regional.orders.show' => ['GET', 'orders/{ref}', 'order.read'],
        'admin.regional.finance.accounts' => ['GET', 'payment-accounts', 'finance.read'],
        'admin.regional.finance.enroll' => ['POST', 'payment-accounts', 'finance.account.record'],
        'admin.regional.finance.confirm' => ['POST', 'payment-accounts/{ref}/review', 'finance.account.review'],
        'admin.regional.finance.payments' => ['GET', 'payments', 'finance.read'],
        'admin.regional.finance.record' => ['POST', 'payments/{ref}/record', 'finance.record'],
        'admin.regional.finance.review' => ['POST', 'payments/{ref}/review', 'finance.review'],
        'admin.regional.finance.cases' => ['GET', 'reconciliation', 'finance.read'],
        'admin.regional.finance.resolve' => ['POST', 'reconciliation/{ref}/resolve', 'finance.resolve'],
        'admin.regional.refunds.claims' => ['GET', 'order-claims', 'after_sale.read'],
        'admin.regional.refunds.decision' => ['POST', 'order-claims/{ref}/review', 'after_sale.review'],
        'admin.regional.refunds.bank' => ['POST', 'payments/{ref}/bank-return', 'finance.review'],
        'admin.regional.refunds.store' => ['POST', 'orders/{ref}/refunds', 'finance.refund'],
        'admin.regional.fulfillments.index' => ['GET', 'fulfillments', 'fulfillment.read'],
        'admin.regional.fulfillments.show' => ['GET', 'fulfillments/{ref}', 'fulfillment.read'],
        'admin.regional.fulfillments.assign' => ['POST', 'fulfillments/{ref}/assign', 'fulfillment.assign'],
        'admin.regional.fulfillments.ship' => ['POST', 'fulfillments/{ref}/ship', 'fulfillment.ship'],
        'admin.regional.fulfillments.handover' => ['POST', 'fulfillments/{ref}/handover', 'fulfillment.handover'],
        'admin.regional.fulfillments.return' => ['POST', 'fulfillments/{ref}/return', 'fulfillment.return'],
        'admin.regional.fulfillments.inspect' => ['POST', 'fulfillments/{ref}/inspect', 'fulfillment.inspect'],
        'admin.regional.fulfillments.complete' => ['POST', 'fulfillments/{ref}/complete', 'fulfillment.complete'],
        'admin.regional.settlements.index' => ['GET', 'settlements', 'settlement.read'],
        'admin.regional.settlements.show' => ['GET', 'settlements/{ref}', 'settlement.read'],
        'admin.regional.settlements.prepare' => ['POST', 'settlements/{ref}/prepare', 'settlement.prepare'],
        'admin.regional.settlements.review' => ['POST', 'settlements/{ref}/review', 'settlement.review'],
        'admin.regional.settlements.void' => ['POST', 'settlements/{ref}/void', 'settlement.review'],
        'admin.regional.settlements.ack' => ['POST', 'settlements/{ref}/ack', 'settlement.ack'],
        'admin.regional.scene.requests' => ['GET', 'requests', 'scene.read'],
        'admin.regional.scene.request' => ['GET', 'requests/{ref}', 'scene.read'],
        'admin.regional.scene.proposals' => ['POST', 'requests/{ref}/proposals', 'scene.design'],
        'admin.regional.scene.proposal-review' => ['POST', 'requests/{ref}/proposal-review', 'scene.design.review'],
        'admin.regional.scene.quotes' => ['POST', 'requests/{ref}/quotes', 'scene.quote'],
        'admin.regional.scene.quote-transition' => ['POST', 'requests/{ref}/quote-transition', 'scene.quote'],
        'admin.regional.scene.quote-review' => ['POST', 'requests/{ref}/quote-review', 'scene.quote.review'],
        'admin.regional.scene.commitments' => ['GET', 'quotes', 'scene.read'],
        'admin.regional.scene.commitment' => ['GET', 'quotes/{ref}', 'scene.read'],
        'admin.regional.scene.commitments.hold' => ['POST', 'quotes/{ref}/holds', 'scene.reserve'],
        'admin.regional.scene.commitments.release' => ['POST', 'quotes/{ref}/release', 'scene.reserve'],
        'admin.regional.scene.commitments.record' => ['POST', 'quotes/{ref}/commercial-record', 'scene.commercial.record'],
        'admin.regional.scene.commitments.review' => ['POST', 'quotes/{ref}/commercial-review', 'scene.commercial.review'],
        'admin.regional.skills.decisions' => ['GET', 'skill-decisions', 'skill.read'],
        'admin.regional.skills.license' => ['POST', 'skill-decisions/licenses', 'skill.license.review'],
        'admin.regional.skills.device' => ['POST', 'skill-decisions/claims', 'skill.device.review'],
        'admin.regional.skills.freeze' => ['POST', 'skill-decisions/{ref}/freeze', 'skill.freeze'],
        'admin.regional.service.tickets' => ['GET', 'service-tickets', 'service.read'],
        'admin.regional.service.tickets.detail' => ['GET', 'service-tickets/{ref}', 'service.read'],
        'admin.regional.service.tickets.assign' => ['POST', 'service-tickets/{ref}/assign', 'service.assign'],
        'admin.regional.service.tickets.complete' => ['POST', 'service-tickets/{ref}/complete', 'service.task.complete'],
        'admin.regional.service.projects' => ['GET', 'projects', 'service.read'],
        'admin.regional.service.projects.detail' => ['GET', 'projects/{ref}', 'service.read'],
        'admin.regional.service.projects.assign' => ['POST', 'projects/{ref}/tasks/{task}/assign', 'service.assign'],
        'admin.regional.service.projects.complete' => ['POST', 'projects/{ref}/tasks/{task}/complete', 'service.task.complete'],
        'admin.regional.service.reviews' => ['GET', 'project-reviews', 'service.progress'],
        'admin.regional.service.reviews.detail' => ['GET', 'project-reviews/{ref}', 'service.progress'],
        'admin.regional.service.reviews.evaluate' => ['POST', 'project-reviews/{ref}/evaluate', 'service.evaluate'],
        'admin.regional.service.reviews.review' => ['POST', 'project-reviews/{ref}/review', 'service.review'],
        'admin.regional.service.reviews.cancel' => ['POST', 'project-reviews/{ref}/cancel', 'service.cancel'],
        'admin.regional.service.reviews.rectify' => ['POST', 'project-reviews/{ref}/rectify', 'service.rectify'],
        'admin.regional.service.reviews.returned' => ['POST', 'project-reviews/{ref}/returned', 'service.returned'],
        'admin.regional.service.reviews.resolve' => ['POST', 'project-reviews/{ref}/resolve', 'service.resolve'],
        'admin.regional.service.reviews.record' => ['POST', 'project-reviews/{ref}/record', 'service.record'],
        'admin.regional.service.reviews.verify' => ['POST', 'project-reviews/{ref}/verify', 'service.verify'],
        'admin.regional.service.reviews.settle' => ['POST', 'project-reviews/{ref}/settle', 'service.settle'],
        'admin.regional.hq.summary' => ['GET', 'hq/summary', 'hq.summary'],
        'admin.regional.migration.index' => ['GET', 'migration-batches', 'migration.audit'],
        'admin.regional.migration.reconciliation' => ['GET', 'migration-batches/{ref}/reconciliation', 'migration.audit'],
        'admin.regional.audits' => ['GET', 'audits', 'regional.audit'],
    ],

    'route_permissions' => [
        // 仪表盘与全局检索
        'admin.dashboard.stats'                     => 'dashboard',
        'admin.dashboard.ops'                       => 'dashboard.overview',
        'admin.alerts.read'                         => 'dashboard.alerts',
        'admin.alerts.read-all'                     => 'dashboard.alerts',
        'admin.after-sales.show'                    => 'dashboard.after-sales',
        'admin.after-sales.approve'                 => 'dashboard.after-sales.approve',
        'admin.after-sales.reject'                  => 'dashboard.after-sales.reject',

        // 扩展全球/工作台检索
        'admin.search.skills'                       => 'catalog.skills',
        'admin.search.developers'                   => 'customers.developers',
        'admin.search.cooperations'                 => 'customers.cooperations',

        // 销售预订列表与数据接口
        'admin.sales.bookings.index'                => 'sales.bookings',
        'admin.sales.bookings.get'                  => 'sales.bookings',

        // 场景目录管理写操作
        'admin.catalog.scenes.store'                => 'catalog.scenes.create',
        'admin.catalog.scenes.update'               => 'catalog.scenes.edit',
        'admin.catalog.scenes.status'               => 'catalog.scenes.edit',
        'admin.catalog.scenes.hot'                  => 'catalog.scenes.edit',
        'admin.catalog.scenes.consult-count'        => 'catalog.scenes.edit',
        'admin.catalog.scenes.mass_update'          => 'catalog.scenes.edit',
        'admin.catalog.scenes.mass_delete'          => 'catalog.scenes.delete',

        // 技能版本 / 导入 / 资产 / 上下架管理
        'admin.catalog.skills.edit'                 => 'catalog.skills',
        'admin.catalog.skills.import.store'         => 'catalog.skill-import',
        'admin.catalog.skills.versions.store'       => 'catalog.skills.manage',
        'admin.catalog.skills.versions.update'      => 'catalog.skills.manage',
        'admin.catalog.skills.assets.store'         => 'catalog.skills.manage',
        'admin.catalog.skills.versions.publish'     => 'catalog.skills.manage',
        'admin.catalog.skills.versions.relist'      => 'catalog.skills.manage',
        'admin.catalog.skills.versions.delete'      => 'catalog.skills.manage',

        // 技能准入审核台
        'admin.catalog.skill-reviews.show'          => 'catalog.skill-reviews',
        'admin.catalog.skill-reviews.judge'         => 'catalog.skill-reviews.judge',
        'admin.catalog.skill-reviews.layer0'        => 'catalog.skill-reviews.judge',

        // 机型库 / 类目 / 标签 / 配件适配写操作
        'admin.catalog.device-models.store'         => 'catalog.device-models.create',
        'admin.catalog.device-models.update'        => 'catalog.device-models.edit',
        'admin.catalog.skill-categories.store'      => 'catalog.skill-categories.create',
        'admin.catalog.skill-categories.update'     => 'catalog.skill-categories.edit',
        'admin.catalog.skill-tags.store'            => 'catalog.skill-tags.create',
        'admin.catalog.skill-tags.update'           => 'catalog.skill-tags.edit',
        'admin.catalog.accessories.profile.update'  => 'catalog.products.edit',
        'admin.catalog.accessories.fitments.store'  => 'catalog.products.edit',
        'admin.catalog.accessories.fitments.delete' => 'catalog.products.edit',

        // 内容安全 / 举报 / 评价处置台
        'admin.catalog.content-security.dispose'         => 'catalog.content-security.dispose',
        'admin.catalog.skill-reports.dispose'            => 'catalog.skill-reports.dispose',
        'admin.catalog.skill-review-moderation.moderate' => 'catalog.skill-review-moderation.moderate',

        // 开发者管理 / 实名审核 / 启停
        'admin.customers.developers.cert.download'               => 'customers.developers.view',
        'admin.customers.developers.realname.approve'            => 'customers.developers.review',
        'admin.customers.developers.realname.reject'             => 'customers.developers.review',
        'admin.customers.developers.realname.layer.approve'      => 'customers.developers.review',
        'admin.customers.developers.realname.layer.reject'       => 'customers.developers.review',
        'admin.customers.developers.realname.layer.approve_all'  => 'customers.developers.review',
        'admin.customers.developers.status'                      => 'customers.developers.review',

        // 生态合作申请 & 快捷/专属发码（发码严格要求 developer-invites.manage 权限）
        'admin.customers.cooperations.status'       => 'customers.cooperations.review',
        'admin.customers.cooperations.invites.store' => 'customers.developer-invites.manage',
        'admin.customers.cooperations.issue_invite' => 'customers.developer-invites.manage',

        // 客服中心 & 在线工作台
        'admin.customers.tickets.updates'               => 'customers.tickets.view',
        'admin.customers.support.workbench'             => 'customers.tickets.view',
        'admin.customers.support.conversations'         => 'customers.tickets.view',
        'admin.customers.support.workbench-script'      => 'customers.tickets.view',
        'admin.customers.tickets.reply'                 => 'customers.tickets.handle',
        'admin.customers.tickets.read'                  => 'customers.tickets.handle',
        'admin.customers.tickets.claim'                 => 'customers.tickets.handle',
        'admin.customers.tickets.release'               => 'customers.tickets.handle',
        'admin.customers.tickets.transfer'              => 'customers.tickets.handle',
        'admin.customers.tickets.hold'                  => 'customers.tickets.handle',
        'admin.customers.tickets.resume'                => 'customers.tickets.handle',
        'admin.customers.tickets.notes.store'           => 'customers.tickets.handle',
        'admin.customers.tickets.typing'                => 'customers.tickets.handle',
        'admin.customers.tickets.status'                => 'customers.tickets.handle',
        'admin.customers.support.presence'              => 'customers.tickets.handle',
        'admin.customers.support.quick-replies.event'   => 'customers.tickets.handle',
        'admin.customers.tickets.escalate'              => 'customers.incidents.handle',

        // 事故受理
        'admin.customers.incidents.handle'          => 'customers.incidents.handle',

        // 合规备案台账写操作
        'admin.settings.compliance.store'           => 'settings.compliance.create',
        'admin.settings.compliance.update'          => 'settings.compliance.edit',
    ],
];
