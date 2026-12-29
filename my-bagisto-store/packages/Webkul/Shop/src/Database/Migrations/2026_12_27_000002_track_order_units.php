<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('merchant_order_devices', 'returned_at')) {
            Schema::table('merchant_order_devices', function (Blueprint $table) {
                $table->unsignedBigInteger('binding_id')->nullable();
                $table->timestamp('returned_at')->nullable();
                $table->string('return_ref', 64)->nullable();
                $table->timestamp('inspected_at')->nullable();
                $table->string('inspection_result', 32)->nullable();
                $table->string('inspection_notes', 500)->nullable();
                $table->unsignedBigInteger('damage_cents')->default(0);
                $table->unsignedBigInteger('overdue_cents')->default(0);
            });
        }
        if (Schema::hasTable('after_sale') && ! Schema::hasColumn('after_sale', 'affected_qty')) {
            Schema::table('after_sale', fn (Blueprint $table) => $table->unsignedInteger('affected_qty')->nullable());
        }
    }

    public function down(): void
    {
        if (DB::table('merchant_order_devices')->exists() || DB::table('after_sale')->whereNotNull('affected_qty')->exists()) {
            throw new RuntimeException('请先归档并核对设备及售后记录。');
        }
        Schema::table('merchant_order_devices', fn (Blueprint $t) => $t->dropColumn([
            'binding_id', 'returned_at', 'return_ref', 'inspected_at', 'inspection_result',
            'inspection_notes', 'damage_cents', 'overdue_cents',
        ]));
        Schema::table('after_sale', fn (Blueprint $t) => $t->dropColumn('affected_qty'));
    }
};
