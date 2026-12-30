<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_rental_allocations', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->unsignedInteger('order_item_id');
            $t->foreignId('resource_id')->constrained('scene_resources')->restrictOnDelete();
            $t->unsignedBigInteger('resource_rev');
            $t->unsignedBigInteger('binding_id')->nullable();
            $t->unsignedBigInteger('merchant_order_id')->nullable();
            $t->string('kind', 24);
            $t->uuid('link_ref');
            $t->foreignId('source_id')->constrained('market_supply_sources')->restrictOnDelete();
            $t->dateTime('occupies_from', 6);
            $t->dateTime('occupies_until', 6);
            $t->dateTime('service_end', 6);
            $t->string('status', 20);
            $t->dateTime('shipped_at', 6)->nullable();
            $t->dateTime('returned_at', 6)->nullable();
            $t->dateTime('inspected_at', 6)->nullable();
            $t->string('inspection_result', 32)->nullable();
            $t->unsignedBigInteger('damage_minor')->default(0);
            $t->unsignedBigInteger('overdue_minor')->default(0);
            $t->dateTime('released_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->foreign('order_item_id')->references('id')->on('order_items')->restrictOnDelete();
            $t->unique(['context_id', 'resource_id'], 'pc_rent_resource');
            $t->index(['resource_id', 'status', 'occupies_from', 'occupies_until'], 'pc_rent_calendar');
            $t->index(['binding_id', 'status'], 'pc_rent_binding');
            $t->index(['merchant_order_id', 'resource_id'], 'pc_rent_merchant');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
