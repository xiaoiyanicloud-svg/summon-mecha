<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_submissions')) {
            Schema::create('order_submissions', function (Blueprint $table) {
                $table->string('submission', 64)->primary();
                $table->string('payload_hash', 64);
                $table->text('receipt')->nullable();
                $table->timestamp('created_at');
            });
        }
        if (! Schema::hasTable('merchant_cash_records')) {
            Schema::create('merchant_cash_records', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 24);
                $table->unsignedBigInteger('subject_id');
                $table->string('active_key', 64)->nullable()->unique();
                $table->string('reference', 120)->unique();
                $table->unsignedBigInteger('amount_cents');
                $table->string('currency', 3)->default('CNY');
                $table->dateTime('occurred_at');
                $table->unsignedInteger('recorded_by');
                $table->unsignedInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('state', 16)->default('pending');
                $table->timestamps();
                $table->index(['kind', 'subject_id']);
            });
        }
        if (! Schema::hasTable('merchant_order_devices')) {
            Schema::create('merchant_order_devices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('merchant_order_id')->index();
                $table->string('serial', 64);
                $table->string('occupied_serial', 64)->nullable()->unique();
                $table->unsignedBigInteger('maintenance_ticket_id')->nullable()->unique();
                $table->timestamps();
            });
        }
        if (! Schema::hasColumn('merchant_orders', 'handover_ref')) {
            Schema::table('merchant_orders', function (Blueprint $table) {
                $table->string('handover_ref', 120)->nullable();
                $table->timestamp('handed_over_at')->nullable();
                $table->unsignedBigInteger('discount_cents')->default(0);
            });
        }
        if (! Schema::hasColumn('merchant_settlement_items', 'refund_cents')) {
            Schema::table('merchant_settlement_items', function (Blueprint $table) {
                $table->unsignedBigInteger('refund_cents')->default(0);
            });
        }
        if (! Schema::hasTable('merchant_settlement_adjustments')) {
            Schema::create('merchant_settlement_adjustments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('settlement_id')->index();
                $table->unsignedBigInteger('ticket_id')->unique();
                $table->bigInteger('amount_cents');
                $table->timestamp('created_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['merchant_cash_records', 'merchant_settlement_adjustments', 'merchant_order_devices', 'order_submissions'] as $table) {
            if (\Illuminate\Support\Facades\DB::table($table)->exists()) {
                throw new RuntimeException('已产生业务记录，请保留扩展表并回退应用版本。');
            }
        }
        Schema::table('merchant_orders', fn (Blueprint $t) => $t->dropColumn(['handover_ref', 'handed_over_at', 'discount_cents']));
        Schema::table('merchant_settlement_items', fn (Blueprint $t) => $t->dropColumn('refund_cents'));
        Schema::dropIfExists('merchant_settlement_adjustments');
        Schema::dropIfExists('merchant_cash_records');
        Schema::dropIfExists('merchant_order_devices');
        Schema::dropIfExists('order_submissions');
    }
};
