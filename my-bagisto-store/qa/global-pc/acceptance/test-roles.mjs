// 只用于隔离测试。每个账号的写操作按表列举，预检逐条复核。
export const basic = {
  "pc_intake": {
    "business_idempotency_keys": "INSERT, UPDATE",
    "pc_customer_links": "INSERT, UPDATE",
    "pc_inquiries": "INSERT, UPDATE",
    "pc_inquiry_locks": "INSERT",
    "business_outbox": "INSERT",
    "jobs": "INSERT",
    "operation_log": "INSERT"
  },
  "pc_receipt": {
    "business_idempotency_keys": "INSERT, UPDATE",
    "pc_customer_links": "INSERT, UPDATE",
    "pc_skill_acknowledgments": "INSERT",
    "pc_skill_deliveries": "INSERT, UPDATE",
    "skill_entitlements": "UPDATE",
    "pc_installation_reports": "INSERT",
    "operation_log": "INSERT",
    "risk_acknowledgment": "INSERT"
  },
  "pc_trade": {
    "business_idempotency_keys": "INSERT, UPDATE",
    "pc_customer_links": "INSERT, UPDATE",
    "orders": "INSERT, UPDATE",
    "order_items": "INSERT, UPDATE",
    "order_payment": "INSERT",
    "addresses": "INSERT, UPDATE",
    "order_submissions": "INSERT, UPDATE",
    "product_ordered_inventories": "INSERT, UPDATE",
    "pc_order_contexts": "INSERT",
    "pc_order_line_snapshots": "INSERT",
    "pc_order_cancellations": "INSERT",
    "pc_rental_allocations": "INSERT, UPDATE",
    "pc_market_holds": "INSERT, UPDATE",
    "pc_market_contracts": "INSERT",
    "pc_skill_purchases": "INSERT",
    "payment_attempts": "INSERT, UPDATE",
    "operation_log": "INSERT",
    "business_outbox": "INSERT",
    "jobs": "INSERT",
    "notifications": "INSERT",
    "pc_asset_scopes": "INSERT, UPDATE",
    "pc_gateway_dispatches": "INSERT",
    "pc_after_sale_claims": "INSERT",
    "after_sale": "INSERT",
    "skill_entitlements": "INSERT, UPDATE"
  },
  "pc_notice": {
    "business_outbox": "UPDATE",
    "business_event_receipts": "INSERT",
    "operation_log": "INSERT",
    "jobs": "DELETE, INSERT, UPDATE",
    "failed_jobs": "INSERT",
    "pc_inquiry_notices": "INSERT"
  },
  "pc_hookfail": {
    "payment_event_receipts": "INSERT"
  },
  "pc_snapshot": {
    "business_idempotency_keys": "INSERT, UPDATE",
    "pc_customer_links": "INSERT, UPDATE",
    "orders": "INSERT, UPDATE",
    "order_items": "INSERT, UPDATE",
    "order_payment": "INSERT",
    "addresses": "INSERT, UPDATE",
    "order_submissions": "INSERT, UPDATE",
    "product_ordered_inventories": "INSERT, UPDATE",
    "pc_order_contexts": "INSERT",
    "pc_order_cancellations": "INSERT",
    "pc_market_holds": "INSERT, UPDATE",
    "pc_market_contracts": "INSERT",
    "operation_log": "INSERT",
    "business_outbox": "INSERT",
    "jobs": "INSERT",
    "notifications": "INSERT",
    "pc_asset_scopes": "INSERT, UPDATE"
  },
  "pc_return": {
    "payment_event_receipts": "INSERT, UPDATE",
    "regional_money_entries": "INSERT",
    "payment_attempts": "UPDATE",
    "pc_refund_allocations": "UPDATE",
    "reconciliation_cases": "INSERT, UPDATE",
    "after_sale": "UPDATE",
    "order_items": "UPDATE"
  },
  "pc_finance": {
    "admin_region_audits": "INSERT",
    "business_idempotency_keys": "INSERT, UPDATE",
    "payment_attempts": "INSERT, UPDATE",
    "pc_finance_reviews": "INSERT",
    "after_sale": "UPDATE",
    "pc_refund_allocations": "INSERT, UPDATE",
    "pc_gateway_dispatches": "INSERT"
  },
  "pc_dispatch": {
    "admin_region_audits": "INSERT",
    "business_idempotency_keys": "INSERT, UPDATE",
    "market_fulfillments": "INSERT, UPDATE",
    "market_delivery_units": "INSERT, UPDATE",
    "market_delivery_actions": "INSERT",
    "orders": "UPDATE",
    "order_items": "UPDATE",
    "product_inventories": "UPDATE",
    "product_ordered_inventories": "UPDATE",
    "pc_rental_allocations": "UPDATE",
    "pc_market_holds": "UPDATE",
    "regional_money_entries": "INSERT"
  },
  "pc_bill": {
    "admin_region_audits": "INSERT",
    "business_idempotency_keys": "INSERT, UPDATE",
    "pc_partner_settlements": "INSERT, UPDATE",
    "pc_partner_settlement_items": "INSERT",
    "pc_settlement_notices": "INSERT, UPDATE",
    "pc_finance_reviews": "INSERT"
  },
  "pc_match": {
    "pc_statement_batches": "INSERT",
    "pc_statement_rows": "INSERT",
    "reconciliation_cases": "INSERT, UPDATE"
  },
  "pc_cert": {
    "admin_region_audits": "INSERT",
    "business_idempotency_keys": "INSERT, UPDATE",
    "pc_device_disputes": "INSERT, UPDATE",
    "pc_device_claims": "INSERT, UPDATE",
    "skill_market_grants": "INSERT, UPDATE",
    "pc_skill_decisions": "INSERT",
    "pc_asset_scopes": "INSERT, UPDATE"
  }
}
export const finance = {
  "pc_cases": {
    "admin_region_audits": "INSERT",
    "business_idempotency_keys": "INSERT, UPDATE",
    "reconciliation_cases": "UPDATE",
    "pc_finance_reviews": "INSERT"
  },
  "pc_settle": {
    "payment_event_receipts": "INSERT, UPDATE",
    "regional_money_entries": "INSERT",
    "payment_attempts": "UPDATE",
    "pc_refund_allocations": "UPDATE",
    "reconciliation_cases": "INSERT, UPDATE",
    "after_sale": "UPDATE",
    "order_items": "UPDATE",
    "pc_gateway_dispatches": "UPDATE",
    "orders": "UPDATE",
    "business_outbox": "INSERT, UPDATE",
    "operation_log": "INSERT"
  }
}

