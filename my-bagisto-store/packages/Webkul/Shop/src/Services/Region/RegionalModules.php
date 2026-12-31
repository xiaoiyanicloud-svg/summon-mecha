<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Region;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 在已通过身份复核的区域库中逐个加装。仅支持显式登记的迁移和依赖。 */
final class RegionalModules
{
    private const PLAN = [
        'admin.access' => [
            '2026_12_30_000002_create_admin_region_access', [], [
                'admin_identity_links' => ['issuer', 'subject', 'admin_id', 'status', 'auth_version', 'revoked_at'],
                'admin_region_grants' => ['ref', 'subject', 'target_region', 'market_key', 'permissions',
                    'grant_version', 'valid_from', 'expires_at', 'revoked_at', 'approved_by'],
            ],
        ],
        'admin.transfers' => [
            '2026_12_30_000003_create_admin_region_transfers', ['admin.access'], [
                'admin_switch_tickets' => ['digest', 'state_digest', 'issuer', 'subject', 'audience', 'target_region',
                    'source_market', 'target_market', 'origin_session_hash', 'grant_version', 'expires_at',
                    'used_at', 'revoked_at', 'return_key', 'scope_digest', 'generation'],
                'admin_region_audits' => ['event_ref', 'subject', 'market_key', 'action', 'target_type',
                    'target_ref', 'result', 'reason', 'request_id', 'occurred_at', 'detail'],
            ],
        ],
        'admin.sessions' => [
            '2026_12_30_000004_create_admin_switch_sessions', ['admin.transfers'], [
                'admin_switch_sessions' => ['ref', 'subject', 'direction', 'ticket_digest', 'session_hash', 'market_key',
                    'source_version', 'local_version', 'expires_at', 'activated_at', 'revoked_at',
                    'revoke_event', 'revoke_reason', 'notified_at'],
            ],
        ],
        'admin.exports' => [
            '2026_12_30_000005_create_admin_audit_exports', ['admin.sessions'], [
                'admin_audit_exports' => ['ref', 'subject', 'region', 'market_key', 'scope_digest', 'session_hash', 'link_ref',
                    'grant_version', 'high_water', 'criteria', 'status', 'attempts', 'row_count', 'file_hash',
                    'created_at', 'expires_at', 'finished_at', 'purged_at'],
            ],
        ],
        'catalog.versions' => [
            '2026_12_30_000006_create_master_releases', [], [
                'master_releases' => ['master_uuid', 'version', 'stream_seq', 'event_id', 'action', 'schema_version',
                    'payload', 'digest', 'approved_actor_ref', 'published_at', 'valid_until', 'reason', 'created_at'],
            ],
        ],
        'catalog.records' => [
            '2026_12_30_000007_create_master_records', ['catalog.versions', 'admin.transfers'], [
                'master_records' => ['master_uuid', 'kind', 'source_key', 'market_key', 'current_version', 'status',
                    'owner_id', 'row_version', 'created_at', 'updated_at'],
                'master_drafts' => ['ref', 'record_id', 'base_version', 'input_version', 'author_ref', 'payload',
                    'digest', 'status', 'row_version', 'created_at', 'updated_at'],
            ],
        ],
        'catalog.stream' => [
            '2026_12_30_000008_create_catalog_sync_cursors', ['catalog.versions'], [
                'catalog_sync_cursors' => ['stream', 'consumer', 'contiguous_seq', 'last_event_id', 'last_ok_at',
                    'gap_from', 'last_error', 'lease_until', 'row_version', 'created_at', 'updated_at'],
            ],
        ],
        'catalog.approval' => [
            '2026_12_30_000009_create_catalog_release_decisions', ['catalog.records', 'catalog.stream'], [
                'catalog_release_decisions' => ['event_id', 'draft_ref', 'reviewer_ref', 'release_note', 'created_at'],
            ],
        ],
        'catalog.local' => [
            '2026_12_30_000010_create_local_catalog_links', ['catalog.versions', 'admin.transfers'], [
                'local_catalog_links' => ['origin', 'master_uuid', 'local_kind', 'local_id', 'accepted_version',
                    'digest', 'source_sku_id', 'public_ref', 'withdrawn_version', 'state', 'row_version', 'created_at',
                    'updated_at'],
                'local_catalog_reviews' => ['ref', 'market_key', 'link_id', 'applicant_ref', 'reviewer_ref',
                    'proposal', 'digest', 'state', 'row_version', 'created_at', 'updated_at'],
            ],
        ],
        'catalog.assets' => [
            '2026_12_30_000011_create_catalog_asset_receipts', ['catalog.local'], [
                'catalog_asset_receipts' => ['ref', 'market_key', 'master_uuid', 'version', 'release_digest',
                    'asset_ref', 'content_sha256', 'bytes', 'license_ref', 'purpose', 'skill_asset_id', 'state',
                    'received_at', 'frozen_at'],
            ],
        ],
        'catalog.consumer' => [
            '2026_12_30_000012_create_catalog_inbox', ['catalog.assets', 'catalog.stream'], [
                'catalog_inbox' => ['stream_seq', 'event_id', 'master_uuid', 'version', 'digest', 'fingerprint',
                    'result', 'confirmed_at', 'created_at'],
            ],
        ],
        'market.coverage' => [
            '2026_12_30_000013_create_partner_coverage', ['admin.transfers'], [
                'partner_evidence' => ['ref', 'market_id', 'legal_ref', 'kind', 'claims', 'digest', 'valid_until',
                    'recorded_by', 'revoked_at', 'created_at'],
                'partner_obligations' => ['ref', 'market_id', 'legal_ref', 'recorded_by', 'review_event', 'review_at',
                    'created_at'],
                'partner_capabilities' => ['ref', 'market_id', 'partner_kind', 'partner_id', 'area_id', 'flow',
                    'scope_key', 'mode', 'limits', 'evidence_ref', 'agreement_ref', 'status', 'valid_from', 'valid_to',
                    'reviewer_id', 'created_at', 'updated_at'],
                'partner_decisions' => ['ref', 'market_id', 'partner_ref', 'actor_ref', 'action', 'evidence_ref',
                    'reason', 'version', 'created_at'],
            ],
        ],
        'market.partners.cn' => [
            '2026_12_30_000014_create_merchant_partner_links', ['market.coverage'], [
                'merchant_partner_links' => ['ref', 'market_id', 'partner_code', 'legal_ref', 'display_name',
                    'profile', 'merchant_shop_id', 'application_ref', 'agreement_ref', 'applicant_ref', 'status',
                    'approved_at', 'expires_at', 'row_version', 'created_at', 'updated_at'],
            ],
        ],
        'market.partners.intl' => [
            '2026_12_30_000015_create_regional_partners', ['market.coverage'], [
                'regional_partners' => ['ref', 'market_id', 'partner_code', 'legal_ref', 'display_name', 'profile',
                    'merchant_shop_id', 'application_ref', 'agreement_ref', 'applicant_ref', 'status', 'approved_at',
                    'expires_at', 'row_version', 'created_at', 'updated_at'],
            ],
        ],
        'market.listings' => [
            '2026_12_30_000016_create_market_listings', ['market.coverage', 'catalog.local'], [
                'catalog_localizations' => ['ref', 'market_id', 'link_id', 'content_rev', 'locale', 'title', 'body',
                    'seo', 'media', 'status', 'reviewer_id', 'review_ref', 'digest', 'created_at'],
                'market_supply_sources' => ['ref', 'market_id', 'link_id', 'capability_id', 'sku_ref', 'sku_kind',
                    'sku_id', 'sku_code', 'seller_key', 'source_kind', 'source_key', 'source_code', 'evidence_ref',
                    'checked_by', 'status', 'valid_until', 'created_at'],
                'site_listings' => ['ref', 'market_id', 'channel_id', 'product_id', 'link_id', 'review_ref', 'flow',
                    'release_rev', 'status', 'live_from', 'live_to', 'reviewed_by', 'rank', 'created_by',
                    'translation_refs', 'row_version', 'created_at', 'updated_at'],
                'market_offers' => ['ref', 'market_id', 'listing_id', 'capability_id', 'source_id', 'sku_kind',
                    'sku_id', 'seller_key', 'source_kind', 'source_key', 'price_source', 'service_mode', 'state',
                    'created_by', 'created_at', 'updated_at'],
                'listing_decisions' => ['ref', 'market_id', 'listing_id', 'action', 'actor_ref', 'version',
                    'release_rev', 'reason', 'effective_at', 'created_at'],
            ],
        ],
        'market.prices' => [
            '2026_12_30_000017_create_offer_prices', ['market.listings', 'market.partners.intl'], [
                'offer_price_reviews' => ['ref', 'market_id', 'offer_id', 'source_id', 'binding_version',
                    'prepared_by', 'payload', 'digest', 'status', 'created_at', 'updated_at'],
                'offer_prices' => ['ref', 'offer_id', 'review_id', 'source_id', 'binding_version', 'version', 'tier',
                    'kind', 'currency', 'exponent', 'amount_minor', 'deposit_minor', 'unit', 'tax_mode', 'tax_bps',
                    'terms', 'terms_ref', 'valid_from', 'valid_to', 'approved_by', 'state', 'created_at', 'updated_at'],
            ],
        ],
        'market.resources' => [
            '2026_12_30_000018_create_market_resource_pauses', ['market.listings'], [
                'market_resource_pauses' => ['ref', 'market_id', 'source_id', 'sku_kind', 'sku_id', 'version',
                    'reason', 'until_at', 'paused_by', 'review_count', 'created_at', 'updated_at'],
            ],
        ],
        'market.calendars' => [
            '2026_12_30_000019_create_market_calendars', ['market.resources'], [
                'market_resource_links' => ['ref', 'market_id', 'source_id', 'resource_id', 'kind', 'identity_hash',
                    'created_at'],
                'market_calendars' => ['ref', 'market_id', 'source_id', 'version', 'approval_ref', 'manifest',
                    'digest', 'entered_by', 'valid_until', 'created_at'],
            ],
        ],
        'catalog.aliases' => [
            '2026_12_30_000020_create_catalog_aliases', ['market.listings'], [
                'catalog_url_aliases' => ['locale', 'path', 'link_id', 'market_id', 'kind', 'canonical_path', 'status',
                    'revision', 'approval_ref', 'digest', 'valid_until', 'updated_at'],
            ],
        ],
        'pc.identity' => [
            '2026_12_30_000021_create_pc_identity', [], [
                'pc_customer_links' => ['ref', 'market_id', 'customer_id', 'consent_rev', 'created_at', 'updated_at'],
                'pc_identity_challenges' => ['ref', 'market_id', 'customer_id', 'purpose', 'target_hash', 'scope_hash',
                    'proof_hash', 'binding_hash', 'delivery', 'expires_at', 'consumed_at', 'created_at'],
            ],
        ],
        'pc.assets' => [
            '2026_12_30_000022_create_pc_assets', ['pc.identity'], [
                'pc_asset_scopes' => ['market_id', 'customer_id', 'kind', 'record_id', 'area_id', 'updated_at'],
            ],
        ],
        'pc.inquiries' => [
            '2026_12_30_000023_create_pc_inquiries', ['pc.identity'], [
                'pc_inquiries' => ['ref', 'market_id', 'area_id', 'kind', 'flow', 'origin_key', 'source', 'locale',
                    'spam', 'received_at', 'dup_count', 'last_merged_at', 'customer_id', 'guest_proof_hash',
                    'guest_expires_at', 'submission_id', 'fingerprint', 'contact', 'facts', 'consent_rev',
                    'catalog_rev', 'knowledge_rev', 'stage', 'status', 'assignee_id', 'first_followed_at',
                    'first_quoted_at', 'deleted_at', 'version', 'created_at', 'updated_at'],
                'pc_inquiry_locks' => ['fingerprint', 'created_at'],
                'pc_inquiry_notices' => ['inquiry_id', 'event_id', 'created_at'],
            ],
        ],
        'pc.proofs' => [
            '2026_12_30_000024_create_pc_proofs', ['pc.inquiries'], [
                'pc_private_attachments' => ['ref', 'market_id', 'owner_type', 'owner_ref', 'subject_hash', 'purpose',
                    'object_key', 'digest', 'bytes', 'media_type', 'scan_state', 'policy_rev', 'expires_at',
                    'revoked_at', 'sealed_at', 'created_at', 'updated_at'],
            ],
        ],
        'pc.followups' => [
            '2026_12_30_000025_create_pc_followups', ['pc.inquiries', 'admin.transfers'], [
                'inquiry_followups' => ['inquiry_id', 'seq', 'actor_id', 'actor_ref', 'owner_ref', 'from_status',
                    'to_status', 'from_stage', 'to_stage', 'reason', 'note', 'reply', 'occurred_at', 'event_id'],
            ],
        ],
        'pc.conversions' => [
            '2026_12_30_000026_create_pc_conversions', ['pc.inquiries'], [
                'inquiry_claims' => ['ref', 'inquiry_id', 'customer_id', 'area_id', 'proof_hash', 'consent_rev',
                    'prior_version', 'snapshot', 'recorded_at'],
                'inquiry_links' => ['ref', 'inquiry_id', 'target_kind', 'target_id', 'target_ref', 'linked_by',
                    'consent_rev', 'linked_at', 'intent_hash'],
                'pc_scene_scopes' => ['ref', 'market_id', 'area_id', 'customer_id', 'request_id', 'flow',
                    'revision_ref', 'scene_ref', 'origin', 'consent_rev', 'intent_hash', 'created_at'],
            ],
        ],
        'pc.cooperation' => [
            '2026_12_30_000027_create_pc_cooperation', ['pc.conversions', 'market.coverage'], [
                'pc_cooperation_intakes' => ['ref', 'market_id', 'area_id', 'customer_id', 'legacy_id', 'kind',
                    'contact_ref', 'fingerprint', 'snapshot', 'status', 'legal_ref', 'evidence_ref', 'reason',
                    'reviewer_ref', 'reviewed_at', 'version', 'created_at', 'updated_at'],
            ],
        ],
        'pc.advisor' => [
            '2026_12_30_000028_create_pc_advisor', ['pc.identity'], [
                'advisor_sessions' => ['ref', 'market_id', 'area_id', 'customer_id', 'subject_hash', 'locale', 'flow',
                    'facts', 'history', 'consent_rev', 'knowledge_rev', 'version', 'expires_at', 'ended_at',
                    'created_at', 'updated_at'],
                'advisor_decisions' => ['session_id', 'turn_ref', 'session_version', 'knowledge_rev',
                    'tool_policy_rev', 'evidence_refs', 'decision', 'reason_codes', 'request_id', 'duration_ms',
                    'created_at'],
                'advisor_turn_keys' => ['scope_hash', 'turn_ref', 'intent_hash', 'session_ref', 'version',
                    'created_at'],
            ],
        ],
        'pc.advisor.events' => [
            '2026_12_30_000029_create_pc_advisor_events', ['pc.advisor'], [
                'advisor_interactions' => ['event_ref', 'session_id', 'event', 'entry', 'flow', 'card_ref',
                    'intent_hash', 'occurred_at', 'received_at'],
            ],
        ],
        'advisor.knowledge' => [
            '2026_12_30_000030_create_advisor_knowledge', ['pc.advisor', 'admin.transfers'], [
                'advisor_knowledge_releases' => ['ref', 'market_id', 'domain', 'version', 'digest', 'content',
                    'index_ref', 'evidence', 'valid_from', 'valid_to', 'status', 'author_id', 'approved_by',
                    'published_at', 'withdrawn_at', 'withdrawal_reason', 'created_at', 'updated_at'],
                'advisor_knowledge_terms' => ['market_id', 'release_id', 'item_ref', 'term_hash', 'active',
                    'indexed_at'],
            ],
        ],
        'advisor.tools' => [
            '2026_12_30_000031_create_advisor_tools', ['pc.advisor', 'admin.transfers'], [
                'advisor_tool_policies' => ['ref', 'market_id', 'role_key', 'tool', 'action', 'allowed', 'scope',
                    'policy_version', 'expires_at', 'reason', 'author_ref', 'created_at', 'updated_at'],
                'advisor_policy_history' => ['policy_ref', 'policy_version', 'market_id', 'scope', 'allowed',
                    'actor_ref', 'reason', 'occurred_at'],
            ],
        ],
        'advisor.receipts' => [
            '2026_12_30_000032_create_advisor_receipts', ['pc.advisor', 'pc.inquiries'], [
                'advisor_receipts' => ['session_id', 'session_version', 'inquiry_id', 'review_digest', 'catalog_rev',
                    'knowledge_rev', 'received_at'],
            ],
        ],
        'pc.orders' => [
            '2026_12_30_000033_create_pc_orders', ['pc.assets', 'market.listings'], [
                'pc_order_contexts' => ['ref', 'order_id', 'market_id', 'area_id', 'source', 'flow', 'channel_id',
                    'customer_id', 'submission_hash', 'preview_digest', 'policy_rev', 'terms_hash', 'currency',
                    'exponent', 'totals', 'service_timezone', 'source_quote_id', 'invoice_requested', 'created_at'],
                'pc_order_line_snapshots' => ['order_item_id', 'context_id', 'offer_id', 'source_line_key',
                    'sku_snapshot', 'quantity', 'unit', 'rate_rev', 'amounts', 'schedule', 'terms', 'digest',
                    'created_at'],
            ],
        ],
        'pc.cancellations' => [
            '2026_12_30_000034_create_pc_cancellations', ['pc.orders'], [
                'pc_order_cancellations' => ['ref', 'context_id', 'status', 'reason', 'created_at', 'released_at'],
            ],
        ],
        'pc.rentals' => [
            '2026_12_30_000035_create_pc_rentals', ['pc.orders', 'market.calendars'], [
                'pc_rental_allocations' => ['ref', 'context_id', 'order_item_id', 'resource_id', 'resource_rev',
                    'binding_id', 'merchant_order_id', 'kind', 'link_ref', 'source_id', 'occupies_from',
                    'occupies_until', 'service_end', 'status', 'shipped_at', 'returned_at', 'inspected_at',
                    'inspection_result', 'damage_minor', 'overdue_minor', 'released_at', 'created_at'],
            ],
        ],
        'pc.transfers' => [
            '2026_12_30_000036_create_pc_transfers', ['pc.cancellations'], [
                'pc_bank_intents' => ['ref', 'context_id', 'method', 'account_digest', 'approval_ref', 'amount_minor',
                    'expires_at', 'bank_digest', 'notice_ref', 'notice_id', 'proof_ref', 'created_at', 'updated_at'],
            ],
        ],
        'pc.claims' => [
            '2026_12_30_000037_create_pc_claims', ['pc.assets'], [
                'pc_after_sale_claims' => ['market_id', 'order_id', 'order_item_id', 'after_sale_id', 'quantity',
                    'max_minor', 'evidence_refs', 'created_at'],
            ],
        ],
        'intl.orders' => [
            '2026_12_30_000038_create_intl_orders', ['market.prices', 'pc.rentals', 'pc.cancellations'], [
                'market_payment_accounts' => ['account_ref', 'market_id', 'provider', 'merchant_digest',
                    'credentials_ref', 'currencies', 'methods', 'beneficiary', 'legal_ref', 'approval_ref', 'state',
                    'accept_new', 'accept_callbacks', 'valid_until', 'version', 'recorded_by', 'reviewed_by',
                    'created_at', 'updated_at'],
                'pc_market_contracts' => ['ref', 'context_id', 'market_id', 'template_ref', 'template_rev',
                    'seller_ref', 'payee_ref', 'price_versions', 'terms', 'methods', 'digest', 'accepted_at'],
                'pc_market_holds' => ['context_id', 'order_item_id', 'product_id', 'inventory_source_id', 'partner_id',
                    'capability_id', 'quantity', 'status', 'created_at', 'updated_at'],
            ],
        ],
        'intl.funds' => [
            '2026_12_30_000039_create_intl_funds', ['intl.orders'], [
                'payment_attempts' => ['ref', 'market_id', 'account_id', 'order_id', 'operation', 'original_id',
                    'attempt_key', 'merchant_order_no', 'method', 'amount_minor', 'currency', 'exponent', 'status',
                    'expires_at', 'provider_ref', 'bank_digest', 'reviewed_by', 'recorded_by', 'proof', 'review',
                    'version', 'created_at', 'updated_at'],
                'payment_event_receipts' => ['account_id', 'event_key', 'payload_digest', 'attempt_id', 'provider_tx',
                    'verified_at', 'received_at', 'status', 'result_code', 'event_type'],
                'regional_money_entries' => ['ref', 'order_id', 'attempt_id', 'account_id', 'external_fact_key',
                    'original_entry_id', 'kind', 'signed_minor', 'currency', 'exponent', 'occurred_at',
                    'source_receipt_id', 'reviewer_id', 'created_at'],
                'reconciliation_cases' => ['ref', 'market_id', 'case_key', 'order_id', 'attempt_id', 'reason',
                    'expected', 'observed', 'owner_id', 'status', 'resolution', 'closed_at', 'version', 'created_at'],
                'pc_finance_reviews' => ['ref', 'market_id', 'target_ref', 'action', 'actor_id', 'evidence_ref',
                    'reason', 'created_at'],
            ],
        ],
        'intl.gateway' => [
            '2026_12_30_000040_create_intl_gateway', ['intl.funds'], [
                'pc_gateway_dispatches' => ['attempt_id', 'market_id', 'operation', 'status', 'payload', 'digest',
                    'next_at', 'lease_ref', 'lease_until', 'tries', 'last_error', 'updated_at', 'created_at'],
            ],
        ],
        'intl.refunds' => [
            '2026_12_30_000041_create_intl_refunds', ['intl.funds', 'pc.claims'], [
                'pc_refund_allocations' => ['attempt_id', 'source_id', 'order_item_id', 'after_sale_id', 'quantity',
                    'amount_minor', 'kind', 'status', 'created_at', 'updated_at'],
                'pc_statement_rows' => ['market_id', 'account_id', 'row_digest', 'batch_ref', 'provider_tx', 'kind',
                    'signed_minor', 'currency', 'exponent', 'occurred_at', 'entry_id', 'status', 'created_at'],
                'pc_statement_batches' => ['ref', 'account_id', 'digest', 'matched', 'differences', 'from_at',
                    'until_at', 'created_at'],
            ],
        ],
        'intl.delivery' => [
            '2026_12_30_000042_create_intl_delivery', ['intl.refunds', 'pc.rentals'], [
                'market_fulfillments' => ['ref', 'market_id', 'context_id', 'partner_id', 'capability_id', 'schedule',
                    'status', 'version', 'carrier', 'tracking', 'handover_ref', 'receipt_ref', 'assigned_by',
                    'created_at', 'updated_at'],
                'market_delivery_units' => ['ref', 'fulfillment_id', 'hold_id', 'rental_id', 'resource_ref',
                    'serial_hash', 'active_hash', 'serial', 'status', 'shipped_at', 'returned_at', 'inspected_at',
                    'inspection', 'created_at', 'updated_at'],
                'market_delivery_actions' => ['fulfillment_id', 'revision', 'action', 'evidence_ref', 'actor_id',
                    'details', 'created_at'],
            ],
        ],
        'intl.settlements' => [
            '2026_12_30_000043_create_intl_settlements', ['intl.delivery'], [
                'pc_partner_settlements' => ['ref', 'market_id', 'fulfillment_id', 'partner_id', 'agreement_ref',
                    'revision', 'version', 'currency', 'exponent', 'delta_minor', 'expected_minor', 'snapshot',
                    'facts_digest', 'status', 'preparer_id', 'reviewer_id', 'evidence_ref', 'created_at', 'updated_at'],
                'pc_partner_settlement_items' => ['settlement_id', 'entry_id', 'kind', 'signed_minor', 'basis_minor',
                    'created_at'],
                'pc_settlement_notices' => ['ref', 'settlement_id', 'recipient_ref', 'status', 'digest', 'proof_ref',
                    'created_at', 'updated_at'],
            ],
        ],
        'pc.quotes' => [
            '2026_12_30_000044_create_pc_quotes', ['pc.conversions', 'pc.proofs'], [
                'pc_proposal_scopes' => ['ref', 'scope_id', 'request_revision', 'design_ref', 'design_hash',
                    'assessment_id', 'proposal_id', 'created_at'],
                'pc_quote_scopes' => ['ref', 'proposal_scope_id', 'quote_id', 'market_id', 'terms_ref', 'policy_hash',
                    'prices', 'acceptance_ref', 'created_at'],
                'pc_scene_supplements' => ['scope_id', 'revision', 'note', 'evidence', 'created_at'],
            ],
        ],
        'pc.reservations' => [
            '2026_12_30_000045_create_pc_reservations', ['pc.quotes', 'pc.rentals'], [
                'pc_reservation_scopes' => ['quote_scope_id', 'hold_group', 'members', 'manifest_hash', 'held_by',
                    'created_at'],
                'pc_commercial_scopes' => ['ref', 'quote_scope_id', 'commercial_id', 'evidence_ref', 'proof_hash',
                    'created_by', 'reviewed_by', 'created_at'],
            ],
        ],
        'pc.projects' => [
            '2026_12_30_000046_create_pc_projects', ['pc.reservations'], [
                'project_market_terms' => ['ref', 'project_id', 'market_id', 'area_id', 'locale', 'quote_id',
                    'terms_hash', 'policy_rev', 'currency', 'exponent', 'snapshot', 'created_at'],
            ],
        ],
        'pc.skills' => [
            '2026_12_30_000047_create_pc_skills', ['pc.assets', 'catalog.assets', 'market.calendars'], [
                'skill_market_grants' => ['ref', 'market_id', 'skill_version_id', 'model_key', 'delivery_channel',
                    'license_scope', 'asset_digest', 'evidence_ref', 'valid_from', 'valid_to', 'state', 'reviewer_id',
                    'version', 'created_at'],
                'pc_device_claims' => ['ref', 'market_id', 'customer_id', 'device_id', 'binding_id', 'hardware_hash',
                    'owner_hash', 'evidence_ref', 'proof_hash', 'model_ref', 'model_key', 'firmware', 'valid_from',
                    'valid_to', 'status', 'version', 'reviewer_id', 'created_at'],
                'pc_skill_decisions' => ['ref', 'market_id', 'kind', 'target_ref', 'evidence_ref', 'action', 'status',
                    'actor', 'proof_hash', 'created_at'],
            ],
        ],
        'pc.packages' => [
            '2026_12_30_000048_create_pc_packages', ['pc.skills', 'pc.orders', 'pc.proofs'], [
                'pc_skill_purchases' => ['ref', 'market_id', 'context_id', 'order_item_id', 'entitlement_id',
                    'claim_id', 'grant_id', 'proof_hash', 'created_at'],
                'pc_skill_acknowledgments' => ['ref', 'market_id', 'customer_id', 'entitlement_id', 'claim_id',
                    'grant_id', 'original_id', 'digest', 'expires_at', 'created_at'],
                'pc_skill_deliveries' => ['ref', 'market_id', 'entitlement_id', 'acknowledgment_id', 'download_ref',
                    'asset_ref', 'digest', 'scope_hash', 'status', 'expires_at', 'served_at', 'created_at'],
                'pc_installation_reports' => ['ref', 'delivery_id', 'result', 'evidence', 'created_at'],
            ],
        ],
        'pc.skill_safety' => [
            '2026_12_30_000049_create_pc_skill_safety', ['pc.packages'], [
                'pc_device_disputes' => ['ref', 'hardware_hash', 'evidence_hash', 'status', 'created_at'],
                'pc_skill_suspensions' => ['ref', 'market_id', 'entitlement_id', 'reason', 'order_item_id',
                    'created_at'],
            ],
        ],
        'pc.services' => [
            '2026_12_30_000050_create_pc_services', ['pc.projects', 'pc.skill_safety'], [
                'pc_service_tickets' => ['ref', 'market_id', 'area_id', 'customer_id', 'project_id', 'scene_ticket_id',
                    'claim_id', 'subject_ref', 'purpose', 'description', 'requested_time', 'evidence', 'status',
                    'version', 'resolution', 'created_at', 'updated_at'],
                'pc_service_staff' => ['staff_ref', 'created_at'],
                'service_assignments' => ['ref', 'market_id', 'project_id', 'task_id', 'ticket_id', 'capability_id',
                    'assignee_ref', 'starts_at', 'ends_at', 'timezone', 'status', 'revision', 'active_key', 'plan',
                    'evidence', 'created_by', 'created_at', 'updated_at'],
            ],
        ],
        'pc.project_actions' => [
            '2026_12_30_000051_create_pc_project_actions', ['pc.services', 'pc.proofs'], [
                'pc_project_proofs' => ['market_id', 'project_id', 'upload_id', 'attachment_id', 'purpose', 'digest',
                    'created_at'],
                'pc_project_actions' => ['ref', 'market_id', 'project_id', 'customer_id', 'kind', 'source_id',
                    'base_version', 'evidence', 'created_at'],
                'pc_project_reviews' => ['ref', 'market_id', 'project_id', 'version', 'kind', 'subject',
                    'evidence_ref', 'evidence_hash', 'record_id', 'decision', 'created_at'],
            ],
        ],
        'region.metrics' => [
            '2026_12_30_000052_create_region_metrics', ['pc.inquiries', 'pc.orders'], [
                'regional_metric_snapshots' => ['region', 'market_id', 'day', 'timezone', 'currency_key', 'metric',
                    'definition_version', 'revision', 'value', 'as_of', 'coverage', 'digest'],
                'regional_metric_refreshes' => ['market_id', 'day', 'definition_version', 'definition_digest',
                    'refreshed_at'],
                'regional_metric_definitions' => ['market_id', 'definition_version', 'digest', 'created_at'],
            ],
        ],
        'hq.summary' => [
            '2026_12_30_000053_create_hq_summary', ['region.metrics', 'admin.transfers'], [
                'hq_metric_receipts' => ['region', 'market', 'day', 'definition_version', 'payload', 'digest',
                    'checked_at', 'offline_at'],
            ],
        ],
        'pc.migration' => [
            '2026_12_30_000054_create_pc_migration', ['pc.followups'], [
                'migration_batches' => ['ref', 'source', 'market_id', 'partition_key', 'start_mark', 'end_mark',
                    'manifest_digest', 'totals', 'state', 'checked_by', 'checked_at', 'writer_epoch', 'created_at'],
                'legacy_import_map' => ['source', 'market_id', 'partition_key', 'source_ref_hash', 'source_rev',
                    'kind', 'target_ref', 'batch_ref', 'source_digest', 'tombstone', 'writer', 'applied_at'],
                'legacy_followup_entries' => ['inquiry_id', 'seq', 'kind', 'prior', 'status', 'reason', 'occurred_at',
                    'digest'],
                'legacy_source_partitions' => ['source', 'market_id', 'partition_key', 'writer_epoch', 'writer',
                    'watermark', 'batch_ref', 'updated_at'],
            ],
        ],
        'pc.writer' => [
            '2026_12_30_000055_create_pc_writer', ['pc.migration'], [
                'legacy_writer_transfers' => ['ref', 'partition_id', 'from_writer', 'writer', 'writer_epoch',
                    'batch_ref', 'approval_ref', 'operator_ref', 'reviewer_ref', 'evidence_ref', 'source_digest',
                    'approval_digest', 'gateway_digest', 'delta_count', 'delta_digest', 'applied_at'],
                'legacy_writer_changes' => ['partition_id', 'writer_epoch', 'seq', 'inquiry_ref', 'action', 'digest',
                    'created_at'],
            ],
        ],
    ];

