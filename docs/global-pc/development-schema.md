# 区域库迁移与索引清单

[返回交付报告](./DEVELOPMENT-HANDOFF.md)

本表从两区共用源码中的 55 份迁移声明整理，按编号列出依赖、字段、索引和外键。数字统计的是源码声明，尚未在最终候选库执行。第一份建立运行身份，再按 [模块计划](../../my-bagisto-store/packages/Webkul/Shop/src/Services/Region/RegionalModules.php) 和本区适用范围增量安装。不要在同一库顺序执行所有条目。市场伙伴的 CN 与 INTL 分开，market.prices、intl.* 只用于国际区。身份表另有禁止变更的触发器。[迁移入口与恢复说明](./regional-schema.md) 以及每张任务卡的回退步骤仍适用。

字段保留 Laravel 类型、长度、空值和默认值。id 表示自增主键，timestamps 表示创建及更新时间。连在字段后的 primary、unique、index、constrained 表示随列声明的约束。单列与复合声明均以链接源码为准。回退优先关闭新写，已受理事实、撤回状态和审计记录应当保留。

## 000001　区域运行身份

[2026_12_30_000001_create_regional_runtime.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000001_create_regional_runtime.php)　依赖 已核准的独立实例和部署身份。

### `region_identity`

`unsignedInteger(id)·primary()`、`enum(region, [CN, INTL])`、`uuid(instance_tag)`、`string(environment, 64)`、`string(schema_rev, 64)`、`dateTime(verified_at, 6)·nullable()`

### `business_markets`

`id()`、`uuid(ref)·unique()`、`string(code, 32)·unique()`、`json(label_i18n)`、`char(country, 2)`、`unsignedInteger(channel_id)`、`char(currency, 3)`、`unsignedInteger(exponent)`、`string(timezone, 64)`、`uuid(seller_org_ref)·nullable()`、`string(status, 32)·default(draft)`、`unsignedBigInteger(policy_rev)·default(1)`、`unsignedBigInteger(row_version)·default(1)`、`timestamps(6)`

独立约束　`foreign(channel_id)·references(id)·on(channels)·restrictOnDelete()`、`index([status, country])`

### `service_areas`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(area_code, 80)`、`string(subdivision, 80)·nullable()`、`string(city_code, 80)·nullable()`、`json(label_i18n)`、`string(timezone, 64)`、`enum(mode, [onsite, remote, shipping])`、`dateTime(valid_from, 6)`、`dateTime(valid_to, 6)·nullable()`、`string(status, 32)·default(draft)`、`unsignedBigInteger(row_version)·default(1)`、`timestamps(6)`

独立约束　`unique([market_id, area_code, mode])`、`index([market_id, status, city_code])`

### `market_features`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(area_key, 80)`、`string(entry, 32)`、`string(flow, 32)`、`string(feature, 96)`、`json(value)`、`boolean(enabled)·default(false)`、`dateTime(effective_at, 6)`、`dateTime(expires_at, 6)·nullable()`、`unsignedInteger(changed_by)`、`unsignedBigInteger(row_version)·default(1)`、`timestamps(6)`

独立约束　`foreign(changed_by)·references(id)·on(admins)·restrictOnDelete()`、`unique([market_id, area_key, entry, flow, feature], pc_market_feature_scope)`

## 000002　admin.access

[2026_12_30_000002_create_admin_region_access.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000002_create_admin_region_access.php)　依赖 本区基础库和运行身份。

### `admin_identity_links`

`id()`、`string(issuer, 80)·charset(ascii)·collation(ascii_bin)`、`uuid(subject)·charset(ascii)·collation(ascii_bin)`、`unsignedInteger(admin_id)·unique()`、`string(status, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(auth_version)`、`dateTime(revoked_at, 6)·nullable()`

独立约束　`unique([issuer, subject])`、`unique(subject)`、`foreign(admin_id)·references(id)·on(admins)·restrictOnDelete()`

### `admin_region_grants`

`id()`、`uuid(ref)·unique()`、`uuid(subject)·charset(ascii)·collation(ascii_bin)`、`enum(target_region, [CN, INTL])`、`string(market_key, 48)·charset(ascii)·collation(ascii_bin)`、`json(permissions)`、`unsignedBigInteger(grant_version)`、`dateTime(valid_from, 6)`、`dateTime(expires_at, 6)·nullable()`、`dateTime(revoked_at, 6)·nullable()`、`unsignedInteger(approved_by)`

独立约束　`unique([subject, target_region, market_key], admin_grant_scope)`、`index([target_region, market_key, expires_at], admin_grant_expiry)`、`foreign(subject)·references(subject)·on(admin_identity_links)·restrictOnDelete()`、`foreign(approved_by)·references(id)·on(admins)·restrictOnDelete()`

## 000003　admin.transfers

[2026_12_30_000003_create_admin_region_transfers.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000003_create_admin_region_transfers.php)　依赖 admin.access。

### `admin_switch_tickets`

`id()`、`char(digest, 64)·unique()`、`char(state_digest, 64)·unique()`、`string(issuer, 80)`、`uuid(subject)·charset(ascii)·collation(ascii_bin)`、`string(audience, 120)`、`enum(target_region, [CN, INTL])`、`string(source_market, 48)`、`string(target_market, 48)`、`string(return_key, 32)`、`char(origin_session_hash, 64)`、`char(scope_digest, 64)`、`unsignedBigInteger(grant_version)`、`unsignedBigInteger(generation)`、`dateTime(expires_at, 6)`、`dateTime(used_at, 6)·nullable()`、`dateTime(revoked_at, 6)·nullable()`

独立约束　`index([expires_at, used_at], switch_expiry)`、`index([subject, origin_session_hash, revoked_at], switch_session)`、`foreign(subject)·references(subject)·on(admin_identity_links)·restrictOnDelete()`

### `admin_region_audits`

`id()`、`uuid(event_ref)·unique()`、`uuid(subject)·charset(ascii)·collation(ascii_bin)`、`string(market_key, 48)`、`string(action, 96)`、`string(target_type, 48)`、`string(target_ref, 96)·nullable()`、`string(result, 32)`、`string(reason, 64)·nullable()`、`uuid(request_id)·index()`、`dateTime(occurred_at, 6)`、`json(detail)`

独立约束　`index([subject, occurred_at], staff_audit_subject)`、`index([market_key, occurred_at], staff_audit_market)`

## 000004　admin.sessions

[2026_12_30_000004_create_admin_switch_sessions.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000004_create_admin_switch_sessions.php)　依赖 admin.transfers。

### `admin_switch_sessions`

`id()`、`uuid(ref)·unique()`、`uuid(subject)·charset(ascii)·collation(ascii_bin)`、`enum(direction, [issued, received])`、`char(ticket_digest, 64)·nullable()·unique()`、`char(session_hash, 64)`、`string(market_key, 48)`、`unsignedBigInteger(source_version)`、`unsignedBigInteger(local_version)`、`dateTime(expires_at, 6)`、`dateTime(activated_at, 6)·nullable()`、`dateTime(revoked_at, 6)·nullable()`、`uuid(revoke_event)·nullable()·unique()`、`string(revoke_reason, 32)·nullable()`、`dateTime(notified_at, 6)·nullable()`

独立约束　`index([direction, notified_at, revoked_at], admin_lease_notify)`、`index([subject, session_hash, revoked_at], admin_lease_session)`、`index([direction, expires_at], admin_lease_expiry)`、`foreign(subject)·references(subject)·on(admin_identity_links)·restrictOnDelete()`

## 000005　admin.exports

[2026_12_30_000005_create_admin_audit_exports.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000005_create_admin_audit_exports.php)　依赖 admin.sessions。

### `admin_audit_exports`

`id()`、`uuid(ref)·unique()`、`uuid(subject)`、`string(region, 8)`、`string(market_key, 48)`、`char(scope_digest, 64)`、`char(session_hash, 64)`、`uuid(link_ref)·nullable()`、`unsignedBigInteger(grant_version)`、`unsignedBigInteger(high_water)`、`json(criteria)`、`string(status, 16)`、`unsignedTinyInteger(attempts)·default(0)`、`unsignedInteger(row_count)·nullable()`、`char(file_hash, 64)·nullable()`、`dateTime(created_at, 6)`、`dateTime(expires_at, 6)`、`dateTime(finished_at, 6)·nullable()`、`dateTime(purged_at, 6)·nullable()`

独立约束　`index([status, attempts, id])`、`index([subject, session_hash, status])`、`index([purged_at, expires_at])`

## 000006　catalog.versions

[2026_12_30_000006_create_master_releases.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000006_create_master_releases.php)　依赖 本区基础库和运行身份。

### `master_releases`

`id()`、`uuid(master_uuid)`、`unsignedBigInteger(version)`、`unsignedBigInteger(stream_seq)·unique()`、`uuid(event_id)·unique()`、`string(action, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedInteger(schema_version)`、`json(payload)`、`char(digest, 64)`、`uuid(approved_actor_ref)`、`dateTime(published_at, 6)`、`dateTime(valid_until, 6)·nullable()`、`string(reason, 48)·charset(ascii)·collation(ascii_bin)·nullable()`、`dateTime(created_at, 6)`

独立约束　`unique([master_uuid, version])`

## 000007　catalog.records

[2026_12_30_000007_create_master_records.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000007_create_master_records.php)　依赖 catalog.versions, admin.transfers。

### `master_records`