export const documents = {
  "pc_enroll": {
    "admin_region_audits": "INSERT",
    "business_idempotency_keys": "INSERT, UPDATE",
    "market_payment_accounts": "INSERT, UPDATE",
    "pc_finance_reviews": "INSERT"
  },
  "pc_bank": {
    "admin_region_audits": "INSERT",
    "business_idempotency_keys": "INSERT, UPDATE",
    "payment_attempts": "UPDATE",
    "regional_money_entries": "INSERT",
    "orders": "UPDATE",
    "pc_finance_reviews": "INSERT",
    "reconciliation_cases": "INSERT"
  },
  "pc_proof": {
    "business_idempotency_keys": "INSERT, UPDATE",
    "pc_customer_links": "INSERT, UPDATE",
    "pc_private_attachments": "INSERT"
  }
}

const sharedMember = {
  business_idempotency_keys:'INSERT, UPDATE',
  pc_customer_links:'INSERT, UPDATE',
  addresses:'INSERT, UPDATE'
}
export const profiles = {
  pc_member:{...sharedMember,pc_asset_scopes:'INSERT, UPDATE',wishlist_items:'INSERT'},
  pc_addressfail:{...sharedMember}
}

export const conversions = {
  pc_proof:documents.pc_proof,
  pc_claim:{
    business_idempotency_keys:'INSERT, UPDATE',pc_customer_links:'INSERT, UPDATE',pc_inquiries:'UPDATE',
    inquiry_claims:'INSERT',inquiry_links:'INSERT',pc_cooperation_intakes:'INSERT',
    pc_scene_scopes:'INSERT',scene_requests:'INSERT, UPDATE',scene_request_contacts:'INSERT',
    scene_request_revisions:'INSERT',scene_activities:'INSERT',scene_service_clocks:'INSERT',
    scene_operation_todos:'INSERT',operation_log:'INSERT',business_outbox:'INSERT'
  },
  pc_follow:{
    admin_region_audits:'INSERT',business_idempotency_keys:'INSERT, UPDATE',pc_inquiries:'UPDATE',inquiry_followups:'INSERT'
  }
}

export const advisory = {
  pc_advisor:{...basic.pc_intake,advisor_turn_keys:'INSERT, UPDATE',advisor_sessions:'INSERT, UPDATE',
    advisor_decisions:'INSERT',advisor_interactions:'INSERT',advisor_receipts:'INSERT'}
}
// 正常移交合作申请还需要登记唯一受理键。保留原只读账号复测故障。
export const cooperation={...conversions,pc_cooperate:{...conversions.pc_claim,pc_inquiry_locks:'INSERT'}}
export const knowledge={...advisory,pc_knowledge:{
  admin_region_audits:'INSERT',business_idempotency_keys:'INSERT, UPDATE',
  advisor_knowledge_releases:'INSERT, UPDATE',advisor_knowledge_terms:'INSERT, UPDATE'
}}
export const extraRoles = {specialist:{},finance,documents,profiles,conversions,advisory,cooperation,knowledge}