    public static function checkPlan(array $names): void
    {
        $available = [];
        foreach ($names as $name) {
            Deployment::require(isset(self::PLAN[$name]));
            if ($name === 'market.prices' || str_starts_with($name, 'intl.')) {
                Deployment::require(app(RegionRuntime::class)->region === 'INTL');
            }
            if (str_starts_with($name, 'market.partners.')) {
                Deployment::require($name === 'market.partners.'.strtolower(app(RegionRuntime::class)->region));
            }
            foreach (self::PLAN[$name][1] as $dependency) {
                Deployment::require(in_array($dependency, $available, true) || self::installed($dependency));
            }
            $available[] = $name;
        }
    }

    public static function installed(string $name): bool
    {
        if (! isset(self::PLAN[$name])) {
            return false;
        }
        $batch = self::PLAN[$name][0];
        if (app()->bound(RegionRuntime::class)) {
            $counts = app(RegionRuntime::class)->installedMigrations(static function (): array {
                $map = [];
                foreach (DB::table('migrations')->pluck('migration') as $migration) {
                    $map[$migration] = ($map[$migration] ?? 0) + 1;
                }

                return $map;
            });
            if ($counts !== null) {
                return ($counts[$batch] ?? 0) === 1;
            }
        }

        return DB::table('migrations')->where('migration', $batch)->count() === 1;
    }

    public static function apply(array $names): array
    {
        Deployment::require(PHP_SAPI === 'cli' && app(RegionRuntime::class)->role === 'deploy');
        $results = [];
        foreach ($names as $name) {
            [$batch, , $tables] = self::PLAN[$name];
            $count = DB::table('migrations')->where('migration', $batch)->count();
            Deployment::require($count <= 1);
            if (! $count) {
                foreach (array_keys($tables) as $table) {
                    Deployment::require(! Schema::hasTable($table));
                }
                app('migrator')->run([__DIR__.'/../../Database/RegionalMigrations/'.$batch.'.php'], ['step' => true]);
                app(RegionRuntime::class)->clearInstalledMigrations();
            }
            Deployment::require(self::installed($name));
            foreach ($tables as $table => $columns) {
                Deployment::require(Schema::hasColumns($table, $columns));
            }
            $results[$name] = $count ? 'verified' : 'installed';
        }

        return $results;
    }
}
