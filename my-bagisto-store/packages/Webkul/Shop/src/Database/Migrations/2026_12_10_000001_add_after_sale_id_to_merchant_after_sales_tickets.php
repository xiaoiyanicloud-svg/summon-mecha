<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('merchant_after_sales_tickets') && ! Schema::hasColumn('merchant_after_sales_tickets', 'after_sale_id')) {
            Schema::table('merchant_after_sales_tickets', function (Blueprint $table) {
                $table->unsignedBigInteger('after_sale_id')->nullable()->after('merchant_order_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('merchant_after_sales_tickets') && Schema::hasColumn('merchant_after_sales_tickets', 'after_sale_id')) {
            Schema::table('merchant_after_sales_tickets', function (Blueprint $table) {
                $table->dropColumn('after_sale_id');
            });
        }
    }
};
