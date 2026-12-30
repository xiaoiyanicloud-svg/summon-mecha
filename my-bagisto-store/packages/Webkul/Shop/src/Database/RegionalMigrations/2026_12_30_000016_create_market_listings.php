<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Webkul\Shop\Services\Region\Deployment::require(app(\Webkul\Shop\Services\Region\RegionRuntime::class)->role === 'deploy');
        Schema::create('catalog_localizations', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('link_id')->constrained('local_catalog_links')->restrictOnDelete();
            $table->unsignedBigInteger('content_rev');
            $table->string('locale', 16);
            $table->string('title', 200);
            $table->json('body');
            $table->json('seo');
            $table->json('media');
            $table->string('status', 24);
            $table->unsignedInteger('reviewer_id');
            $table->foreign('reviewer_id')->references('id')->on('admins')->restrictOnDelete();
            $table->uuid('review_ref');
            $table->char('digest', 64);
            $table->dateTime('created_at', 6);
            $table->unique(['link_id', 'content_rev', 'locale'], 'pc_translation_rev');
            $table->index(['market_id', 'locale', 'status', 'link_id'], 'pc_translation_lookup');
        });

        Schema::create('market_supply_sources', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('link_id')->constrained('local_catalog_links')->restrictOnDelete();
            $table->foreignId('capability_id')->constrained('partner_capabilities')->restrictOnDelete();
            $table->uuid('sku_ref');
            $table->string('sku_kind', 24);
            $table->unsignedBigInteger('sku_id');
            $table->string('sku_code', 191);
            $table->string('seller_key', 80);
            $table->string('source_kind', 24);
            $table->string('source_key', 96);
            $table->string('source_code', 96);
            $table->uuid('evidence_ref')->unique();
            $table->unsignedInteger('checked_by');
            $table->foreign('checked_by')->references('id')->on('admins')->restrictOnDelete();
            $table->string('status', 24);
            $table->dateTime('valid_until');
            $table->dateTime('created_at', 6);
            $table->index(['market_id', 'link_id', 'capability_id', 'status'], 'pc_supply_local');
            $table->index(['sku_kind', 'sku_id', 'source_kind'], 'pc_sku_warehouse');
        });

        Schema::create('site_listings', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->unsignedInteger('channel_id');
            $table->foreign('channel_id')->references('id')->on('channels')->restrictOnDelete();
            $table->unsignedInteger('product_id');
            // 旧后台停用或移除商品时不能被新增业务拦截，读取及发布时重验本地关系。
            $table->index('product_id');
            $table->foreignId('link_id')->constrained('local_catalog_links')->restrictOnDelete();
            $table->uuid('review_ref');
            $table->string('flow', 32);
            $table->unsignedBigInteger('release_rev')->default(0);
            $table->string('status', 24)->default('draft');
            $table->dateTime('live_from', 6)->nullable();
            $table->dateTime('live_to', 6)->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->foreign('reviewed_by')->references('id')->on('admins')->restrictOnDelete();
            $table->bigInteger('rank')->default(0);
            $table->uuid('created_by');
            $table->json('translation_refs');
            $table->unsignedBigInteger('row_version')->default(1);
            $table->timestamps(6);
            $table->unique(['market_id', 'channel_id', 'product_id', 'flow'], 'pc_listing_key');
            $table->index(['market_id', 'flow', 'status', 'rank', 'id'], 'pc_listing_search');
        });

        Schema::create('market_offers', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('listing_id')->constrained('site_listings')->restrictOnDelete();
            $table->foreignId('capability_id')->constrained('partner_capabilities')->restrictOnDelete();
            $table->foreignId('source_id')->constrained('market_supply_sources')->restrictOnDelete();
            $table->string('sku_kind', 24);
            $table->unsignedBigInteger('sku_id');
            $table->string('seller_key', 80);
            $table->string('source_kind', 24);
            $table->string('source_key', 96);
            $table->string('price_source', 32);
            $table->string('service_mode', 32);
            $table->string('state', 24);
            $table->uuid('created_by');
            $table->timestamps(6);
            $table->unique(['listing_id', 'capability_id', 'sku_kind', 'sku_id', 'source_kind', 'source_key'], 'pc_offer_scope');
            $table->index(['market_id', 'state', 'listing_id']);
        });

        Schema::create('listing_decisions', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('listing_id')->constrained('site_listings')->restrictOnDelete();
            $table->string('action', 24);
            $table->uuid('actor_ref');
            $table->unsignedBigInteger('version');
            $table->unsignedBigInteger('release_rev');
            $table->string('reason', 200);
            $table->dateTime('effective_at', 6);
            $table->dateTime('created_at', 6);
            $table->unique(['listing_id', 'version']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain releases, translations, sources and withdrawals.');
    }
};
