<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_fulfillments', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->foreignId('partner_id')->constrained('regional_partners')->restrictOnDelete();
            $t->foreignId('capability_id')->constrained('partner_capabilities')->restrictOnDelete();
            $t->json('schedule');
            $t->string('status', 24);
            $t->unsignedBigInteger('version')->default(1);
            $t->string('carrier', 120)->nullable();
            $t->text('tracking')->nullable();
            $t->uuid('handover_ref')->nullable();
            $t->uuid('receipt_ref')->nullable();
            $t->unsignedInteger('assigned_by');
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('assigned_by')->references('id')->on('admins')->restrictOnDelete();
            $t->unique(['context_id'], 'pc_fulfillment_ctx');
            $t->unique(['market_id', 'receipt_ref'], 'pc_fulfillment_receipt');
            $t->unique(['market_id', 'handover_ref'], 'pc_fulfillment_handover');
            $t->index(['market_id', 'status', 'id'], 'pc_fulfillment_status');
        });

        Schema::create('market_delivery_units', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('fulfillment_id')->constrained('market_fulfillments')->restrictOnDelete();
            $t->foreignId('hold_id')->constrained('pc_market_holds')->restrictOnDelete();
            $t->foreignId('rental_id')->nullable()->constrained('pc_rental_allocations')->restrictOnDelete();
            $t->uuid('resource_ref');
            $t->char('serial_hash', 64);
            $t->char('active_hash', 64)->nullable();
            $t->text('serial');
            $t->string('status', 24);
            $t->dateTime('shipped_at', 6)->nullable();
            $t->dateTime('returned_at', 6)->nullable();
            $t->dateTime('inspected_at', 6)->nullable();
            $t->string('inspection', 32)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['active_hash'], 'pc_delivery_body');
            $t->unique(['rental_id'], 'pc_delivery_rental');
            $t->unique(['fulfillment_id', 'resource_ref'], 'pc_delivery_resource');
            $t->index(['fulfillment_id', 'status'], 'pc_delivery_unit');
        });

        Schema::create('market_delivery_actions', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('fulfillment_id')->constrained('market_fulfillments')->restrictOnDelete();
            $t->unsignedBigInteger('revision');
            $t->string('action', 32);
            $t->uuid('evidence_ref');
            $t->unsignedInteger('actor_id');
            $t->longText('details');
            $t->dateTime('created_at', 6);
            $t->foreign('actor_id')->references('id')->on('admins')->restrictOnDelete();
            $t->unique(['fulfillment_id', 'revision'], 'pc_delivery_change');
            $t->unique(['action', 'evidence_ref'], 'pc_delivery_proof');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
