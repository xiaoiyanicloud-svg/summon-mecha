<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_payment_accounts', static function (Blueprint $t) {
            $t->id();
            $t->uuid('account_ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('provider', 40);
            $t->char('merchant_digest', 64);
            $t->string('credentials_ref', 160);
            $t->json('currencies');
            $t->json('methods');
            $t->string('beneficiary', 160);
            $t->uuid('legal_ref');
            $t->uuid('approval_ref');
            $t->string('state', 24);
            $t->boolean('accept_new')->default(0);
            $t->boolean('accept_callbacks')->default(0);
            $t->dateTime('valid_until', 6);
            $t->unsignedBigInteger('version')->default(1);
            $t->unsignedInteger('recorded_by');
            $t->unsignedInteger('reviewed_by')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['provider', 'merchant_digest'], 'pc_signatory');
            $t->index(['market_id', 'state'], 'pc_collection_market');
            $t->foreign('recorded_by')->references('id')->on('admins')->restrictOnDelete();
            $t->foreign('reviewed_by')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('pc_market_contracts', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->uuid('template_ref');
            $t->unsignedBigInteger('template_rev');
            $t->uuid('seller_ref');
            $t->uuid('payee_ref');
            $t->json('price_versions');
            $t->json('terms');
            $t->json('methods');
            $t->char('digest', 64);
            $t->dateTime('accepted_at', 6);
            $t->unique(['context_id'], 'pc_contract_context');
            $t->index(['market_id', 'seller_ref'], 'pc_contract_owner');
        });

        Schema::create('pc_market_holds', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->unsignedInteger('order_item_id');
            $t->unsignedInteger('product_id');
            $t->unsignedInteger('inventory_source_id');
            $t->foreignId('partner_id')->constrained('regional_partners')->restrictOnDelete();
            $t->foreignId('capability_id')->constrained('partner_capabilities')->restrictOnDelete();
            $t->unsignedInteger('quantity');
            $t->string('status', 24);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
            $t->foreign('order_item_id')->references('id')->on('order_items')->restrictOnDelete();
            $t->unique(['order_item_id'], 'pc_hold_line');
            $t->index(['product_id', 'inventory_source_id', 'status'], 'pc_hold_count');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
