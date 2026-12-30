<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_order_contexts', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->unsignedInteger('order_id');
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('area_id')->nullable()->constrained('service_areas')->restrictOnDelete();
            $t->string('source', 40);
            $t->string('flow', 32);
            $t->unsignedInteger('channel_id');
            $t->unsignedInteger('customer_id');
            $t->char('submission_hash', 64);
            $t->char('preview_digest', 64);
            $t->unsignedBigInteger('policy_rev');
            $t->char('terms_hash', 64);
            $t->string('currency', 3);
            $t->unsignedInteger('exponent');
            $t->json('totals');
            $t->string('service_timezone', 64);
            $t->foreignId('source_quote_id')->nullable()->constrained('scene_quotes')->restrictOnDelete();
            $t->boolean('invoice_requested')->default(0);
            $t->dateTime('created_at', 6);
            $t->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $t->foreign('channel_id')->references('id')->on('channels')->restrictOnDelete();
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
            $t->unique(['order_id'], 'pc_order_id');
            $t->unique(['market_id', 'customer_id', 'submission_hash'], 'pc_customer_submission');
            $t->unique(['market_id', 'customer_id', 'preview_digest'], 'pc_owner_preview');
            $t->index(['market_id', 'flow', 'created_at', 'id'], 'pc_order_date');
        });

        Schema::create('pc_order_line_snapshots', static function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('order_item_id');
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->foreignId('offer_id')->nullable()->constrained('market_offers')->restrictOnDelete();
            $t->string('source_line_key', 96);
            $t->json('sku_snapshot');
            $t->unsignedInteger('quantity');
            $t->string('unit', 32);
            $t->string('rate_rev', 96);
            $t->json('amounts');
            $t->json('schedule')->nullable();
            $t->json('terms');
            $t->char('digest', 64);
            $t->dateTime('created_at', 6);
            $t->foreign('order_item_id')->references('id')->on('order_items')->restrictOnDelete();
            $t->unique(['order_item_id'], 'pc_order_item');
            $t->index(['context_id', 'source_line_key'], 'pc_order_line');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
