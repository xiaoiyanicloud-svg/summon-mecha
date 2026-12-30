<?php

// 区域岗位另表加载，不出现在原国内角色编辑器，也不继承旧 all 通配许可。
if (($regionalRegistry ?? false) === true) {
    return [
        'admin.regional.contexts' => 'regional.enter',
        'admin.regional.switch' => 'regional.switch',
        'admin.regional.switch.accept' => 'regional.accept',
        'admin.regional.grants.index' => 'regional.grants.read',
        'admin.regional.grants.update' => 'regional.grants.write',
        'admin.regional.markets' => 'market.read',
        'admin.regional.markets.update' => 'market.configure',
        'admin.regional.exports.create' => 'regional.audit.export',
        'admin.regional.exports.status' => 'regional.audit.export',
        'admin.regional.exports.file' => 'regional.audit.export',
        'admin.regional.masters.index' => 'catalog.master.read',
        'admin.regional.masters.show' => 'catalog.master.read',
        'admin.regional.masters.publish' => 'catalog.master.publish',
        'admin.regional.masters.withdraw' => 'catalog.master.withdraw',
        'admin.regional.partners.index' => 'partner.read',
        'admin.regional.partners.show' => 'partner.read',
        'admin.regional.partners.create' => 'partner.create',
        'admin.regional.partners.review' => 'partner.review',
        'admin.regional.partners.capability' => 'partner.capability',
        'admin.regional.listings.index' => 'listing.read',
        'admin.regional.listings.create' => 'listing.create',
        'admin.regional.listings.publish' => 'listing.publish',
        'admin.regional.listings.withdraw' => 'listing.withdraw',
        'admin.regional.offers.index' => 'offer.read',
        'admin.regional.offers.create' => 'offer.create',
        'admin.regional.offers.prices' => 'pricing.write',
        'admin.regional.resources.index' => 'resource.read',
        'admin.regional.resources.pause' => 'resource.pause',
        'admin.regional.customers.index' => 'customer.read',
        'admin.regional.customers.show' => 'customer.read',
        'admin.regional.inquiries.index' => 'inquiry.read',
        'admin.regional.inquiries.show' => 'inquiry.read',
        'admin.regional.inquiries.follow' => 'inquiry.follow',
        'admin.regional.cooperations.index' => 'partner.read',
        'admin.regional.cooperations.show' => 'partner.read',
        'admin.regional.cooperations.review' => 'partner.review',
        'admin.regional.advisor.knowledge' => 'advisor.read',
        'admin.regional.advisor.knowledge.show' => 'advisor.read',
        'admin.regional.advisor.draft' => 'advisor.draft',
        'admin.regional.advisor.publish' => 'advisor.publish',
        'admin.regional.advisor.withdraw' => 'advisor.withdraw',
        'admin.regional.advisor.reindex' => 'advisor.reindex',
        'admin.regional.advisor.tools' => 'advisor.policy',
        'admin.regional.advisor.tools.create' => 'advisor.policy',
        'admin.regional.advisor.tools.update' => 'advisor.policy',
        'admin.regional.orders.index' => 'order.read',
        'admin.regional.orders.show' => 'order.read',
        'admin.regional.finance.accounts' => 'finance.read',
        'admin.regional.finance.enroll' => 'finance.account.record',
        'admin.regional.finance.confirm' => 'finance.account.review',
        'admin.regional.finance.payments' => 'finance.read',
        'admin.regional.finance.record' => 'finance.record',
        'admin.regional.finance.review' => 'finance.review',
        'admin.regional.finance.cases' => 'finance.read',
        'admin.regional.finance.resolve' => 'finance.resolve',
        'admin.regional.refunds.claims' => 'after_sale.read',
        'admin.regional.refunds.decision' => 'after_sale.review',
        'admin.regional.refunds.bank' => 'finance.review',
        'admin.regional.refunds.store' => 'finance.refund',
        'admin.regional.fulfillments.index' => 'fulfillment.read',
        'admin.regional.fulfillments.show' => 'fulfillment.read',
        'admin.regional.fulfillments.assign' => 'fulfillment.assign',
        'admin.regional.fulfillments.ship' => 'fulfillment.ship',
        'admin.regional.fulfillments.handover' => 'fulfillment.handover',
        'admin.regional.fulfillments.return' => 'fulfillment.return',
        'admin.regional.fulfillments.inspect' => 'fulfillment.inspect',
        'admin.regional.fulfillments.complete' => 'fulfillment.complete',
        'admin.regional.settlements.index' => 'settlement.read',
        'admin.regional.settlements.show' => 'settlement.read',
        'admin.regional.settlements.prepare' => 'settlement.prepare',
        'admin.regional.settlements.review' => 'settlement.review',
        'admin.regional.settlements.void' => 'settlement.review',
        'admin.regional.settlements.ack' => 'settlement.ack',
        'admin.regional.scene.requests' => 'scene.read',
        'admin.regional.scene.request' => 'scene.read',
        'admin.regional.scene.proposals' => 'scene.design',
        'admin.regional.scene.proposal-review' => 'scene.design.review',
        'admin.regional.scene.quotes' => 'scene.quote',
        'admin.regional.scene.quote-transition' => 'scene.quote',
        'admin.regional.scene.quote-review' => 'scene.quote.review',
        'admin.regional.scene.commitments' => 'scene.read',
        'admin.regional.scene.commitment' => 'scene.read',
        'admin.regional.scene.commitments.hold' => 'scene.reserve',
        'admin.regional.scene.commitments.release' => 'scene.reserve',
        'admin.regional.scene.commitments.record' => 'scene.commercial.record',
        'admin.regional.scene.commitments.review' => 'scene.commercial.review',
        'admin.regional.skills.decisions' => 'skill.read',
        'admin.regional.skills.license' => 'skill.license.review',
        'admin.regional.skills.device' => 'skill.device.review',
        'admin.regional.skills.freeze' => 'skill.freeze',
        'admin.regional.service.tickets' => 'service.read',
        'admin.regional.service.tickets.detail' => 'service.read',
        'admin.regional.service.tickets.assign' => 'service.assign',
        'admin.regional.service.tickets.complete' => 'service.task.complete',
        'admin.regional.service.projects' => 'service.read',
        'admin.regional.service.projects.detail' => 'service.read',
        'admin.regional.service.projects.assign' => 'service.assign',
        'admin.regional.service.projects.complete' => 'service.task.complete',
        'admin.regional.service.reviews' => 'service.progress',
        'admin.regional.service.reviews.detail' => 'service.progress',
        'admin.regional.service.reviews.evaluate' => 'service.evaluate',
        'admin.regional.service.reviews.review' => 'service.review',
        'admin.regional.service.reviews.cancel' => 'service.cancel',
        'admin.regional.service.reviews.rectify' => 'service.rectify',
        'admin.regional.service.reviews.returned' => 'service.returned',
        'admin.regional.service.reviews.resolve' => 'service.resolve',
        'admin.regional.service.reviews.record' => 'service.record',
        'admin.regional.service.reviews.verify' => 'service.verify',
        'admin.regional.service.reviews.settle' => 'service.settle',
        'admin.regional.hq.summary' => 'hq.summary',
        'admin.regional.migration.index' => 'migration.audit',
        'admin.regional.migration.reconciliation' => 'migration.audit',
        'admin.regional.audits' => 'regional.audit',
    ];
}

