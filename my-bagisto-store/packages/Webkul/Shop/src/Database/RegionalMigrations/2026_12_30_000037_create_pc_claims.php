<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_after_sale_claims', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('order_id');
            $t->unsignedInteger('order_item_id');
            $t->unsignedBigInteger('after_sale_id');
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('max_minor');
            $t->json('evidence_refs');
            $t->dateTime('created_at', 6);
            $t->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $t->foreign('order_item_id')->references('id')->on('order_items')->restrictOnDelete();
            $t->unique(['after_sale_id'], 'pc_after_sale_fact');
            $t->index(['market_id', 'order_id', 'order_item_id'], 'pc_claim_line');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
