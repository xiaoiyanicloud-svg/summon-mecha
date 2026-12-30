<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_skill_purchases', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->unsignedInteger('order_item_id');
            $t->unsignedInteger('entitlement_id');
            $t->foreignId('claim_id')->constrained('pc_device_claims')->restrictOnDelete();
            $t->foreignId('grant_id')->constrained('skill_market_grants')->restrictOnDelete();
            $t->char('proof_hash', 64);
            $t->dateTime('created_at', 6);
            $t->unique(['order_item_id'], 'pc_skill_purchase_line');
            $t->unique(['entitlement_id'], 'pc_skill_purchase_entitlement');
            $t->foreign('entitlement_id')->references('id')->on('skill_entitlements')->restrictOnDelete();
        });

        Schema::create('pc_skill_acknowledgments', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->unsignedInteger('entitlement_id');
            $t->foreignId('claim_id')->constrained('pc_device_claims')->restrictOnDelete();
            $t->foreignId('grant_id')->constrained('skill_market_grants')->restrictOnDelete();
            $t->unsignedBigInteger('original_id');
            $t->char('digest', 64);
            $t->dateTime('expires_at', 6);
            $t->dateTime('created_at', 6);
            $t->unique(['original_id'], 'pc_skill_original_ack');
            $t->foreign('entitlement_id')->references('id')->on('skill_entitlements')->restrictOnDelete();
        });

        Schema::create('pc_skill_deliveries', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('entitlement_id');
            $t->foreignId('acknowledgment_id')->constrained('pc_skill_acknowledgments')->restrictOnDelete();
            $t->uuid('download_ref')->unique();
            $t->uuid('asset_ref');
            $t->char('digest', 64);
            $t->char('scope_hash', 64);
            $t->string('status', 24);
            $t->dateTime('expires_at', 6);
            $t->dateTime('served_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->unique(['acknowledgment_id'], 'pc_skill_ack_use');
            $t->index(['market_id', 'entitlement_id', 'id'], 'pc_skill_delivery_history');
            $t->foreign('entitlement_id')->references('id')->on('skill_entitlements')->restrictOnDelete();
        });

        Schema::create('pc_installation_reports', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('delivery_id')->constrained('pc_skill_deliveries')->restrictOnDelete();
            $t->string('result', 24);
            $t->json('evidence');
            $t->dateTime('created_at', 6);
            $t->unique(['delivery_id'], 'pc_report_delivery');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