`id()`、`uuid(master_uuid)·unique()`、`string(kind, 48)·charset(ascii)·collation(ascii_bin)`、`string(source_key, 120)·charset(ascii)·collation(ascii_bin)`、`string(market_key, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(current_version)·default(0)`、`string(status, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedInteger(owner_id)`、`unsignedBigInteger(row_version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`foreign(owner_id)·references(id)·on(admins)·restrictOnDelete()`、`unique([kind, source_key])`、`index([market_key, status, id])`

### `master_drafts`

`id()`、`uuid(ref)·unique()`、`unsignedBigInteger(record_id)`、`unsignedBigInteger(base_version)`、`unsignedBigInteger(input_version)`、`uuid(author_ref)·charset(ascii)·collation(ascii_bin)`、`json(payload)`、`char(digest, 64)`、`string(status, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(row_version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`foreign(record_id)·references(id)·on(master_records)·restrictOnDelete()`、`foreign(author_ref)·references(subject)·on(admin_identity_links)·restrictOnDelete()`、`index([record_id, status, id])`

## 000008　catalog.stream

[2026_12_30_000008_create_catalog_sync_cursors.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000008_create_catalog_sync_cursors.php)　依赖 catalog.versions。

### `catalog_sync_cursors`

`id()`、`string(stream, 48)·charset(ascii)·collation(ascii_bin)`、`string(consumer, 60)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(contiguous_seq)·default(0)`、`uuid(last_event_id)·nullable()`、`dateTime(last_ok_at, 6)·nullable()`、`unsignedBigInteger(gap_from)·nullable()`、`string(last_error, 48)·charset(ascii)·collation(ascii_bin)·nullable()`、`dateTime(lease_until, 6)·nullable()`、`unsignedBigInteger(row_version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([stream, consumer])`

## 000009　catalog.approval

[2026_12_30_000009_create_catalog_release_decisions.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000009_create_catalog_release_decisions.php)　依赖 catalog.records, catalog.stream。

### `catalog_release_decisions`

`id()`、`uuid(event_id)·unique()`、`uuid(draft_ref)·nullable()·unique()`、`uuid(reviewer_ref)·charset(ascii)·collation(ascii_bin)`、`string(release_note, 400)`、`dateTime(created_at, 6)`

独立约束　`foreign(event_id)·references(event_id)·on(master_releases)·restrictOnDelete()`、`foreign(draft_ref)·references(ref)·on(master_drafts)·restrictOnDelete()`、`foreign(reviewer_ref)·references(subject)·on(admin_identity_links)·restrictOnDelete()`

## 000010　catalog.local

[2026_12_30_000010_create_local_catalog_links.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000010_create_local_catalog_links.php)　依赖 catalog.versions, admin.transfers。

### `local_catalog_links`

`id()`、`string(origin, 48)·charset(ascii)·collation(ascii_bin)`、`uuid(master_uuid)·nullable()`、`string(local_kind, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(local_id)`、`unsignedBigInteger(accepted_version)·nullable()`、`char(digest, 64)·nullable()`、`string(source_sku_id, 128)·collation(utf8mb4_bin)·nullable()`、`uuid(public_ref)·unique()`、`unsignedBigInteger(withdrawn_version)·nullable()`、`string(state, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(row_version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([local_kind, local_id])`、`index([master_uuid, accepted_version])`、`foreign([master_uuid, accepted_version], catalog_local_version_fk) ·references([master_uuid, version])·on(master_releases)·restrictOnDelete()`

### `local_catalog_reviews`

`id()`、`uuid(ref)·unique()`、`string(market_key, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(link_id)·nullable()`、`uuid(applicant_ref)·charset(ascii)·collation(ascii_bin)`、`uuid(reviewer_ref)·charset(ascii)·collation(ascii_bin)·nullable()`、`json(proposal)`、`char(digest, 64)`、`string(state, 48)·charset(ascii)·collation(ascii_bin)`、`unsignedBigInteger(row_version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`foreign(link_id)·references(id)·on(local_catalog_links)·restrictOnDelete()`、`foreign(applicant_ref)·references(subject)·on(admin_identity_links)·restrictOnDelete()`、`foreign(reviewer_ref)·references(subject)·on(admin_identity_links)·restrictOnDelete()`、`index([market_key, state, id])`、`index([link_id, market_key, state])`

## 000011　catalog.assets

[2026_12_30_000011_create_catalog_asset_receipts.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000011_create_catalog_asset_receipts.php)　依赖 catalog.local。

### `catalog_asset_receipts`

`id()`、`uuid(ref)·unique()`、`string(market_key, 48)·charset(ascii)·collation(ascii_bin)`、`uuid(master_uuid)`、`unsignedBigInteger(version)`、`char(release_digest, 64)`、`uuid(asset_ref)`、`char(content_sha256, 64)`、`unsignedBigInteger(bytes)`、`uuid(license_ref)`、`string(purpose, 16)`、`unsignedInteger(skill_asset_id)·nullable()`、`string(state, 16)`、`dateTime(received_at, 6)`、`dateTime(frozen_at, 6)·nullable()`

独立约束　`unique([market_key, master_uuid, version], catalog_asset_receipt_once)`、`index([asset_ref, state])`、`foreign([master_uuid, version], catalog_asset_release_fk) ·references([master_uuid, version])·on(master_releases)·restrictOnDelete()`

## 000012　catalog.consumer

[2026_12_30_000012_create_catalog_inbox.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000012_create_catalog_inbox.php)　依赖 catalog.assets, catalog.stream。

### `catalog_inbox`

`id()`、`unsignedBigInteger(stream_seq)·unique()`、`uuid(event_id)·nullable()·unique()`、`uuid(master_uuid)·nullable()`、`unsignedBigInteger(version)·nullable()`、`char(digest, 64)·nullable()`、`char(fingerprint, 64)`、`string(result, 24)`、`dateTime(confirmed_at, 6)·nullable()`、`dateTime(created_at, 6)`

独立约束　`unique([master_uuid, version])`、`index([confirmed_at, stream_seq])`

## 000013　market.coverage

[2026_12_30_000013_create_partner_coverage.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000013_create_partner_coverage.php)　依赖 admin.transfers。

### `partner_evidence`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`uuid(legal_ref)`、`string(kind, 24)`、`text(claims)`、`char(digest, 64)`、`dateTime(valid_until)`、`uuid(recorded_by)`、`dateTime(revoked_at, 6)·nullable()`、`dateTime(created_at, 6)`

独立约束　`index([market_id, legal_ref, kind, valid_until], pc_partner_proof)`

### `partner_obligations`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`uuid(legal_ref)`、`uuid(recorded_by)`、`uuid(review_event)·nullable()`、`dateTime(review_at, 6)·nullable()`、`dateTime(created_at, 6)`

独立约束　`index([market_id, legal_ref, review_at], pc_partner_open)`

### `partner_capabilities`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(partner_kind, 24)`、`unsignedBigInteger(partner_id)`、`foreignId(area_id)·constrained(service_areas)·restrictOnDelete()`、`string(flow, 32)`、`string(scope_key, 100)`、`string(mode, 32)`、`json(limits)`、`uuid(evidence_ref)·unique()`、`uuid(agreement_ref)`、`string(status, 24)`、`dateTime(valid_from)`、`dateTime(valid_to)`、`unsignedInteger(reviewer_id)`、`timestamps(6)`

独立约束　`foreign(evidence_ref)·references(ref)·on(partner_evidence)·restrictOnDelete()`、`foreign(agreement_ref)·references(ref)·on(partner_evidence)·restrictOnDelete()`、`foreign(reviewer_id)·references(id)·on(admins)·restrictOnDelete()`、`unique([market_id, partner_kind, partner_id, area_id, flow, scope_key, mode], pc_coverage_key)`、`index([market_id, area_id, flow, status], pc_coverage_search)`

### `partner_decisions`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`uuid(partner_ref)`、`uuid(actor_ref)`、`string(action, 24)`、`uuid(evidence_ref)`、`text(reason)·nullable()`、`unsignedBigInteger(version)`、`dateTime(created_at, 6)`

独立约束　`unique([partner_ref, version])`、`unique([market_id, action, evidence_ref], pc_partner_action)`

## 000014　market.partners.cn

[2026_12_30_000014_create_merchant_partner_links.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000014_create_merchant_partner_links.php)　依赖 market.coverage。

### `merchant_partner_links`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(partner_code, 64)`、`uuid(legal_ref)`、`string(display_name, 200)`、`text(profile)`、`foreignId(merchant_shop_id)·constrained(merchant_shops)·restrictOnDelete()`、`uuid(application_ref)·unique()`、`uuid(agreement_ref)·nullable()`、`uuid(applicant_ref)`、`string(status, 24)·default(pending)`、`dateTime(approved_at, 6)·nullable()`、`dateTime(expires_at)·nullable()`、`unsignedBigInteger(row_version)·default(1)`、`timestamps(6)`

独立约束　`foreign(application_ref)·references(ref)·on(partner_evidence)·restrictOnDelete()`、`foreign(agreement_ref)·references(ref)·on(partner_evidence)·restrictOnDelete()`、`unique([market_id, partner_code])`、`unique([market_id, legal_ref])`、`unique([market_id, merchant_shop_id])`、`index([market_id, status, expires_at])`

## 000015　market.partners.intl

[2026_12_30_000015_create_regional_partners.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000015_create_regional_partners.php)　依赖 market.coverage。

### `regional_partners`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(partner_code, 64)`、`uuid(legal_ref)`、`string(display_name, 200)`、`text(profile)`、`foreignId(merchant_shop_id)·nullable()·constrained(merchant_shops)·restrictOnDelete()`、`uuid(application_ref)·unique()`、`uuid(agreement_ref)·nullable()`、`uuid(applicant_ref)`、`string(status, 24)·default(pending)`、`dateTime(approved_at, 6)·nullable()`、`dateTime(expires_at)·nullable()`、`unsignedBigInteger(row_version)·default(1)`、`timestamps(6)`

独立约束　`foreign(application_ref)·references(ref)·on(partner_evidence)·restrictOnDelete()`、`foreign(agreement_ref)·references(ref)·on(partner_evidence)·restrictOnDelete()`、`unique([market_id, partner_code])`、`unique([market_id, legal_ref])`、`unique([market_id, merchant_shop_id])`、`index([market_id, status, expires_at])`

## 000016　market.listings

[2026_12_30_000016_create_market_listings.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000016_create_market_listings.php)　依赖 market.coverage, catalog.local。

### `catalog_localizations`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(link_id)·constrained(local_catalog_links)·restrictOnDelete()`、`unsignedBigInteger(content_rev)`、`string(locale, 16)`、`string(title, 200)`、`json(body)`、`json(seo)`、`json(media)`、`string(status, 24)`、`unsignedInteger(reviewer_id)`、`uuid(review_ref)`、`char(digest, 64)`、`dateTime(created_at, 6)`

独立约束　`foreign(reviewer_id)·references(id)·on(admins)·restrictOnDelete()`、`unique([link_id, content_rev, locale], pc_translation_rev)`、`index([market_id, locale, status, link_id], pc_translation_lookup)`

### `market_supply_sources`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(link_id)·constrained(local_catalog_links)·restrictOnDelete()`、`foreignId(capability_id)·constrained(partner_capabilities)·restrictOnDelete()`、`uuid(sku_ref)`、`string(sku_kind, 24)`、`unsignedBigInteger(sku_id)`、`string(sku_code, 191)`、`string(seller_key, 80)`、`string(source_kind, 24)`、`string(source_key, 96)`、`string(source_code, 96)`、`uuid(evidence_ref)·unique()`、`unsignedInteger(checked_by)`、`string(status, 24)`、`dateTime(valid_until)`、`dateTime(created_at, 6)`

独立约束　`foreign(checked_by)·references(id)·on(admins)·restrictOnDelete()`、`index([market_id, link_id, capability_id, status], pc_supply_local)`、`index([sku_kind, sku_id, source_kind], pc_sku_warehouse)`

### `site_listings`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(channel_id)`、`unsignedInteger(product_id)`、`foreignId(link_id)·constrained(local_catalog_links)·restrictOnDelete()`、`uuid(review_ref)`、`string(flow, 32)`、`unsignedBigInteger(release_rev)·default(0)`、`string(status, 24)·default(draft)`、`dateTime(live_from, 6)·nullable()`、`dateTime(live_to, 6)·nullable()`、`unsignedInteger(reviewed_by)·nullable()`、`bigInteger(rank)·default(0)`、`uuid(created_by)`、`json(translation_refs)`、`unsignedBigInteger(row_version)·default(1)`、`timestamps(6)`

独立约束　`foreign(channel_id)·references(id)·on(channels)·restrictOnDelete()`、`index(product_id)`、`foreign(reviewed_by)·references(id)·on(admins)·restrictOnDelete()`、`unique([market_id, channel_id, product_id, flow], pc_listing_key)`、`index([market_id, flow, status, rank, id], pc_listing_search)`

### `market_offers`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(listing_id)·constrained(site_listings)·restrictOnDelete()`、`foreignId(capability_id)·constrained(partner_capabilities)·restrictOnDelete()`、`foreignId(source_id)·constrained(market_supply_sources)·restrictOnDelete()`、`string(sku_kind, 24)`、`unsignedBigInteger(sku_id)`、`string(seller_key, 80)`、`string(source_kind, 24)`、`string(source_key, 96)`、`string(price_source, 32)`、`string(service_mode, 32)`、`string(state, 24)`、`uuid(created_by)`、`timestamps(6)`

独立约束　`unique([listing_id, capability_id, sku_kind, sku_id, source_kind, source_key], pc_offer_scope)`、`index([market_id, state, listing_id])`

### `listing_decisions`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(listing_id)·constrained(site_listings)·restrictOnDelete()`、`string(action, 24)`、`uuid(actor_ref)`、`unsignedBigInteger(version)`、`unsignedBigInteger(release_rev)`、`string(reason, 200)`、`dateTime(effective_at, 6)`、`dateTime(created_at, 6)`

独立约束　`unique([listing_id, version])`

## 000017　market.prices

[2026_12_30_000017_create_offer_prices.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000017_create_offer_prices.php)　依赖 market.listings, market.partners.intl。

### `offer_price_reviews`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(offer_id)·constrained(market_offers)·restrictOnDelete()`、`foreignId(source_id)·constrained(market_supply_sources)·restrictOnDelete()`、`unsignedBigInteger(binding_version)`、`uuid(prepared_by)`、`json(payload)`、`char(digest, 64)`、`string(status, 20)`、`timestamps(6)`

独立约束　`index([market_id, offer_id, status, id], pc_price_queue)`

### `offer_prices`

`id()`、`uuid(ref)·unique()`、`foreignId(offer_id)·constrained(market_offers)·restrictOnDelete()`、`foreignId(review_id)·unique()·constrained(offer_price_reviews)·restrictOnDelete()`、`foreignId(source_id)·constrained(market_supply_sources)·restrictOnDelete()`、`unsignedBigInteger(binding_version)`、`unsignedBigInteger(version)`、`string(tier, 32)`、`string(kind, 20)`、`char(currency, 3)`、`unsignedTinyInteger(exponent)`、`unsignedBigInteger(amount_minor)·nullable()`、`unsignedBigInteger(deposit_minor)·nullable()`、`string(unit, 20)`、`string(tax_mode, 20)`、`unsignedInteger(tax_bps)·nullable()`、`json(terms)`、`uuid(terms_ref)`、`dateTime(valid_from, 6)`、`dateTime(valid_to, 6)·nullable()`、`unsignedInteger(approved_by)`、`string(state, 20)`、`timestamps(6)`

独立约束　`foreign(approved_by)·references(id)·on(admins)·restrictOnDelete()`、`unique([offer_id, tier, version], pc_price_rev)`、`index([offer_id, tier, state, valid_from, valid_to], pc_price_interval)`

## 000018　market.resources

[2026_12_30_000018_create_market_resource_pauses.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000018_create_market_resource_pauses.php)　依赖 market.listings。

### `market_resource_pauses`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(source_id)·constrained(market_supply_sources)·restrictOnDelete()`、`string(sku_kind, 48)`、`unsignedBigInteger(sku_id)`、`unsignedBigInteger(version)`、`string(reason, 200)`、`dateTime(until_at, 6)·nullable()`、`unsignedInteger(paused_by)`、`unsignedBigInteger(review_count)·nullable()`、`timestamps(6)`

独立约束　`foreign(paused_by)·references(id)·on(admins)·restrictOnDelete()`、`unique([market_id, sku_kind, sku_id, version], resource_stop_revision)`

## 000019　market.calendars

[2026_12_30_000019_create_market_calendars.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000019_create_market_calendars.php)　依赖 market.resources。

### `market_resource_links`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(source_id)·constrained(market_supply_sources)·restrictOnDelete()`、`foreignId(resource_id)·unique()·constrained(scene_resources)·restrictOnDelete()`、`string(kind, 20)`、`char(identity_hash, 64)·unique()`、`dateTime(created_at, 6)`

### `market_calendars`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(source_id)·constrained(market_supply_sources)·restrictOnDelete()`、`unsignedBigInteger(version)`、`uuid(approval_ref)·unique()`、`json(manifest)`、`char(digest, 64)`、`uuid(entered_by)`、`dateTime(valid_until, 6)`、`dateTime(created_at, 6)`

独立约束　`unique([market_id, source_id, version], market_calendar_revision)`

## 000020　catalog.aliases

[2026_12_30_000020_create_catalog_aliases.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000020_create_catalog_aliases.php)　依赖 market.listings。

### `catalog_url_aliases`

`id()`、`string(locale, 16)`、`string(path, 255)`、`foreignId(link_id)·constrained(local_catalog_links)·restrictOnDelete()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(kind, 20)`、`string(canonical_path, 255)·nullable()`、`string(status, 20)`、`unsignedBigInteger(revision)`、`uuid(approval_ref)`、`char(digest, 64)`、`dateTime(valid_until)`、`dateTime(updated_at, 6)`

独立约束　`unique([locale, path])`、`index([link_id, locale, status])`

## 000021　pc.identity

[2026_12_30_000021_create_pc_identity.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000021_create_pc_identity.php)　依赖 本区基础库和运行身份。

### `pc_customer_links`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`string(consent_rev, 80)·nullable()`、`timestamps(6)`

独立约束　`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`、`unique([market_id, customer_id])`

### `pc_identity_challenges`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(customer_id)·nullable()`、`string(purpose, 24)`、`char(target_hash, 64)`、`char(scope_hash, 64)`、`char(proof_hash, 64)·unique()`、`char(binding_hash, 64)`、`text(delivery)·nullable()`、`dateTime(expires_at)`、`dateTime(consumed_at)·nullable()`、`dateTime(created_at)`

独立约束　`index([market_id, purpose, target_hash, expires_at], pc_identity_target)`

## 000022　pc.assets

[2026_12_30_000022_create_pc_assets.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000022_create_pc_assets.php)　依赖 pc.identity。

### `pc_asset_scopes`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`string(kind, 32)`、`unsignedBigInteger(record_id)`、`foreignId(area_id)·nullable()·constrained(service_areas)·restrictOnDelete()`、`dateTime(updated_at, 6)`

独立约束　`unique([market_id, customer_id, kind, record_id], pc_owner_asset)`、`index([customer_id, kind, record_id])`

## 000023　pc.inquiries

[2026_12_30_000023_create_pc_inquiries.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000023_create_pc_inquiries.php)　依赖 pc.identity。

### `pc_inquiries`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(area_id)·nullable()·constrained(service_areas)·restrictOnDelete()`、`string(kind, 24)`、`string(flow, 32)·nullable()`、`string(origin_key, 48)`、`string(source, 120)`、`string(locale, 16)`、`boolean(spam)·default(0)`、`dateTime(received_at, 6)`、`unsignedInteger(dup_count)·default(0)`、`dateTime(last_merged_at, 6)·nullable()`、`unsignedInteger(customer_id)·nullable()`、`char(guest_proof_hash, 64)·nullable()`、`dateTime(guest_expires_at, 6)·nullable()`、`string(submission_id, 128)·nullable()`、`char(fingerprint, 64)`、`text(contact)`、`longText(facts)`、`string(consent_rev, 80)`、`string(catalog_rev, 80)·nullable()`、`string(knowledge_rev, 80)·nullable()`、`string(stage, 32)·nullable()`、`string(status, 32)`、`unsignedInteger(assignee_id)·nullable()`、`dateTime(first_followed_at, 6)·nullable()`、`dateTime(first_quoted_at, 6)·nullable()`、`dateTime(deleted_at, 6)·nullable()`、`unsignedBigInteger(version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([origin_key, submission_id], pc_submission)`、`index([market_id, status, created_at, id], pc_inq_desk)`、`index([customer_id, market_id, created_at], pc_inq_owned)`、`index([market_id, fingerprint, received_at], pc_inq_dup)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`、`foreign(assignee_id)·references(id)·on(admins)·restrictOnDelete()`

### `pc_inquiry_locks`

`id()`、`char(fingerprint, 64)`、`dateTime(created_at, 6)`

独立约束　`unique([fingerprint], pc_inq_mutex)`

### `pc_inquiry_notices`

`id()`、`foreignId(inquiry_id)·constrained(pc_inquiries)·restrictOnDelete()`、`uuid(event_id)·unique()`、`dateTime(created_at, 6)`

独立约束　`unique([inquiry_id], pc_inq_notice)`

## 000024　pc.proofs

[2026_12_30_000024_create_pc_proofs.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000024_create_pc_proofs.php)　依赖 pc.inquiries。

### `pc_private_attachments`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(owner_type, 32)`、`uuid(owner_ref)`、`char(subject_hash, 64)`、`string(purpose, 32)`、`string(object_key, 100)`、`char(digest, 64)`、`unsignedInteger(bytes)`、`string(media_type, 80)`、`string(scan_state, 24)`、`string(policy_rev, 80)`、`dateTime(expires_at, 6)`、`dateTime(revoked_at, 6)·nullable()`、`dateTime(sealed_at, 6)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([object_key], pc_proof_object)`、`index([market_id, owner_type, owner_ref, purpose], pc_proof_owner)`、`index([scan_state, expires_at], pc_proof_scan)`

## 000025　pc.followups

[2026_12_30_000025_create_pc_followups.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000025_create_pc_followups.php)　依赖 pc.inquiries, admin.transfers。

### `inquiry_followups`

`id()`、`foreignId(inquiry_id)·constrained(pc_inquiries)·restrictOnDelete()`、`unsignedBigInteger(seq)`、`unsignedInteger(actor_id)`、`uuid(actor_ref)`、`uuid(owner_ref)·nullable()`、`string(from_status, 24)`、`string(to_status, 24)`、`string(from_stage, 32)·nullable()`、`string(to_stage, 32)·nullable()`、`string(reason, 48)·nullable()`、`text(note)·nullable()`、`text(reply)·nullable()`、`dateTime(occurred_at, 6)`、`uuid(event_id)·unique()`

独立约束　`unique([inquiry_id, seq], pc_follow_seq)`、`index([actor_id, occurred_at], pc_follow_actor)`、`foreign(actor_id)·references(id)·on(admins)·restrictOnDelete()`

## 000026　pc.conversions

[2026_12_30_000026_create_pc_conversions.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000026_create_pc_conversions.php)　依赖 pc.inquiries。

### `inquiry_claims`

`id()`、`uuid(ref)·unique()`、`foreignId(inquiry_id)·constrained(pc_inquiries)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`foreignId(area_id)·constrained(service_areas)·restrictOnDelete()`、`char(proof_hash, 64)`、`string(consent_rev, 80)`、`unsignedBigInteger(prior_version)`、`longText(snapshot)`、`dateTime(recorded_at, 6)`

独立约束　`unique([inquiry_id], claim_source)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`

### `inquiry_links`

`id()`、`uuid(ref)·unique()`、`foreignId(inquiry_id)·constrained(pc_inquiries)·restrictOnDelete()`、`string(target_kind, 40)`、`unsignedBigInteger(target_id)`、`uuid(target_ref)`、`string(linked_by, 96)`、`string(consent_rev, 80)`、`dateTime(linked_at, 6)`、`char(intent_hash, 64)`

独立约束　`unique([inquiry_id, target_kind], claim_target)`、`unique([target_kind, target_id], destination_link)`

### `pc_scene_scopes`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(area_id)·constrained(service_areas)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`foreignId(request_id)·constrained(scene_requests)·restrictOnDelete()`、`string(flow, 32)`、`uuid(revision_ref)`、`uuid(scene_ref)`、`string(origin, 32)`、`string(consent_rev, 80)`、`char(intent_hash, 64)`、`dateTime(created_at, 6)`

独立约束　`unique([request_id], pc_request)`、`index([market_id, customer_id, id], pc_scene_owned)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`

## 000027　pc.cooperation

[2026_12_30_000027_create_pc_cooperation.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000027_create_pc_cooperation.php)　依赖 pc.conversions, market.coverage。

### `pc_cooperation_intakes`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(area_id)·constrained(service_areas)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`unsignedBigInteger(legacy_id)·nullable()`、`string(kind, 40)`、`uuid(contact_ref)·unique()`、`char(fingerprint, 64)`、`longText(snapshot)`、`string(status, 32)`、`uuid(legal_ref)·nullable()`、`uuid(evidence_ref)·nullable()`、`string(reason, 120)·nullable()`、`uuid(reviewer_ref)·nullable()`、`dateTime(reviewed_at, 6)·nullable()`、`unsignedBigInteger(version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([legacy_id], pc_coop_legacy)`、`unique([evidence_ref], pc_coop_proof)`、`index([market_id, fingerprint, status], pc_coop_active)`、`index([market_id, status, id], pc_coop_contact)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`

## 000028　pc.advisor

[2026_12_30_000028_create_pc_advisor.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000028_create_pc_advisor.php)　依赖 pc.identity。

### `advisor_sessions`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(area_id)·nullable()·constrained(service_areas)·restrictOnDelete()`、`unsignedInteger(customer_id)·nullable()`、`char(subject_hash, 64)`、`string(locale, 16)`、`string(flow, 32)`、`longText(facts)`、`longText(history)`、`string(consent_rev, 80)·nullable()`、`unsignedBigInteger(knowledge_rev)·nullable()`、`unsignedBigInteger(version)·default(0)`、`dateTime(expires_at, 6)`、`dateTime(ended_at, 6)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`index([market_id, subject_hash, updated_at], adv_sub)`、`index([expires_at], adv_exp)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`

### `advisor_decisions`

`id()`、`foreignId(session_id)·constrained(advisor_sessions)·restrictOnDelete()`、`uuid(turn_ref)`、`unsignedBigInteger(session_version)`、`unsignedBigInteger(knowledge_rev)·nullable()`、`unsignedBigInteger(tool_policy_rev)·default(0)`、`json(evidence_refs)`、`string(decision, 40)`、`json(reason_codes)`、`uuid(request_id)`、`unsignedInteger(duration_ms)`、`dateTime(created_at, 6)`

独立约束　`unique([session_id, turn_ref], adv_turn)`、`unique([session_id, session_version], adv_seq)`、`index([request_id], adv_request)`

### `advisor_turn_keys`

`id()`、`char(scope_hash, 64)`、`uuid(turn_ref)`、`char(intent_hash, 64)`、`uuid(session_ref)·nullable()`、`unsignedBigInteger(version)·nullable()`、`dateTime(created_at, 6)`

独立约束　`unique([scope_hash, turn_ref], adv_once)`

## 000029　pc.advisor.events

[2026_12_30_000029_create_pc_advisor_events.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000029_create_pc_advisor_events.php)　依赖 pc.advisor。

### `advisor_interactions`

`id()`、`uuid(event_ref)·unique()`、`foreignId(session_id)·constrained(advisor_sessions)·restrictOnDelete()`、`string(event, 32)`、`string(entry, 32)`、`string(flow, 32)`、`uuid(card_ref)·nullable()`、`char(intent_hash, 64)`、`dateTime(occurred_at, 6)`、`dateTime(received_at, 6)`

独立约束　`index([session_id, event, occurred_at], advisor_event_time)`

## 000030　advisor.knowledge

[2026_12_30_000030_create_advisor_knowledge.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000030_create_advisor_knowledge.php)　依赖 pc.advisor, admin.transfers。

### `advisor_knowledge_releases`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(domain, 32)`、`unsignedBigInteger(version)`、`char(digest, 64)`、`longText(content)`、`string(index_ref, 96)`、`json(evidence)`、`dateTime(valid_from, 6)`、`dateTime(valid_to, 6)`、`string(status, 24)`、`unsignedInteger(author_id)`、`unsignedInteger(approved_by)·nullable()`、`dateTime(published_at, 6)·nullable()`、`dateTime(withdrawn_at, 6)·nullable()`、`string(withdrawal_reason, 160)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([market_id, domain, version], kb_release)`、`index([market_id, status, valid_from], kb_active)`、`foreign(author_id)·references(id)·on(admins)·restrictOnDelete()`、`foreign(approved_by)·references(id)·on(admins)·restrictOnDelete()`

### `advisor_knowledge_terms`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(release_id)·constrained(advisor_knowledge_releases)·restrictOnDelete()`、`uuid(item_ref)`、`char(term_hash, 64)`、`boolean(active)·default(0)`、`dateTime(indexed_at, 6)`

独立约束　`unique([release_id, item_ref, term_hash], kb_unique)`、`index([market_id, term_hash, active, release_id], kb_lookup)`

## 000031　advisor.tools

[2026_12_30_000031_create_advisor_tools.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000031_create_advisor_tools.php)　依赖 pc.advisor, admin.transfers。

### `advisor_tool_policies`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(role_key, 80)`、`string(tool, 32)`、`string(action, 32)`、`boolean(allowed)·default(0)`、`json(scope)`、`unsignedBigInteger(policy_version)`、`dateTime(expires_at, 6)`、`string(reason, 160)`、`uuid(author_ref)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([market_id, role_key, tool, action], advisor_rule)`

### `advisor_policy_history`

`id()`、`uuid(policy_ref)`、`unsignedBigInteger(policy_version)`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`json(scope)`、`boolean(allowed)`、`uuid(actor_ref)`、`string(reason, 160)`、`dateTime(occurred_at, 6)`

独立约束　`unique([policy_ref, policy_version], advisor_rule_hist)`

## 000032　advisor.receipts

[2026_12_30_000032_create_advisor_receipts.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000032_create_advisor_receipts.php)　依赖 pc.advisor, pc.inquiries。

### `advisor_receipts`

`id()`、`foreignId(session_id)·constrained(advisor_sessions)·restrictOnDelete()`、`unsignedBigInteger(session_version)`、`foreignId(inquiry_id)·constrained(pc_inquiries)·restrictOnDelete()`、`char(review_digest, 64)`、`string(catalog_rev, 80)·nullable()`、`unsignedBigInteger(knowledge_rev)·nullable()`、`dateTime(received_at, 6)`

独立约束　`unique([session_id, session_version], adv_inquiry_origin)`、`unique([inquiry_id], adv_once_inquiry)`

## 000033　pc.orders

[2026_12_30_000033_create_pc_orders.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000033_create_pc_orders.php)　依赖 pc.assets, market.listings。

### `pc_order_contexts`

`id()`、`uuid(ref)·unique()`、`unsignedInteger(order_id)`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(area_id)·nullable()·constrained(service_areas)·restrictOnDelete()`、`string(source, 40)`、`string(flow, 32)`、`unsignedInteger(channel_id)`、`unsignedInteger(customer_id)`、`char(submission_hash, 64)`、`char(preview_digest, 64)`、`unsignedBigInteger(policy_rev)`、`char(terms_hash, 64)`、`string(currency, 3)`、`unsignedInteger(exponent)`、`json(totals)`、`string(service_timezone, 64)`、`foreignId(source_quote_id)·nullable()·constrained(scene_quotes)·restrictOnDelete()`、`boolean(invoice_requested)·default(0)`、`dateTime(created_at, 6)`

独立约束　`foreign(order_id)·references(id)·on(orders)·restrictOnDelete()`、`foreign(channel_id)·references(id)·on(channels)·restrictOnDelete()`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`、`unique([order_id], pc_order_id)`、`unique([market_id, customer_id, submission_hash], pc_customer_submission)`、`unique([market_id, customer_id, preview_digest], pc_owner_preview)`、`index([market_id, flow, created_at, id], pc_order_date)`

### `pc_order_line_snapshots`

`id()`、`unsignedInteger(order_item_id)`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`foreignId(offer_id)·nullable()·constrained(market_offers)·restrictOnDelete()`、`string(source_line_key, 96)`、`json(sku_snapshot)`、`unsignedInteger(quantity)`、`string(unit, 32)`、`string(rate_rev, 96)`、`json(amounts)`、`json(schedule)·nullable()`、`json(terms)`、`char(digest, 64)`、`dateTime(created_at, 6)`

独立约束　`foreign(order_item_id)·references(id)·on(order_items)·restrictOnDelete()`、`unique([order_item_id], pc_order_item)`、`index([context_id, source_line_key], pc_order_line)`

## 000034　pc.cancellations

[2026_12_30_000034_create_pc_cancellations.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000034_create_pc_cancellations.php)　依赖 pc.orders。

### `pc_order_cancellations`

`id()`、`uuid(ref)·unique()`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`string(status, 24)`、`text(reason)`、`dateTime(created_at, 6)`、`dateTime(released_at, 6)·nullable()`

独立约束　`unique([context_id], pc_cancel_receipt)`、`index([status, id], pc_cancel_state)`

## 000035　pc.rentals

[2026_12_30_000035_create_pc_rentals.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000035_create_pc_rentals.php)　依赖 pc.orders, market.calendars。

### `pc_rental_allocations`

`id()`、`uuid(ref)·unique()`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`unsignedInteger(order_item_id)`、`foreignId(resource_id)·constrained(scene_resources)·restrictOnDelete()`、`unsignedBigInteger(resource_rev)`、`unsignedBigInteger(binding_id)·nullable()`、`unsignedBigInteger(merchant_order_id)·nullable()`、`string(kind, 24)`、`uuid(link_ref)`、`foreignId(source_id)·constrained(market_supply_sources)·restrictOnDelete()`、`dateTime(occupies_from, 6)`、`dateTime(occupies_until, 6)`、`dateTime(service_end, 6)`、`string(status, 20)`、`dateTime(shipped_at, 6)·nullable()`、`dateTime(returned_at, 6)·nullable()`、`dateTime(inspected_at, 6)·nullable()`、`string(inspection_result, 32)·nullable()`、`unsignedBigInteger(damage_minor)·default(0)`、`unsignedBigInteger(overdue_minor)·default(0)`、`dateTime(released_at, 6)·nullable()`、`dateTime(created_at, 6)`

独立约束　`foreign(order_item_id)·references(id)·on(order_items)·restrictOnDelete()`、`unique([context_id, resource_id], pc_rent_resource)`、`index([resource_id, status, occupies_from, occupies_until], pc_rent_calendar)`、`index([binding_id, status], pc_rent_binding)`、`index([merchant_order_id, resource_id], pc_rent_merchant)`

## 000036　pc.transfers

[2026_12_30_000036_create_pc_transfers.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000036_create_pc_transfers.php)　依赖 pc.cancellations。

### `pc_bank_intents`

`id()`、`uuid(ref)·unique()`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`string(method, 32)`、`char(account_digest, 64)`、`uuid(approval_ref)`、`unsignedBigInteger(amount_minor)`、`dateTime(expires_at, 6)`、`char(bank_digest, 64)·nullable()`、`uuid(notice_ref)·nullable()`、`unsignedBigInteger(notice_id)·nullable()`、`uuid(proof_ref)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([context_id], pc_bank_intent)`、`unique([bank_digest], pc_bank_reference)`、`unique([notice_id], pc_bank_notice)`、`unique([notice_ref], pc_bank_receipt)`

## 000037　pc.claims

[2026_12_30_000037_create_pc_claims.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000037_create_pc_claims.php)　依赖 pc.assets。

### `pc_after_sale_claims`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(order_id)`、`unsignedInteger(order_item_id)`、`unsignedBigInteger(after_sale_id)`、`unsignedInteger(quantity)`、`unsignedBigInteger(max_minor)`、`json(evidence_refs)`、`dateTime(created_at, 6)`

独立约束　`foreign(order_id)·references(id)·on(orders)·restrictOnDelete()`、`foreign(order_item_id)·references(id)·on(order_items)·restrictOnDelete()`、`unique([after_sale_id], pc_after_sale_fact)`、`index([market_id, order_id, order_item_id], pc_claim_line)`

## 000038　intl.orders

[2026_12_30_000038_create_intl_orders.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000038_create_intl_orders.php)　依赖 market.prices, pc.rentals, pc.cancellations。

### `market_payment_accounts`

`id()`、`uuid(account_ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(provider, 40)`、`char(merchant_digest, 64)`、`string(credentials_ref, 160)`、`json(currencies)`、`json(methods)`、`string(beneficiary, 160)`、`uuid(legal_ref)`、`uuid(approval_ref)`、`string(state, 24)`、`boolean(accept_new)·default(0)`、`boolean(accept_callbacks)·default(0)`、`dateTime(valid_until, 6)`、`unsignedBigInteger(version)·default(1)`、`unsignedInteger(recorded_by)`、`unsignedInteger(reviewed_by)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([provider, merchant_digest], pc_signatory)`、`index([market_id, state], pc_collection_market)`、`foreign(recorded_by)·references(id)·on(admins)·restrictOnDelete()`、`foreign(reviewed_by)·references(id)·on(admins)·restrictOnDelete()`

### `pc_market_contracts`

`id()`、`uuid(ref)·unique()`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`uuid(template_ref)`、`unsignedBigInteger(template_rev)`、`uuid(seller_ref)`、`uuid(payee_ref)`、`json(price_versions)`、`json(terms)`、`json(methods)`、`char(digest, 64)`、`dateTime(accepted_at, 6)`

独立约束　`unique([context_id], pc_contract_context)`、`index([market_id, seller_ref], pc_contract_owner)`

### `pc_market_holds`

`id()`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`unsignedInteger(order_item_id)`、`unsignedInteger(product_id)`、`unsignedInteger(inventory_source_id)`、`foreignId(partner_id)·constrained(regional_partners)·restrictOnDelete()`、`foreignId(capability_id)·constrained(partner_capabilities)·restrictOnDelete()`、`unsignedInteger(quantity)`、`string(status, 24)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`foreign(product_id)·references(id)·on(products)·restrictOnDelete()`、`foreign(order_item_id)·references(id)·on(order_items)·restrictOnDelete()`、`unique([order_item_id], pc_hold_line)`、`index([product_id, inventory_source_id, status], pc_hold_count)`

## 000039　intl.funds

[2026_12_30_000039_create_intl_funds.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000039_create_intl_funds.php)　依赖 intl.orders。

### `payment_attempts`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(account_id)·constrained(market_payment_accounts)·restrictOnDelete()`、`unsignedInteger(order_id)`、`string(operation, 24)`、`foreignId(original_id)·nullable()·constrained(payment_attempts)·restrictOnDelete()`、`char(attempt_key, 64)`、`string(merchant_order_no, 64)`、`string(method, 40)`、`unsignedBigInteger(amount_minor)`、`string(currency, 3)`、`unsignedInteger(exponent)`、`string(status, 32)`、`dateTime(expires_at, 6)·nullable()`、`string(provider_ref, 128)·nullable()`、`char(bank_digest, 64)·nullable()`、`unsignedInteger(reviewed_by)·nullable()`、`unsignedInteger(recorded_by)·nullable()`、`longText(proof)·nullable()`、`longText(review)·nullable()`、`unsignedBigInteger(version)·default(1)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([account_id, merchant_order_no], pay_order_no)`、`unique([order_id, operation, attempt_key], pay_op_key)`、`unique([account_id, bank_digest], pay_bank_digest)`、`index([order_id, status], pay_open)`、`index([account_id, provider_ref], pay_external)`、`index([market_id, status, id], pay_market)`、`foreign(order_id)·references(id)·on(orders)·restrictOnDelete()`、`foreign(recorded_by)·references(id)·on(admins)·restrictOnDelete()`、`foreign(reviewed_by)·references(id)·on(admins)·restrictOnDelete()`

### `payment_event_receipts`

`id()`、`foreignId(account_id)·constrained(market_payment_accounts)·restrictOnDelete()`、`char(event_key, 64)`、`char(payload_digest, 64)`、`foreignId(attempt_id)·nullable()·constrained(payment_attempts)·restrictOnDelete()`、`string(provider_tx, 128)·nullable()`、`dateTime(verified_at, 6)`、`dateTime(received_at, 6)`、`string(status, 32)`、`string(result_code, 48)·nullable()`、`string(event_type, 40)`

独立约束　`unique([account_id, event_key], pay_notification)`、`index([attempt_id, event_type], pay_event_attempt)`

### `regional_money_entries`

`id()`、`uuid(ref)·unique()`、`unsignedInteger(order_id)`、`foreignId(attempt_id)·constrained(payment_attempts)·restrictOnDelete()`、`foreignId(account_id)·constrained(market_payment_accounts)·restrictOnDelete()`、`char(external_fact_key, 64)`、`foreignId(original_entry_id)·nullable()·constrained(regional_money_entries)·restrictOnDelete()`、`string(kind, 32)`、`bigInteger(signed_minor)`、`string(currency, 3)`、`unsignedInteger(exponent)`、`dateTime(occurred_at, 6)`、`foreignId(source_receipt_id)·nullable()·constrained(payment_event_receipts)·restrictOnDelete()`、`unsignedInteger(reviewer_id)·nullable()`、`dateTime(created_at, 6)`

独立约束　`foreign(order_id)·references(id)·on(orders)·restrictOnDelete()`、`foreign(reviewer_id)·references(id)·on(admins)·restrictOnDelete()`、`unique([account_id, external_fact_key, kind], pay_fact)`、`index([order_id, currency, occurred_at], pay_journal)`、`index([original_entry_id, kind], pay_original)`

### `reconciliation_cases`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`char(case_key, 64)`、`unsignedInteger(order_id)·nullable()`、`foreignId(attempt_id)·nullable()·constrained(payment_attempts)·restrictOnDelete()`、`string(reason, 64)`、`json(expected)`、`json(observed)`、`unsignedInteger(owner_id)·nullable()`、`string(status, 24)`、`longText(resolution)·nullable()`、`dateTime(closed_at, 6)·nullable()`、`unsignedBigInteger(version)·default(1)`、`dateTime(created_at, 6)`

独立约束　`unique([market_id, case_key], pay_case_key)`、`index([market_id, status, created_at], pay_cases)`、`foreign(order_id)·references(id)·on(orders)·restrictOnDelete()`、`foreign(owner_id)·references(id)·on(admins)·restrictOnDelete()`

### `pc_finance_reviews`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`uuid(target_ref)`、`string(action, 48)`、`unsignedInteger(actor_id)`、`uuid(evidence_ref)`、`text(reason)`、`dateTime(created_at, 6)`

独立约束　`foreign(actor_id)·references(id)·on(admins)·restrictOnDelete()`、`index([market_id, target_ref, id], pay_decisions)`

## 000040　intl.gateway

[2026_12_30_000040_create_intl_gateway.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000040_create_intl_gateway.php)　依赖 intl.funds。

### `pc_gateway_dispatches`

`id()`、`foreignId(attempt_id)·constrained(payment_attempts)·restrictOnDelete()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(operation, 16)`、`string(status, 24)`、`json(payload)`、`char(digest, 64)`、`dateTime(next_at, 6)`、`uuid(lease_ref)·nullable()`、`dateTime(lease_until, 6)·nullable()`、`unsignedInteger(tries)·default(0)`、`string(last_error, 48)·nullable()`、`dateTime(updated_at, 6)`、`dateTime(created_at, 6)`

独立约束　`unique([attempt_id], pay_dispatch_once)`、`index([status, next_at], pay_dispatch_poll)`

## 000041　intl.refunds

[2026_12_30_000041_create_intl_refunds.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000041_create_intl_refunds.php)　依赖 intl.funds, pc.claims。

### `pc_refund_allocations`

`id()`、`foreignId(attempt_id)·constrained(payment_attempts)·restrictOnDelete()`、`foreignId(source_id)·constrained(regional_money_entries)·restrictOnDelete()`、`unsignedInteger(order_item_id)`、`unsignedBigInteger(after_sale_id)·nullable()`、`unsignedInteger(quantity)`、`unsignedBigInteger(amount_minor)`、`string(kind, 24)`、`string(status, 24)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`foreign(order_item_id)·references(id)·on(order_items)·restrictOnDelete()`、`unique([attempt_id, order_item_id], pc_refund_line)`、`index([after_sale_id, status], pc_refund_claim)`、`index([source_id, order_item_id, status], pc_refund_room)`

### `pc_statement_rows`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(account_id)·constrained(market_payment_accounts)·restrictOnDelete()`、`char(row_digest, 64)`、`uuid(batch_ref)`、`string(provider_tx, 128)`、`string(kind, 32)`、`bigInteger(signed_minor)`、`string(currency, 3)`、`unsignedInteger(exponent)`、`dateTime(occurred_at, 6)`、`foreignId(entry_id)·nullable()·constrained(regional_money_entries)·restrictOnDelete()`、`string(status, 24)`、`dateTime(created_at, 6)`

独立约束　`unique([account_id, row_digest], pc_stmt_line)`、`index([market_id, batch_ref], pc_stmt_batch)`、`index([entry_id], pc_stmt_entry)`

### `pc_statement_batches`

`id()`、`uuid(ref)·unique()`、`foreignId(account_id)·constrained(market_payment_accounts)·restrictOnDelete()`、`char(digest, 64)`、`unsignedInteger(matched)`、`unsignedInteger(differences)`、`dateTime(from_at, 6)`、`dateTime(until_at, 6)`、`dateTime(created_at, 6)`

## 000042　intl.delivery

[2026_12_30_000042_create_intl_delivery.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000042_create_intl_delivery.php)　依赖 intl.refunds, pc.rentals。

### `market_fulfillments`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`foreignId(partner_id)·constrained(regional_partners)·restrictOnDelete()`、`foreignId(capability_id)·constrained(partner_capabilities)·restrictOnDelete()`、`json(schedule)`、`string(status, 24)`、`unsignedBigInteger(version)·default(1)`、`string(carrier, 120)·nullable()`、`text(tracking)·nullable()`、`uuid(handover_ref)·nullable()`、`uuid(receipt_ref)·nullable()`、`unsignedInteger(assigned_by)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`foreign(assigned_by)·references(id)·on(admins)·restrictOnDelete()`、`unique([context_id], pc_fulfillment_ctx)`、`unique([market_id, receipt_ref], pc_fulfillment_receipt)`、`unique([market_id, handover_ref], pc_fulfillment_handover)`、`index([market_id, status, id], pc_fulfillment_status)`

### `market_delivery_units`

`id()`、`uuid(ref)·unique()`、`foreignId(fulfillment_id)·constrained(market_fulfillments)·restrictOnDelete()`、`foreignId(hold_id)·constrained(pc_market_holds)·restrictOnDelete()`、`foreignId(rental_id)·nullable()·constrained(pc_rental_allocations)·restrictOnDelete()`、`uuid(resource_ref)`、`char(serial_hash, 64)`、`char(active_hash, 64)·nullable()`、`text(serial)`、`string(status, 24)`、`dateTime(shipped_at, 6)·nullable()`、`dateTime(returned_at, 6)·nullable()`、`dateTime(inspected_at, 6)·nullable()`、`string(inspection, 32)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([active_hash], pc_delivery_body)`、`unique([rental_id], pc_delivery_rental)`、`unique([fulfillment_id, resource_ref], pc_delivery_resource)`、`index([fulfillment_id, status], pc_delivery_unit)`

### `market_delivery_actions`

`id()`、`foreignId(fulfillment_id)·constrained(market_fulfillments)·restrictOnDelete()`、`unsignedBigInteger(revision)`、`string(action, 32)`、`uuid(evidence_ref)`、`unsignedInteger(actor_id)`、`longText(details)`、`dateTime(created_at, 6)`

独立约束　`foreign(actor_id)·references(id)·on(admins)·restrictOnDelete()`、`unique([fulfillment_id, revision], pc_delivery_change)`、`unique([action, evidence_ref], pc_delivery_proof)`

## 000043　intl.settlements

[2026_12_30_000043_create_intl_settlements.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000043_create_intl_settlements.php)　依赖 intl.delivery。

### `pc_partner_settlements`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(fulfillment_id)·constrained(market_fulfillments)·restrictOnDelete()`、`foreignId(partner_id)·constrained(regional_partners)·restrictOnDelete()`、`uuid(agreement_ref)`、`unsignedBigInteger(revision)`、`unsignedBigInteger(version)·default(1)`、`string(currency, 3)`、`unsignedInteger(exponent)`、`bigInteger(delta_minor)`、`unsignedBigInteger(expected_minor)`、`json(snapshot)`、`char(facts_digest, 64)`、`string(status, 32)`、`unsignedInteger(preparer_id)`、`unsignedInteger(reviewer_id)·nullable()`、`uuid(evidence_ref)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`foreign(preparer_id)·references(id)·on(admins)·restrictOnDelete()`、`foreign(reviewer_id)·references(id)·on(admins)·restrictOnDelete()`、`unique([fulfillment_id, revision], pc_partner_revision)`、`index([market_id, partner_id, status, id], pc_partner_market)`

### `pc_partner_settlement_items`

`id()`、`foreignId(settlement_id)·constrained(pc_partner_settlements)·restrictOnDelete()`、`foreignId(entry_id)·constrained(regional_money_entries)·restrictOnDelete()`、`string(kind, 32)`、`bigInteger(signed_minor)`、`bigInteger(basis_minor)`、`dateTime(created_at, 6)`

独立约束　`unique([settlement_id, entry_id], pc_partner_basis)`

### `pc_settlement_notices`

`id()`、`uuid(ref)·unique()`、`foreignId(settlement_id)·constrained(pc_partner_settlements)·restrictOnDelete()`、`uuid(recipient_ref)`、`string(status, 24)`、`char(digest, 64)`、`uuid(proof_ref)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([settlement_id], pc_partner_notice)`、`unique([proof_ref], pc_partner_acknowledge)`

## 000044　pc.quotes

[2026_12_30_000044_create_pc_quotes.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000044_create_pc_quotes.php)　依赖 pc.conversions, pc.proofs。

### `pc_proposal_scopes`

`id()`、`uuid(ref)·unique()`、`foreignId(scope_id)·constrained(pc_scene_scopes)·restrictOnDelete()`、`unsignedInteger(request_revision)`、`uuid(design_ref)`、`char(design_hash, 64)`、`foreignId(assessment_id)·constrained(scene_assessments)·restrictOnDelete()`、`foreignId(proposal_id)·nullable()·constrained(scene_proposals)·restrictOnDelete()`、`dateTime(created_at, 6)`

独立约束　`unique([assessment_id], pc_market_assessment)`、`unique([proposal_id], pc_market_proposal)`、`index([scope_id, request_revision], pc_proposal_revision)`

### `pc_quote_scopes`

`id()`、`uuid(ref)·unique()`、`foreignId(proposal_scope_id)·constrained(pc_proposal_scopes)·restrictOnDelete()`、`foreignId(quote_id)·constrained(scene_quotes)·restrictOnDelete()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`uuid(terms_ref)`、`char(policy_hash, 64)`、`json(prices)`、`uuid(acceptance_ref)·nullable()`、`dateTime(created_at, 6)`

独立约束　`unique([quote_id], pc_market_quote)`、`index([market_id, proposal_scope_id], pc_scope_quotes)`

### `pc_scene_supplements`

`id()`、`foreignId(scope_id)·constrained(pc_scene_scopes)·restrictOnDelete()`、`unsignedInteger(revision)`、`text(note)·nullable()`、`json(evidence)`、`dateTime(created_at, 6)`

独立约束　`unique([scope_id, revision], pc_scope_supplement)`

## 000045　pc.reservations

[2026_12_30_000045_create_pc_reservations.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000045_create_pc_reservations.php)　依赖 pc.quotes, pc.rentals。

### `pc_reservation_scopes`

`id()`、`foreignId(quote_scope_id)·constrained(pc_quote_scopes)·restrictOnDelete()`、`uuid(hold_group)·unique()`、`json(members)`、`char(manifest_hash, 64)`、`uuid(held_by)`、`dateTime(created_at, 6)`

独立约束　`index([quote_scope_id, id], pc_group_quote)`

### `pc_commercial_scopes`

`id()`、`uuid(ref)·unique()`、`foreignId(quote_scope_id)·constrained(pc_quote_scopes)·restrictOnDelete()`、`unsignedBigInteger(commercial_id)`、`uuid(evidence_ref)`、`char(proof_hash, 64)`、`uuid(created_by)`、`uuid(reviewed_by)·nullable()`、`dateTime(created_at, 6)`

独立约束　`unique([commercial_id], pc_commercial_original)`、`unique([evidence_ref], pc_commercial_proof)`

## 000046　pc.projects

[2026_12_30_000046_create_pc_projects.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000046_create_pc_projects.php)　依赖 pc.reservations。

### `project_market_terms`

`id()`、`uuid(ref)·unique()`、`foreignId(project_id)·constrained(scene_projects)·restrictOnDelete()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(area_id)·constrained(service_areas)·restrictOnDelete()`、`string(locale, 16)`、`foreignId(quote_id)·constrained(scene_quotes)·restrictOnDelete()`、`char(terms_hash, 64)`、`unsignedBigInteger(policy_rev)`、`string(currency, 3)`、`unsignedInteger(exponent)`、`json(snapshot)`、`dateTime(created_at, 6)`

独立约束　`unique([project_id], pc_one_project)`、`unique([quote_id], pc_one_conversion)`、`index([market_id, area_id, created_at], pc_project_area)`

## 000047　pc.skills

[2026_12_30_000047_create_pc_skills.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000047_create_pc_skills.php)　依赖 pc.assets, catalog.assets, market.calendars。

### `skill_market_grants`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(skill_version_id)`、`string(model_key, 96)`、`string(delivery_channel, 24)`、`json(license_scope)`、`char(asset_digest, 64)`、`uuid(evidence_ref)`、`dateTime(valid_from, 6)`、`dateTime(valid_to, 6)`、`string(state, 24)`、`unsignedInteger(reviewer_id)`、`unsignedBigInteger(version)·default(1)`、`dateTime(created_at, 6)`

独立约束　`unique([market_id, skill_version_id, model_key, delivery_channel, valid_from], pc_market_license)`、`unique([evidence_ref], pc_market_evidence)`、`index([market_id, state, valid_to], pc_market_expiry)`、`foreign(skill_version_id)·references(id)·on(skill_versions)·restrictOnDelete()`、`foreign(reviewer_id)·references(id)·on(admins)·restrictOnDelete()`

### `pc_device_claims`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`unsignedInteger(device_id)`、`unsignedInteger(binding_id)`、`char(hardware_hash, 64)`、`char(owner_hash, 64)`、`uuid(evidence_ref)`、`char(proof_hash, 64)`、`uuid(model_ref)`、`string(model_key, 96)`、`string(firmware, 96)`、`dateTime(valid_from, 6)`、`dateTime(valid_to, 6)`、`string(status, 24)`、`unsignedBigInteger(version)·default(1)`、`unsignedInteger(reviewer_id)`、`dateTime(created_at, 6)`

独立约束　`unique([device_id], pc_claim_device)`、`unique([binding_id], pc_claim_binding)`、`unique([hardware_hash], pc_claim_hardware)`、`unique([evidence_ref], pc_claim_proof)`、`index([market_id, customer_id], pc_claim_person)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`、`foreign(device_id)·references(id)·on(devices)·restrictOnDelete()`、`foreign(binding_id)·references(id)·on(device_binding)·restrictOnDelete()`、`foreign(reviewer_id)·references(id)·on(admins)·restrictOnDelete()`

### `pc_skill_decisions`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(kind, 24)`、`uuid(target_ref)`、`uuid(evidence_ref)`、`string(action, 32)`、`string(status, 32)`、`uuid(actor)`、`char(proof_hash, 64)`、`dateTime(created_at, 6)`

独立约束　`index([market_id, target_ref, id], pc_skill_log)`

## 000048　pc.packages

[2026_12_30_000048_create_pc_packages.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000048_create_pc_packages.php)　依赖 pc.skills, pc.orders, pc.proofs。

### `pc_skill_purchases`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(context_id)·constrained(pc_order_contexts)·restrictOnDelete()`、`unsignedInteger(order_item_id)`、`unsignedInteger(entitlement_id)`、`foreignId(claim_id)·constrained(pc_device_claims)·restrictOnDelete()`、`foreignId(grant_id)·constrained(skill_market_grants)·restrictOnDelete()`、`char(proof_hash, 64)`、`dateTime(created_at, 6)`

独立约束　`unique([order_item_id], pc_skill_purchase_line)`、`unique([entitlement_id], pc_skill_purchase_entitlement)`、`foreign(entitlement_id)·references(id)·on(skill_entitlements)·restrictOnDelete()`

### `pc_skill_acknowledgments`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`unsignedInteger(entitlement_id)`、`foreignId(claim_id)·constrained(pc_device_claims)·restrictOnDelete()`、`foreignId(grant_id)·constrained(skill_market_grants)·restrictOnDelete()`、`unsignedBigInteger(original_id)`、`char(digest, 64)`、`dateTime(expires_at, 6)`、`dateTime(created_at, 6)`

独立约束　`unique([original_id], pc_skill_original_ack)`、`foreign(entitlement_id)·references(id)·on(skill_entitlements)·restrictOnDelete()`

### `pc_skill_deliveries`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(entitlement_id)`、`foreignId(acknowledgment_id)·constrained(pc_skill_acknowledgments)·restrictOnDelete()`、`uuid(download_ref)·unique()`、`uuid(asset_ref)`、`char(digest, 64)`、`char(scope_hash, 64)`、`string(status, 24)`、`dateTime(expires_at, 6)`、`dateTime(served_at, 6)·nullable()`、`dateTime(created_at, 6)`

独立约束　`unique([acknowledgment_id], pc_skill_ack_use)`、`index([market_id, entitlement_id, id], pc_skill_delivery_history)`、`foreign(entitlement_id)·references(id)·on(skill_entitlements)·restrictOnDelete()`

### `pc_installation_reports`

`id()`、`uuid(ref)·unique()`、`foreignId(delivery_id)·constrained(pc_skill_deliveries)·restrictOnDelete()`、`string(result, 24)`、`json(evidence)`、`dateTime(created_at, 6)`

独立约束　`unique([delivery_id], pc_report_delivery)`

## 000049　pc.skill_safety

[2026_12_30_000049_create_pc_skill_safety.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000049_create_pc_skill_safety.php)　依赖 pc.packages。

### `pc_device_disputes`

`id()`、`uuid(ref)·unique()`、`char(hardware_hash, 64)`、`char(evidence_hash, 64)`、`string(status, 24)`、`dateTime(created_at, 6)`

独立约束　`unique([hardware_hash], pc_hold_hardware)`

### `pc_skill_suspensions`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedInteger(entitlement_id)`、`string(reason, 36)`、`unsignedInteger(order_item_id)`、`dateTime(created_at, 6)`

独立约束　`unique([market_id, entitlement_id], pc_stop_license)`、`foreign(entitlement_id)·references(id)·on(skill_entitlements)·restrictOnDelete()`

## 000050　pc.services

[2026_12_30_000050_create_pc_services.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000050_create_pc_services.php)　依赖 pc.projects, pc.skill_safety。

### `pc_service_tickets`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(area_id)·constrained(service_areas)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`foreignId(project_id)·nullable()·constrained(scene_projects)·restrictOnDelete()`、`foreignId(scene_ticket_id)·nullable()·constrained(scene_service_tickets)·restrictOnDelete()`、`foreignId(claim_id)·nullable()·constrained(pc_device_claims)·restrictOnDelete()`、`uuid(subject_ref)`、`string(purpose, 32)`、`text(description)`、`dateTime(requested_time, 6)·nullable()`、`json(evidence)`、`string(status, 24)`、`unsignedBigInteger(version)·default(1)`、`text(resolution)·nullable()`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([scene_ticket_id], service_scene_origin)`、`index([market_id, customer_id, id], service_customer)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`

### `pc_service_staff`

`id()`、`uuid(staff_ref)·unique()`、`dateTime(created_at, 6)`

### `service_assignments`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(project_id)·nullable()·constrained(scene_projects)·restrictOnDelete()`、`foreignId(task_id)·nullable()·constrained(scene_project_tasks)·restrictOnDelete()`、`foreignId(ticket_id)·nullable()·constrained(pc_service_tickets)·restrictOnDelete()`、`foreignId(capability_id)·constrained(partner_capabilities)·restrictOnDelete()`、`uuid(assignee_ref)`、`dateTime(starts_at, 6)`、`dateTime(ends_at, 6)`、`string(timezone, 64)`、`string(status, 24)`、`unsignedBigInteger(revision)`、`char(active_key, 64)·nullable()`、`json(plan)`、`json(evidence)·nullable()`、`uuid(created_by)`、`dateTime(created_at, 6)`、`dateTime(updated_at, 6)`

独立约束　`unique([task_id, revision], assignment_task_revision)`、`unique([ticket_id, revision], assignment_ticket_revision)`、`unique([active_key], assignment_active)`、`index([capability_id, status, starts_at], dispatch_capacity)`、`index([assignee_ref, status, starts_at], dispatch_staff)`

## 000051　pc.project_actions

[2026_12_30_000051_create_pc_project_actions.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000051_create_pc_project_actions.php)　依赖 pc.services, pc.proofs。

### `pc_project_proofs`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(project_id)·constrained(scene_projects)·restrictOnDelete()`、`foreignId(upload_id)·constrained(pc_private_attachments)·restrictOnDelete()`、`foreignId(attachment_id)·constrained(scene_attachments)·restrictOnDelete()`、`string(purpose, 24)`、`char(digest, 64)`、`dateTime(created_at, 6)`

独立约束　`unique([upload_id], project_proof_object)`、`unique([attachment_id], project_proof_attachment)`

### `pc_project_actions`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(project_id)·constrained(scene_projects)·restrictOnDelete()`、`unsignedInteger(customer_id)`、`string(kind, 24)`、`unsignedBigInteger(source_id)·nullable()`、`unsignedBigInteger(base_version)`、`json(evidence)`、`dateTime(created_at, 6)`

独立约束　`unique([project_id, base_version], project_action_version)`、`foreign(customer_id)·references(id)·on(customers)·restrictOnDelete()`

### `pc_project_reviews`

`id()`、`uuid(ref)·unique()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`foreignId(project_id)·constrained(scene_projects)·restrictOnDelete()`、`unsignedBigInteger(version)`、`string(kind, 32)`、`uuid(subject)`、`uuid(evidence_ref)·nullable()`、`char(evidence_hash, 64)·nullable()`、`unsignedBigInteger(record_id)·nullable()`、`json(decision)`、`dateTime(created_at, 6)`

独立约束　`unique([project_id, version], project_review_version)`、`unique([market_id, evidence_ref], project_proof_operation)`、`index([project_id, record_id], project_review_source)`

## 000052　region.metrics

[2026_12_30_000052_create_region_metrics.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000052_create_region_metrics.php)　依赖 pc.inquiries, pc.orders。

### `regional_metric_snapshots`

`id()`、`string(region, 8)`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`date(day)`、`string(timezone, 64)`、`string(currency_key, 8)`、`string(metric, 36)`、`unsignedBigInteger(definition_version)`、`unsignedBigInteger(revision)`、`bigInteger(value)·nullable()`、`dateTime(as_of, 6)`、`string(coverage, 24)`、`char(digest, 64)`

独立约束　`unique([region, market_id, day, timezone, currency_key, metric, definition_version, revision], metric_dimension_revision)`、`index([market_id, day, as_of], metric_day_watermark)`

### `regional_metric_refreshes`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`date(day)`、`unsignedBigInteger(definition_version)`、`char(definition_digest, 64)`、`dateTime(refreshed_at, 6)`

独立约束　`unique([market_id, day, definition_version], metric_latest)`

### `regional_metric_definitions`

`id()`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`unsignedBigInteger(definition_version)`、`char(digest, 64)`、`dateTime(created_at, 6)`

独立约束　`unique([market_id, definition_version], metric_definition)`

## 000053　hq.summary

[2026_12_30_000053_create_hq_summary.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000053_create_hq_summary.php)　依赖 region.metrics, admin.transfers。

### `hq_metric_receipts`

`id()`、`string(region, 8)`、`string(market, 32)`、`date(day)`、`unsignedBigInteger(definition_version)`、`json(payload)`、`char(digest, 64)`、`dateTime(checked_at, 6)`、`dateTime(offline_at, 6)·nullable()`

独立约束　`unique([region, market, day, definition_version], hq_metric_book)`、`index([day, checked_at], hq_metric_date)`

## 000054　pc.migration

[2026_12_30_000054_create_pc_migration.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000054_create_pc_migration.php)　依赖 pc.followups。

### `migration_batches`

`id()`、`uuid(ref)·unique()`、`string(source, 32)`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(partition_key, 80)`、`string(start_mark, 160)`、`string(end_mark, 160)`、`char(manifest_digest, 64)`、`json(totals)`、`string(state, 24)`、`unsignedInteger(checked_by)·nullable()`、`dateTime(checked_at, 6)·nullable()`、`unsignedBigInteger(writer_epoch)`、`dateTime(created_at, 6)`

独立约束　`unique([source, partition_key, start_mark, end_mark], migration_window)`、`index([market_id, state], migration_market_state)`、`foreign(checked_by)·references(id)·on(admins)·restrictOnDelete()`

### `legacy_import_map`

`id()`、`string(source, 32)`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(partition_key, 80)`、`char(source_ref_hash, 64)`、`string(source_rev, 96)`、`string(kind, 24)`、`uuid(target_ref)·nullable()`、`uuid(batch_ref)`、`char(source_digest, 64)`、`boolean(tombstone)`、`string(writer, 32)`、`dateTime(applied_at, 6)`

独立约束　`unique([source, kind, source_ref_hash], legacy_source_key)`、`index([batch_ref, tombstone], legacy_batch_tombstone)`、`index([market_id, target_ref], legacy_target)`

### `legacy_followup_entries`

`id()`、`foreignId(inquiry_id)·constrained(pc_inquiries)·restrictOnDelete()`、`unsignedBigInteger(seq)`、`string(kind, 12)`、`string(prior, 32)`、`string(status, 32)`、`string(reason, 32)·nullable()`、`dateTime(occurred_at, 6)`、`char(digest, 64)`

独立约束　`unique([inquiry_id, seq], legacy_history_seq)`

### `legacy_source_partitions`

`id()`、`string(source, 32)`、`foreignId(market_id)·constrained(business_markets)·restrictOnDelete()`、`string(partition_key, 80)`、`unsignedBigInteger(writer_epoch)`、`string(writer, 24)`、`string(watermark, 160)`、`uuid(batch_ref)·nullable()`、`dateTime(updated_at, 6)`

独立约束　`unique([source, partition_key], legacy_partition)`

## 000055　pc.writer

[2026_12_30_000055_create_pc_writer.php](../../my-bagisto-store/packages/Webkul/Shop/src/Database/RegionalMigrations/2026_12_30_000055_create_pc_writer.php)　依赖 pc.migration。

### `legacy_writer_transfers`

`id()`、`uuid(ref)·unique()`、`foreignId(partition_id)·constrained(legacy_source_partitions)·restrictOnDelete()`、`string(from_writer, 24)`、`string(writer, 24)`、`unsignedBigInteger(writer_epoch)`、`uuid(batch_ref)`、`uuid(approval_ref)`、`uuid(operator_ref)`、`uuid(reviewer_ref)`、`uuid(evidence_ref)`、`char(source_digest, 64)`、`char(approval_digest, 64)`、`char(gateway_digest, 64)·nullable()`、`unsignedBigInteger(delta_count)`、`char(delta_digest, 64)`、`dateTime(applied_at, 6)`

独立约束　`unique([partition_id, writer_epoch], transfer_version)`、`unique([approval_ref], transfer_approval)`

### `legacy_writer_changes`

`id()`、`foreignId(partition_id)·constrained(legacy_source_partitions)·restrictOnDelete()`、`unsignedBigInteger(writer_epoch)`、`unsignedBigInteger(seq)`、`uuid(inquiry_ref)`、`string(action, 16)`、`char(digest, 64)`、`dateTime(created_at, 6)`

独立约束　`unique([partition_id, seq], writer_delta)`、`index([partition_id, inquiry_ref], writer_inquiry)`