return [

    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    |
    | All ACLs related to dashboard will be placed here.
    |
    */
    [
        'key'   => 'dashboard',
        'name'  => 'admin::app.acl.dashboard',
        'route' => 'admin.dashboard.index',
        'sort'  => 1,
    ], [
        // 平台告警收件箱（定时任务产出的待办）
        'key'   => 'dashboard.alerts',
        'name'  => '平台告警',
        'route' => 'admin.alerts.index',
        'sort'  => 2,
    ], [
        // 运营总览（技能平台口径的只读统计）
        'key'   => 'dashboard.overview',
        'name'  => '运营总览',
        'route' => 'admin.dashboard.ops',
        'sort'  => 3,
    ], [
        // 开票登记台账（M9；表 `invoice`，与原生 `invoices` 不是一回事）
        'key'   => 'dashboard.invoices',
        'name'  => '发票（开票登记）',
        'route' => 'admin.invoices.index',
        'sort'  => 4,
    ], [
        // 售后/退款审批台（B-1）
        'key'   => 'dashboard.after-sales',
        'name'  => '售后审批',
        'route' => 'admin.after-sales.index',
        'sort'  => 5,
    ], [
        'key'   => 'dashboard.after-sales.approve',
        'name'  => '批准退款（资金动作）',
        'route' => 'admin.after-sales.approve',
        'sort'  => 1,
    ], [
        'key'   => 'dashboard.after-sales.reject',
        'name'  => '驳回售后申请',
        'route' => 'admin.after-sales.reject',
        'sort'  => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sales
    |--------------------------------------------------------------------------
    |
    | All ACLs related to sales will be placed here.
    |
    */
    [
        'key'   => 'sales',
        'name'  => 'admin::app.acl.sales',
        'route' => 'admin.sales.orders.index',
        'sort'  => 2,
    ], [
        'key'   => 'sales.orders',
        'name'  => 'admin::app.acl.orders',
        'route' => 'admin.sales.orders.index',
        'sort'  => 1,
    ], [
        'key'   => 'sales.orders.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.sales.orders.create',
        'sort'  => 1,
    ], [
        'key'   => 'sales.orders.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.sales.orders.view',
        'sort'  => 2,
    ], [
        'key'   => 'sales.orders.cancel',
        'name'  => 'admin::app.acl.cancel',
        'route' => 'admin.sales.orders.cancel',
        'sort'  => 3,
    ], [
        'key'   => 'sales.invoices',
        'name'  => 'admin::app.acl.invoices',
        'route' => 'admin.sales.invoices.index',
        'sort'  => 2,
    ], [
        'key'   => 'sales.invoices.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.sales.invoices.view',
        'sort'  => 1,
    ], [
        'key'   => 'sales.invoices.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.sales.invoices.store',
        'sort'  => 2,
    ], [
        'key'   => 'sales.shipments',
        'name'  => 'admin::app.acl.shipments',
        'route' => 'admin.sales.shipments.index',
        'sort'  => 3,
    ], [
        'key'   => 'sales.shipments.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.sales.shipments.view',
        'sort'  => 1,
    ], [
        'key'   => 'sales.shipments.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.sales.shipments.store',
        'sort'  => 2,
    ], [
        'key'   => 'sales.refunds',
        'name'  => 'admin::app.acl.refunds',
        'route' => 'admin.sales.refunds.index',
        'sort'  => 4,
    ], [
        'key'   => 'sales.refunds.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.sales.refunds.view',
        'sort'  => 1,
    ], [
        'key'   => 'sales.refunds.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.sales.refunds.store',
        'sort'  => 2,
    ], [
        'key'   => 'sales.transactions',
        'name'  => 'admin::app.acl.transactions',
        'route' => 'admin.sales.transactions.index',
        'sort'  => 5,
    ], [
        'key'   => 'sales.transactions.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.sales.transactions.view',
        'sort'  => 1,
    ], [
        'key'   => 'sales.bookings',
        'name'  => 'admin::app.components.layouts.sidebar.booking-product',
        'route' => 'admin.sales.bookings.index',
        'sort'  => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Catalog
    |--------------------------------------------------------------------------
    |
    | All ACLs related to catalog will be placed here.
    |
    */
    [
        'key'   => 'catalog',
        'name'  => 'admin::app.acl.catalog',
        'route' => 'admin.catalog.products.index',
        'sort'  => 3,
    ], [
        'key'   => 'catalog.products',
        'name'  => 'admin::app.acl.products',
        'route' => 'admin.catalog.products.index',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.products.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.products.store',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.products.copy',
        'name'  => 'admin::app.acl.copy',
        'route' => 'admin.catalog.products.copy',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.products.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.products.edit',
        'sort'  => 3,
    ], [
        'key'   => 'catalog.products.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.products.delete',
        'sort'  => 4,
    ], [
        'key'   => 'catalog.categories',
        'name'  => 'admin::app.acl.categories',
        'route' => 'admin.catalog.categories.index',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.categories.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.categories.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.categories.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.categories.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.categories.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.categories.delete',
        'sort'  => 3,
    ], [
        'key'   => 'catalog.brands',
        'name'  => '品牌管理',
        'route' => 'admin.catalog.brands.index',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.brands.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.brands.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.brands.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.brands.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.brands.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.brands.delete',
        'sort'  => 3,
    ], [
        'key'   => 'catalog.detail-config',
        'name'  => '详情保障与FAQ',
        'route' => 'admin.catalog.detail-config.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.detail-config.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.detail-config.update',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.scenes',
        'name'  => 'admin::app.acl.scenes',
        'route' => 'admin.catalog.scenes.index',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.scenes.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.scenes.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.scenes.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.scenes.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.scenes.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.scenes.delete',
        'sort'  => 3,
    ], [
        // 赛事管理:列表入口(菜单 key 同为 catalog.events)
        'key'   => 'catalog.events',
        'name'  => '赛事活动',
        'route' => 'admin.catalog.events.index',
        'sort'  => 4,
    ], [
        'key'   => 'catalog.events.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.events.create',
        'sort'  => 1,
    ], [
        // delete 只作权限树条目,不映射 DELETE 路由:
        // 写动作由控制器统一返回 403,避免 Bouncer 中间件先以 401 拦截。
        // 此 route 必须排在 catalog.events.edit 之前,让后者的同名映射生效。
        'key'   => 'catalog.events.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.events.edit',
        'sort'  => 3,
    ], [
        'key'   => 'catalog.events.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.events.edit',
        'sort'  => 2,
    ], [
        // 报名列表(G0-04 的 PII 脱敏/导出不在本批次范围内)
        'key'   => 'catalog.events.registrations',
        'name'  => '报名列表',
        'route' => 'admin.catalog.events.registrations',
        'sort'  => 4,
    ], [
        // ── 生态发布工作台（G1-08 ~ G1-11）──────────────────────────────
        // ⚠ 不得复用 catalog.events 授权 G1 动作：旧赛事 CRUD 与可信发布状态机
        //   是两条写路径，授权边界也必须分开。
        // 路由 → 权限的细粒度登记在 config/ecosystem_admin.php；本处的 route 字段
        // 用于权限树展示与角色分配。
        'key'   => 'ecosystem',
        'name'  => '生态发布',
        'route' => 'admin.catalog.ecosystem.index',
        'sort'  => 5,
    ], [
        'key'   => 'ecosystem.events',
        'name'  => '活动发布',
        'route' => 'admin.catalog.ecosystem.index',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.events.view',
        'name'  => '查看活动',
        'route' => 'admin.catalog.ecosystem.events.show',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.events.create',
        'name'  => '新建活动 / 创建修订',
        'route' => 'admin.catalog.ecosystem.events.revisions.store',
        'sort'  => 2,
    ], [
        'key'   => 'ecosystem.events.edit',
        'name'  => '编辑元数据',
        'route' => 'admin.catalog.ecosystem.events.metadata',
        'sort'  => 3,
    ], [
        'key'   => 'ecosystem.events.submit',
        'name'  => '提交审核',
        'route' => 'admin.catalog.ecosystem.events.revisions.submit',
        'sort'  => 4,
    ], [
        'key'   => 'ecosystem.events.review',
        'name'  => '批准 / 拒绝',
        'route' => 'admin.catalog.ecosystem.events.revisions.approve',
        'sort'  => 5,
    ], [
        'key'   => 'ecosystem.events.schedule',
        'name'  => '排期 / 取消排期',
        'route' => 'admin.catalog.ecosystem.events.revisions.schedule',
        'sort'  => 6,
    ], [
        'key'   => 'ecosystem.events.publish',
        'name'  => '立即发布',
        'route' => 'admin.catalog.ecosystem.events.revisions.publish',
        'sort'  => 7,
    ], [
        'key'   => 'ecosystem.events.withhold',
        'name'  => '暂缓 / 恢复',
        'route' => 'admin.catalog.ecosystem.events.withhold',
        'sort'  => 8,
    ], [
        'key'   => 'ecosystem.events.retract',
        'name'  => '撤稿',
        'route' => 'admin.catalog.ecosystem.events.retract',
        'sort'  => 9,
    ], [
        'key'   => 'ecosystem.content',
        'name'  => '资讯发布',
        'route' => 'admin.catalog.ecosystem.content.index',
        'sort'  => 2,
    ], [
        'key'   => 'ecosystem.content.view',
        'name'  => '查看资讯',
        'route' => 'admin.catalog.ecosystem.content.show',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.content.create',
        'name'  => '创建文章',
        'route' => 'admin.catalog.ecosystem.content.store',
        'sort'  => 2,
    ], [
        'key'   => 'ecosystem.content.edit',
        'name'  => '编辑文章 / 创建修订',
        'route' => 'admin.catalog.ecosystem.content.revisions.store',
        'sort'  => 3,
    ], [
        'key'   => 'ecosystem.content.submit',
        'name'  => '提交审核',
        'route' => 'admin.catalog.ecosystem.content.revisions.submit',
        'sort'  => 4,
    ], [
        'key'   => 'ecosystem.content.review',
        'name'  => '批准 / 拒绝',
        'route' => 'admin.catalog.ecosystem.content.revisions.approve',
        'sort'  => 5,
    ], [
        'key'   => 'ecosystem.content.schedule',
        'name'  => '排期 / 取消排期',
        'route' => 'admin.catalog.ecosystem.content.revisions.schedule',
        'sort'  => 6,
    ], [
        'key'   => 'ecosystem.content.publish',
        'name'  => '立即发布',
        'route' => 'admin.catalog.ecosystem.content.revisions.publish',
        'sort'  => 7,
    ], [
        'key'   => 'ecosystem.content.withhold',
        'name'  => '暂缓 / 恢复',
        'route' => 'admin.catalog.ecosystem.content.withhold',
        'sort'  => 8,
    ], [
        'key'   => 'ecosystem.content.retract',
        'name'  => '撤稿',
        'route' => 'admin.catalog.ecosystem.content.retract',
        'sort'  => 9,
    ], [
        'key'   => 'ecosystem.organizers',
        'name'  => '主办方',
        'route' => 'admin.catalog.ecosystem.organizers.index',
        'sort'  => 3,
    ], [
        'key'   => 'ecosystem.organizers.view',
        'name'  => '查看主办方',
        'route' => 'admin.catalog.ecosystem.organizers.index',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.organizers.manage',
        'name'  => '新建主办方',
        'route' => 'admin.catalog.ecosystem.organizers.store',
        'sort'  => 2,
    ], [
        'key'   => 'ecosystem.organizers.verify',
        'name'  => '核验 / 驳回 / 暂停',
        'route' => 'admin.catalog.ecosystem.organizers.verify',
        'sort'  => 3,
    ], [
        // ── 媒体工作台 ────────────────────────────────────────────────
        // 上传与审核刻意分成两个权限：能传文件不等于能批准自己的文件。
        // 列表查看单独成 key，避免只有审核权的人因缺少上传权看不到队列。
        'key'   => 'ecosystem.media',
        'name'  => '生态媒体',
        'route' => 'admin.catalog.ecosystem.media.index',
        'sort'  => 4,
    ], [
        'key'   => 'ecosystem.media.view',
        'name'  => '查看媒体',
        'route' => 'admin.catalog.ecosystem.media.index',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.media.upload',
        'name'  => '上传媒体',
        'route' => 'admin.catalog.ecosystem.media.store',
        'sort'  => 2,
    ], [
        'key'   => 'ecosystem.media.review',
        'name'  => '审核 / 隔离媒体与引用',
        'route' => 'admin.catalog.ecosystem.media.approve',
        'sort'  => 3,
    ], [
        // ── G2 报名运营 ───────────────────────────────────────────────
        // 全局能力只是第一层；能否作用于某活动还由 event_staff_assignments 决定。
        // 审核、取消、PII、导出、签到刻意分权：能审核不等于能看完整联系人。
        'key'   => 'ecosystem.registrations',
        'name'  => '报名运营',
        'route' => 'admin.catalog.ecosystem.registrations.index',
        'sort'  => 5,
    ], [
        'key'   => 'ecosystem.registrations.view',
        'name'  => '查看报名',
        'route' => 'admin.catalog.ecosystem.registrations.index',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.registrations.review',
        'name'  => '审核报名',
        'route' => 'admin.catalog.ecosystem.registrations.approve',
        'sort'  => 2,
    ], [
        'key'   => 'ecosystem.registrations.cancel',
        'name'  => '取消 / 纠正报名',
        'route' => 'admin.catalog.ecosystem.registrations.cancel',
        'sort'  => 3,
    ], [
        'key'   => 'ecosystem.registrations.pii',
        'name'  => '查看完整联系人',
        'route' => 'admin.catalog.ecosystem.registrations.show',
        'sort'  => 4,
    ], [
        'key'   => 'ecosystem.registrations.export',
        'name'  => '导出报名',
        'route' => 'admin.catalog.ecosystem.registrations.export',
        'sort'  => 5,
    ], [        'key'   => 'ecosystem.registrations.checkin',
        'name'  => '签到',
        'route' => 'admin.catalog.ecosystem.registrations.checkin',
        'sort'  => 6,
    ], [        'key'   => 'ecosystem.registrations.settings',
        'name'  => '报名范围配置',
        'route' => 'admin.catalog.ecosystem.registrations.scope',
        'sort'  => 7,
    ], [
        'key'   => 'ecosystem.registrations.staff',
        'name'  => '活动人员范围',
        'route' => 'admin.catalog.ecosystem.registrations.staff',
        'sort'  => 8,
    ], [
        // G3 赛务：系列/届次/赛项/规则与赛程。
        'key'   => 'ecosystem.competition',
        'name'  => '人工赛务',
        'route' => 'admin.catalog.ecosystem.competition.index',
        'sort'  => 9,
    ], [
        'key'   => 'ecosystem.competition.view',
        'name'  => '查看赛务',
        'route' => 'admin.catalog.ecosystem.competition.index',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.competition.settings',
        'name'  => '系列/届次/赛项/规则',
        'route' => 'admin.catalog.ecosystem.competition.tracks.store',
        'sort'  => 2,
    ], [
        'key'   => 'ecosystem.competition.schedule',
        'name'  => '赛程导入',
        'route' => 'admin.catalog.ecosystem.competition.schedule.import',
        'sort'  => 3,
    ], [
        'key'   => 'ecosystem.competition.publish',
        'name'  => '发布赛程',
        'route' => 'admin.catalog.ecosystem.competition.stages.publish',
        'sort'  => 4,
    ], [
        'key'   => 'ecosystem.competition.scoring',
        'name'  => '成绩录入/提交复核',
        'route' => 'admin.catalog.ecosystem.competition.results.submit',
        'sort'  => 5,
    ], [
        'key'   => 'ecosystem.competition.results',
        'name'  => '成绩复核/发布/终审/修订',
        'route' => 'admin.catalog.ecosystem.competition.results.publish',
        'sort'  => 6,
    ], [
        'key'   => 'ecosystem.competition.appeal',
        'name'  => '申诉受理/裁决',
        'route' => 'admin.catalog.ecosystem.competition.appeals.decide',
        'sort'  => 7,
    ], [
        'key'   => 'ecosystem.competition.awards',
        'name'  => '奖项版本/发布',
        'route' => 'admin.catalog.ecosystem.competition.awards.publish',
        'sort'  => 8,
    ], [
        'key'   => 'ecosystem.competition.showcase',
        'name'  => '作品展示审核/发布',
        'route' => 'admin.catalog.ecosystem.competition.showcases.publish',
        'sort'  => 9,
    ], [
        // G4-06 运营指标：只读，口径与数字同页输出。
        'key'   => 'ecosystem.metrics',
        'name'  => '运营指标',
        'route' => 'admin.catalog.ecosystem.metrics.index',
        'sort'  => 10,
    ], [
        'key'   => 'ecosystem.metrics.view',
        'name'  => '查看运营指标',
        'route' => 'admin.catalog.ecosystem.metrics.index',
        'sort'  => 1,
    ], [
        // G4-07 运营工作台：分区展示待办与失败事实。
        'key'   => 'ecosystem.ops',
        'name'  => '运营工作台',
        'route' => 'admin.catalog.ecosystem.ops.index',
        'sort'  => 11,
    ], [
        'key'   => 'ecosystem.ops.view',
        'name'  => '查看运营工作台',
        'route' => 'admin.catalog.ecosystem.ops.index',
        'sort'  => 1,
    ], [
        'key'   => 'ecosystem.ops.retry',
        'name'  => '重排失败通知',
        'route' => 'admin.catalog.ecosystem.ops.outbox.retry',
        'sort'  => 2,
    ], [
        'key' => 'catalog.scene-workflow', 'name' => '场景服务工作台', 'route' => 'admin.catalog.scene-workflow.index', 'sort' => 4,
    ], [
        'key' => 'catalog.scene-workflow.contact', 'name' => '读取联系方式', 'route' => 'admin.catalog.scene-workflow.contact', 'sort' => 2,
    ], [
        'key' => 'catalog.scene-workflow.requests', 'name' => '受理与分派', 'route' => 'admin.catalog.scene-workflow.request', 'sort' => 3,
    ], [
        'key' => 'catalog.scene-workflow.assess', 'name' => '现场与能力评估', 'route' => 'admin.catalog.scene-workflow.assess', 'sort' => 4,
    ], [
        'key' => 'catalog.scene-workflow.quote', 'name' => '编制与发送报价', 'route' => 'admin.catalog.scene-workflow.quote', 'sort' => 5,
    ], [
        'key' => 'catalog.scene-workflow.approve', 'name' => '批准报价', 'route' => 'admin.catalog.scene-workflow.approvals', 'sort' => 6,
    ], [
        'key' => 'catalog.scene-workflow.revision_write', 'name' => '编制场景版本与送审', 'route' => 'admin.catalog.scene-workflow.revisions', 'sort' => 7,
    ], [
        'key' => 'catalog.scene-workflow.revision_review', 'name' => '独立审核场景版本', 'route' => 'admin.catalog.scene-workflow.revision-approvals', 'sort' => 7,
    ], [
        'key' => 'catalog.scene-workflow.publish', 'name' => '发布与撤下场景', 'route' => 'admin.catalog.scene-workflow.publications', 'sort' => 7,
    ], [
        'key' => 'catalog.scene-workflow.supply', 'name' => '价目与供给核验', 'route' => 'admin.catalog.scene-workflow.supply', 'sort' => 8,
    ], [
        'key' => 'catalog.scene-workflow.reserve', 'name' => '资源预留与暂停', 'route' => 'admin.catalog.scene-workflow.hold', 'sort' => 9,
    ], [
        'key' => 'catalog.scene-workflow.deliver', 'name' => '交付任务记录', 'route' => 'admin.catalog.scene-workflow.task', 'sort' => 10,
    ], [
        'key' => 'catalog.scene-workflow.operate', 'name' => '运营与事件恢复', 'route' => 'admin.catalog.scene-workflow.replay', 'sort' => 11,
    ], [
        'key' => 'catalog.scene-workflow.finance', 'name' => '记录线下款项凭证', 'route' => 'admin.catalog.scene-workflow.commercial', 'sort' => 12,
    ], [
        'key' => 'catalog.scene-workflow.finance_review', 'name' => '独立复核线下款项', 'route' => 'admin.catalog.scene-workflow.commercial-review', 'sort' => 13,
    ], [
        'key' => 'catalog.scene-workflow.support', 'name' => '处理服务售后', 'route' => 'admin.catalog.scene-workflow.ticket', 'sort' => 14,

    ], [
        'key' => 'catalog.scene-workflow.acceptance_record', 'name' => '代录客户线下验收凭证', 'route' => 'admin.catalog.scene-workflow.offline-record', 'sort' => 15,
    ], [
        'key' => 'catalog.scene-workflow.acceptance_review', 'name' => '独立复核线下验收凭证', 'route' => 'admin.catalog.scene-workflow.offline-review', 'sort' => 16,
    ], [
        'key' => 'catalog.scene-workflow.policy_view', 'name' => '查看服务政策及日历', 'route' => 'admin.catalog.scene-workflow.configuration', 'sort' => 17,
    ], [
        'key' => 'catalog.scene-workflow.policy_write', 'name' => '编制服务政策及日历', 'route' => 'admin.catalog.scene-workflow.policy-draft', 'sort' => 18,
    ], [
        'key' => 'catalog.scene-workflow.policy_review', 'name' => '独立批准或撤销服务政策', 'route' => 'admin.catalog.scene-workflow.policy-decision', 'sort' => 19,
    ], [
        'key' => 'catalog.scene-workflow.evidence_view', 'name' => '查看内容及任务核验依据', 'route' => 'admin.catalog.scene-workflow.evidence', 'sort' => 20,
    ], [
        'key' => 'catalog.scene-workflow.evidence_review', 'name' => '独立审核公开内容依据', 'route' => 'admin.catalog.scene-workflow.content-evidence-decision', 'sort' => 21,
    ], [
        'key' => 'catalog.scene-workflow.supply_review', 'name' => '独立复核及撤销任务与价格依据', 'route' => 'admin.catalog.scene-workflow.evidence-review', 'sort' => 22,
    ], [
        'key' => 'catalog.scene-workflow.solution_review', 'name' => '独立审核实例方案及 BOM', 'route' => 'admin.catalog.scene-workflow.solution-decision', 'sort' => 23,
    ], [
        'key' => 'catalog.scene-workflow.preserve', 'name' => '私有资料保全及撤销', 'route' => 'admin.catalog.scene-workflow.attachment-action', 'sort' => 24,
    ], [
        'key' => 'catalog.scene-workflow.preserve_read', 'name' => '按保全用途读取受限资料', 'route' => 'admin.catalog.scene-workflow.preserved-attachment', 'sort' => 25,
    ], [
        // 技能管理:技能包的版本 / 交付物 / 安装指引
        'key'   => 'catalog.skills',
        'name'  => '技能管理',
        'route' => 'admin.catalog.skills.index',
        'sort'  => 5,
    ], [
        'key'   => 'catalog.skills.manage',
        'name'  => '版本 / 资产与上下架管理',
        'route' => 'admin.catalog.skills.versions.publish',
        'sort'  => 1,
    ], [
        // 导入台:他平台/动捕技能包 → 中立清单(B-17)
        'key'   => 'catalog.skill-import',
        'name'  => '技能导入',
        'route' => 'admin.catalog.skills.import',
        'sort'  => 5,
    ], [
        // 审核台:技能准入的 L0 / L2 判定(发布闸门在这里落地)
        'key'   => 'catalog.skill-reviews',
        'name'  => '审核台',
        'route' => 'admin.catalog.skill-reviews.index',
        'sort'  => 6,
    ], [
        'key'   => 'catalog.skill-reviews.judge',
        'name'  => '审核判定与 L0 扫检',
        'route' => 'admin.catalog.skill-reviews.judge',
        'sort'  => 1,
    ], [
        // 目标发布审核:每个机型的构建产物独立审核 / 撤销(B3)
        'key'   => 'catalog.target-releases',
        'name'  => '目标发布审核',
        'route' => 'admin.catalog.target-releases.index',
        'sort'  => 6,
    ], [
        'key'   => 'catalog.target-releases.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.catalog.target-releases.show',
        'sort'  => 0,
    ], [
        'key'   => 'catalog.target-releases.approve',
        'name'  => '通过目标发布',
        'route' => 'admin.catalog.target-releases.approve',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.target-releases.reject',
        'name'  => '驳回目标发布',
        'route' => 'admin.catalog.target-releases.reject',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.target-releases.revoke',
        'name'  => '撤销目标发布',
        'route' => 'admin.catalog.target-releases.revoke',
        'sort'  => 3,
    ], [
        // 机型库:兼容性校验的输入
        'key'   => 'catalog.device-models',
        'name'  => '机型库',
        'route' => 'admin.catalog.device-models.index',
        'sort'  => 7,
    ], [
        'key'   => 'catalog.device-models.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.device-models.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.device-models.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.device-models.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.device-models.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.device-models.delete',
        'sort'  => 3,
    ], [
        // 技能类目:技能市场的品类(不是 Bagisto 商品分类)
        'key'   => 'catalog.skill-categories',
        'name'  => '技能类目',
        'route' => 'admin.catalog.skill-categories.index',
        'sort'  => 8,
    ], [
        'key'   => 'catalog.skill-categories.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.skill-categories.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.skill-categories.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.skill-categories.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.skill-categories.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.skill-categories.delete',
        'sort'  => 3,
    ], [
        // 技能标签:市场筛选维度
        'key'   => 'catalog.skill-tags',
        'name'  => '技能标签',
        'route' => 'admin.catalog.skill-tags.index',
        'sort'  => 9,
    ], [
        'key'   => 'catalog.skill-tags.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.skill-tags.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.skill-tags.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.skill-tags.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.skill-tags.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.skill-tags.delete',
        'sort'  => 3,
    ], [
        // 内容安全处置台
        'key'   => 'catalog.content-security',
        'name'  => '内容安全',
        'route' => 'admin.catalog.content-security.index',
        'sort'  => 10,
    ], [
        'key'   => 'catalog.content-security.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.catalog.content-security.show',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.content-security.dispose',
        'name'  => '处置安全告警',
        'route' => 'admin.catalog.content-security.dispose',
        'sort'  => 2,
    ], [
        // 举报处置台（加固 §四 A1）
        'key'   => 'catalog.skill-reports',
        'name'  => '举报处置台',
        'route' => 'admin.catalog.skill-reports.index',
        'sort'  => 11,
    ], [
        'key'   => 'catalog.skill-reports.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.catalog.skill-reports.show',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.skill-reports.dispose',
        'name'  => '处置举报',
        'route' => 'admin.catalog.skill-reports.dispose',
        'sort'  => 2,
    ], [
        // 评价处置台（加固 §四 A1）
        'key'   => 'catalog.skill-review-moderation',
        'name'  => '评价处置台',
        'route' => 'admin.catalog.skill-review-moderation.index',
        'sort'  => 12,
    ], [
        'key'   => 'catalog.skill-review-moderation.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.catalog.skill-review-moderation.show',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.skill-review-moderation.moderate',
        'name'  => '处置评价',
        'route' => 'admin.catalog.skill-review-moderation.moderate',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.attributes',
        'name'  => 'admin::app.acl.attributes',
        'route' => 'admin.catalog.attributes.index',
        'sort'  => 3,
    ], [
        'key'   => 'catalog.attributes.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.attributes.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.attributes.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.attributes.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.attributes.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.attributes.delete',
        'sort'  => 3,
    ], [
        'key'   => 'catalog.families',
        'name'  => 'admin::app.acl.attribute-families',
        'route' => 'admin.catalog.families.index',
        'sort'  => 4,
    ], [
        'key'   => 'catalog.families.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.catalog.families.create',
        'sort'  => 1,
    ], [
        'key'   => 'catalog.families.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.catalog.families.edit',
        'sort'  => 2,
    ], [
        'key'   => 'catalog.families.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.catalog.families.delete',
        'sort'  => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Customers
    |--------------------------------------------------------------------------
    |
    | All ACLs related to customers will be placed here.
    |
    */
    [
        'key'   => 'customers',
        'name'  => 'admin::app.acl.customers',
        'route' => 'admin.customers.customers.index',
        'sort'  => 4,
    ], [
        'key'   => 'customers.customers',
        'name'  => 'admin::app.acl.customers',
        'route' => 'admin.customers.customers.index',
        'sort'  => 1,
    ], [
        'key'   => 'customers.customers.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.customer.create',
        'sort'  => 1,
    ], [
        'key'   => 'customers.customers.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.customers.customers.edit',
        'sort'  => 2,
    ], [
        'key'   => 'customers.customers.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.customers.customers.delete',
        'sort'  => 3,
    ], [
        'key'   => 'customers.addresses',
        'name'  => 'admin::app.acl.addresses',
        'route' => 'admin.customers.customers.addresses.index',
        'sort'  => 2,
    ], [
        'key'   => 'customers.addresses.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.customers.customers.addresses.create',
        'sort'  => 1,
    ], [
        'key'   => 'customers.addresses.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.customers.customers.addresses.edit',
        'sort'  => 2,
    ], [
        'key'   => 'customers.addresses.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.customers.customers.addresses.delete',
        'sort'  => 3,
    ], [
        'key'   => 'customers.note',
        'name'  => 'admin::app.acl.note',
        'route' => 'admin.customer.note.create',
        'sort'  => 3,
    ], [
        'key'   => 'customers.groups',
        'name'  => 'admin::app.acl.groups',
        'route' => 'admin.customers.groups.index',
        'sort'  => 4,
    ], [
        'key'   => 'customers.groups.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.groups.create',
        'sort'  => 1,
    ], [
        'key'   => 'customers.groups.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.customers.groups.update',
        'sort'  => 2,
    ], [
        'key'   => 'customers.groups.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.customers.groups.delete',
        'sort'  => 3,
    ], [
        'key'   => 'customers.reviews',
        'name'  => 'admin::app.acl.reviews',
        'route' => 'admin.customers.customers.review.index',
        'sort'  => 5,
    ], [
        'key'   => 'customers.reviews.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.customers.customers.review.edit',
        'sort'  => 1,
    ], [
        'key'   => 'customers.reviews.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.customers.customers.review.delete',
        'sort'  => 2,
    ], [
        'key'   => 'customers.gdpr_requests',
        'name'  => 'admin::app.acl.gdpr',
        'route' => 'admin.customers.gdpr.index',
        'sort'  => 6,
    ], [
        'key'   => 'customers.gdpr_requests.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.customers.gdpr.edit',
        'sort'  => 1,
    ], [
        'key'   => 'customers.gdpr_requests.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.customers.gdpr.delete',
        'sort'  => 2,
    ], [
        // 开发者主体管理:入驻审核 / 账号处置
        'key'   => 'customers.developers',
        'name'  => '开发者管理',
        'route' => 'admin.customers.developers.index',
        'sort'  => 7,
    ], [
        'key'   => 'customers.developers.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.customers.developers.show',
        'sort'  => 1,
    ], [
        'key'   => 'customers.developers.review',
        'name'  => '实名审核与启停控制',
        'route' => 'admin.customers.developers.realname.approve',
        'sort'  => 2,
    ], [
        // 开发者邀请码（S-11b）:页面入口（菜单/列表）
        'key'   => 'customers.developer-invites',
        'name'  => '开发者邀请码',
        'route' => 'admin.customers.developer-invites.index',
        'sort'  => 8,
    ], [
        // 发码 / 作废是特权写操作,单独权限位（负责人拍板）
        'key'   => 'customers.developer-invites.manage',
        'name'  => '发码 / 作废',
        'route' => 'admin.customers.developer-invites.index',
        'sort'  => 1,
    ], [
        // 客服工单受理台
        'key'   => 'customers.tickets',
        'name'  => '客服工单',
        'route' => 'admin.customers.tickets.index',
        'sort'  => 9,
    ], [
        'key'   => 'customers.tickets.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.customers.tickets.show',
        'sort'  => 1,
    ], [
        'key'   => 'customers.tickets.handle',
        'name'  => '客服受理 / 回复 / 结单',
        'route' => 'admin.customers.tickets.reply',
        'sort'  => 2,
    ], [
        // 事故受理台（安全关键路径，与工单分开授权）
        'key'   => 'customers.incidents',
        'name'  => '事故受理',
        'route' => 'admin.customers.incidents.index',
        'sort'  => 10,
    ], [
        'key'   => 'customers.incidents.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.customers.incidents.show',
        'sort'  => 1,
    ], [
        'key'   => 'customers.incidents.handle',
        'name'  => '事故定责与处置',
        'route' => 'admin.customers.incidents.handle',
        'sort'  => 2,
    ], [
        // 生态合作申请受理台（本体厂商 / RaaS合伙人 / 网红达人 / 合伙人推荐）
        'key'   => 'customers.cooperations',
        'name'  => '合作申请',
        'route' => 'admin.customers.cooperations.index',
        'sort'  => 11,
    ], [
        'key'   => 'customers.cooperations.view',
        'name'  => 'admin::app.acl.view',
        'route' => 'admin.customers.cooperations.show',
        'sort'  => 1,
    ], [
        'key'   => 'customers.cooperations.review',
        'name'  => '审核与指派跟进人员',
        'route' => 'admin.customers.cooperations.status',
        'sort'  => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Marketing
    |--------------------------------------------------------------------------
    |
    | All ACLs related to marketing will be placed here.
    |
    */
    [
        'key'   => 'marketing',
        'name'  => 'admin::app.acl.marketing',
        'route' => 'admin.marketing.promotions.cart_rules.index',
        'sort'  => 6,
    ], [
        'key'   => 'marketing.promotions',
        'name'  => 'admin::app.acl.promotions',
        'route' => 'admin.marketing.promotions.cart_rules.index',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.promotions.cart_rules',
        'name'  => 'admin::app.acl.cart-rules',
        'route' => 'admin.marketing.promotions.cart_rules.index',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.promotions.cart_rules.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.promotions.cart_rules.create',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.promotions.cart_rules.copy',
        'name'  => 'admin::app.acl.copy',
        'route' => 'admin.marketing.promotions.cart_rules.copy',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.promotions.cart_rules.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.promotions.cart_rules.edit',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.promotions.cart_rules.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.promotions.cart_rules.delete',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.promotions.catalog_rules',
        'name'  => 'admin::app.acl.catalog-rules',
        'route' => 'admin.marketing.promotions.catalog_rules.index',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.promotions.catalog_rules.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.promotions.catalog_rules.index',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.promotions.catalog_rules.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.promotions.catalog_rules.edit',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.promotions.catalog_rules.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.promotions.catalog_rules.delete',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.communications',
        'name'  => 'admin::app.acl.communications',
        'route' => 'admin.marketing.communications.email_templates.index',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.communications.email_templates',
        'name'  => 'admin::app.acl.email-templates',
        'route' => 'admin.marketing.communications.email_templates.index',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.communications.email_templates.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.communications.email_templates.create',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.communications.email_templates.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.communications.email_templates.edit',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.communications.email_templates.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.communications.email_templates.delete',
        'sort'  => 4,
    ], [
        'key'   => 'marketing.communications.events',
        'name'  => 'admin::app.acl.events',
        'route' => 'admin.marketing.communications.events.index',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.communications.events.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.communications.events.update',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.communications.events.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.communications.events.edit',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.communications.events.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.communications.events.delete',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.communications.campaigns',
        'name'  => 'admin::app.acl.campaigns',
        'route' => 'admin.marketing.communications.campaigns.index',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.communications.campaigns.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.communications.campaigns.create',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.communications.campaigns.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.communications.campaigns.edit',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.communications.campaigns.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.communications.campaigns.delete',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.communications.subscribers',
        'name'  => 'admin::app.acl.subscribers',
        'route' => 'admin.marketing.communications.subscribers.index',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.communications.subscribers.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.communications.subscribers.edit',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.communications.subscribers.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.communications.subscribers.delete',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.search_seo',
        'name'  => 'admin::app.acl.search-seo',
        'route' => 'admin.marketing.search_seo.url_rewrites.index',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.search_seo.url_rewrites',
        'name'  => 'admin::app.acl.url-rewrites',
        'route' => 'admin.marketing.search_seo.url_rewrites.index',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.search_seo.url_rewrites.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.search_seo.url_rewrites.update',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.search_seo.url_rewrites.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.search_seo.url_rewrites.update',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.search_seo.url_rewrites.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.search_seo.url_rewrites.delete',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.search_seo.search_terms',
        'name'  => 'admin::app.acl.search-terms',
        'route' => 'admin.marketing.search_seo.search_terms.index',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.search_seo.search_terms.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.search_seo.search_terms.update',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.search_seo.search_terms.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.search_seo.search_terms.update',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.search_seo.search_terms.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.search_seo.search_terms.delete',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.search_seo.search_synonyms',
        'name'  => 'admin::app.acl.search-synonyms',
        'route' => 'admin.marketing.search_seo.search_synonyms.index',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.search_seo.search_synonyms.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.search_seo.search_synonyms.update',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.search_seo.search_synonyms.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.search_seo.search_synonyms.update',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.search_seo.search_synonyms.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.search_seo.search_synonyms.delete',
        'sort'  => 3,
    ], [
        'key'   => 'marketing.search_seo.sitemaps',
        'name'  => 'admin::app.acl.sitemaps',
        'route' => 'admin.marketing.search_seo.sitemaps.index',
        'sort'  => 4,
    ], [
        'key'   => 'marketing.search_seo.sitemaps.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.marketing.search_seo.sitemaps.update',
        'sort'  => 1,
    ], [
        'key'   => 'marketing.search_seo.sitemaps.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.marketing.search_seo.sitemaps.update',
        'sort'  => 2,
    ], [
        'key'   => 'marketing.search_seo.sitemaps.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.marketing.search_seo.sitemaps.delete',
        'sort'  => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reporting
    |--------------------------------------------------------------------------
    |
    | All Reporting related to reporting will be placed here.
    |
    */
    [
        'key'   => 'reporting',
        'name'  => 'admin::app.acl.reporting',
        'route' => 'admin.reporting.sales.index',
        'sort'  => 6,
    ], [
        'key'   => 'reporting.sales',
        'name'  => 'admin::app.acl.sales',
        'route' => 'admin.reporting.sales.index',
        'sort'  => 1,
    ], [
        'key'   => 'reporting.customers',
        'name'  => 'admin::app.acl.customers',
        'route' => 'admin.reporting.customers.index',
        'sort'  => 2,
    ], [
        'key'   => 'reporting.products',
        'name'  => 'admin::app.acl.products',
        'route' => 'admin.reporting.products.index',
        'sort'  => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | CMS
    |--------------------------------------------------------------------------
    |
    | All ACLs related to cms will be placed here.
    |
    */
    [
        'key'   => 'cms',
        'name'  => 'admin::app.acl.cms',
        'route' => 'admin.cms.index',
        'sort'  => 7,
    ], [
        'key'   => 'cms.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.cms.create',
        'sort'  => 1,
    ], [
        'key'   => 'cms.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.cms.edit',
        'sort'  => 2,
    ], [
        'key'   => 'cms.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.cms.delete',
        'sort'  => 3,
    ],

    /*
    |--------------------------------------------------------------------------
    | Settings
    |--------------------------------------------------------------------------
    |
    | All ACLs related to settings will be placed here.
    |
    */
    [
        'key'   => 'settings',
        'name'  => 'admin::app.acl.settings',
        'route' => 'admin.settings.users.index',
        'sort'  => 8,
    ], [
        // 合规备案台账（只有查看/新增/编辑，无删除 —— 台账不可抹）
        'key'   => 'settings.compliance',
        'name'  => '备案台账',
        'route' => 'admin.settings.compliance.index',
        'sort'  => 0,
    ], [
        'key'   => 'settings.compliance.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.compliance.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.compliance.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.compliance.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.locales',
        'name'  => 'admin::app.acl.locales',
        'route' => 'admin.settings.locales.index',
        'sort'  => 1,
    ], [
        'key'   => 'settings.locales.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.locales.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.locales.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.locales.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.locales.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.locales.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.currencies',
        'name'  => 'admin::app.acl.currencies',
        'route' => 'admin.settings.currencies.index',
        'sort'  => 2,
    ], [
        'key'   => 'settings.currencies.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.currencies.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.currencies.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.currencies.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.currencies.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.currencies.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.exchange_rates',
        'name'  => 'admin::app.acl.exchange-rates',
        'route' => 'admin.settings.exchange_rates.index',
        'sort'  => 3,
    ], [
        'key'   => 'settings.exchange_rates.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.exchange_rates.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.exchange_rates.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.exchange_rates.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.exchange_rates.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.exchange_rates.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.inventory_sources',
        'name'  => 'admin::app.acl.inventory-sources',
        'route' => 'admin.settings.inventory_sources.index',
        'sort'  => 4,
    ], [
        'key'   => 'settings.inventory_sources.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.inventory_sources.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.inventory_sources.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.inventory_sources.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.inventory_sources.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.inventory_sources.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.channels',
        'name'  => 'admin::app.acl.channels',
        'route' => 'admin.settings.channels.index',
        'sort'  => 5,
    ], [
        'key'   => 'settings.channels.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.channels.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.channels.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.channels.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.channels.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.channels.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.users',
        'name'  => 'admin::app.acl.users',
        'route' => 'admin.settings.users.index',
        'sort'  => 6,
    ], [
        'key'   => 'settings.users.users',
        'name'  => 'admin::app.acl.users',
        'route' => 'admin.settings.users.index',
        'sort'  => 1,
    ], [
        'key'   => 'settings.users.users.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.users.store',
        'sort'  => 1,
    ], [
        'key'   => 'settings.users.users.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.users.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.users.users.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.users.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.roles',
        'name'  => 'admin::app.acl.roles',
        'route' => 'admin.settings.roles.index',
        'sort'  => 7,
    ], [
        'key'   => 'settings.roles.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.roles.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.roles.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.roles.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.roles.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.roles.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.themes',
        'name'  => 'admin::app.acl.themes',
        'route' => 'admin.settings.themes.index',
        'sort'  => 8,
    ], [
        'key'   => 'settings.themes.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.themes.store',
        'sort'  => 1,
    ], [
        'key'   => 'settings.themes.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.themes.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.themes.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.themes.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.taxes',
        'name'  => 'admin::app.acl.taxes',
        'route' => 'admin.settings.taxes.categories.index',
        'sort'  => 9,
    ], [
        'key'   => 'settings.taxes.tax_categories',
        'name'  => 'admin::app.acl.tax-categories',
        'route' => 'admin.settings.taxes.categories.index',
        'sort'  => 1,
    ], [
        'key'   => 'settings.taxes.tax_categories.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.taxes.tax_categories.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.taxes.tax_categories.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.taxes.categories.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.taxes.tax_categories.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.taxes.categories.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.taxes.tax_rates',
        'name'  => 'admin::app.acl.tax-rates',
        'route' => 'admin.settings.taxes.rates.index',
        'sort'  => 2,
    ], [
        'key'   => 'settings.taxes.tax_rates.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.taxes.rates.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.taxes.tax_rates.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.taxes.rates.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.data_transfer',
        'name'  => 'admin::app.acl.data-transfer',
        'route' => 'admin.settings.data_transfer.imports.index',
        'sort'  => 10,
    ], [
        'key'   => 'settings.data_transfer.imports',
        'name'  => 'admin::app.acl.imports',
        'route' => 'admin.settings.data_transfer.imports.index',
        'sort'  => 1,
    ], [
        'key'   => 'settings.data_transfer.imports.create',
        'name'  => 'admin::app.acl.create',
        'route' => 'admin.settings.data_transfer.imports.create',
        'sort'  => 1,
    ], [
        'key'   => 'settings.data_transfer.imports.edit',
        'name'  => 'admin::app.acl.edit',
        'route' => 'admin.settings.data_transfer.imports.edit',
        'sort'  => 2,
    ], [
        'key'   => 'settings.data_transfer.imports.delete',
        'name'  => 'admin::app.acl.delete',
        'route' => 'admin.settings.data_transfer.imports.delete',
        'sort'  => 3,
    ], [
        'key'   => 'settings.data_transfer.imports.import',
        'name'  => 'admin::app.acl.import',
        'route' => 'admin.settings.data_transfer.imports.import',
        'sort'  => 4,
    ],

    /*
    |--------------------------------------------------------------------------
    | Configuration
    |--------------------------------------------------------------------------
    |
    | All ACLs related to configuration will be placed here.
    |
    */
    [
        'key'   => 'configuration',
        'name'  => 'admin::app.acl.configure',
        'route' => 'admin.configuration.index',
        'sort'  => 9,
    ],
];
