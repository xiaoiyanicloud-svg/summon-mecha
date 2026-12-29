<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('merchant_price_approvals')) {
            Schema::create('merchant_price_approvals', function (Blueprint $t) {
                $t->id();
                $t->string('approval_ref', 80)->unique();
                $t->unsignedInteger('customer_id');
                $t->unsignedInteger('product_id');
                $t->unsignedBigInteger('sku_id');
                $t->string('mode', 8);
                $t->unsignedInteger('qty');
                $t->unsignedInteger('days');
                $t->unsignedBigInteger('unit_cents');
                $t->dateTime('expires_at');
                $t->unsignedInteger('approved_by');
                $t->unsignedInteger('order_id')->nullable();
                $t->timestamp('created_at');
                $t->index(['customer_id', 'sku_id', 'mode', 'qty', 'days'], 'price_scope');
            });
        }
    }

    public function down(): void
    {
        if (DB::table('merchant_price_approvals')->exists()) {
            throw new RuntimeException('请保留审批历史。');
        }
        Schema::dropIfExists('merchant_price_approvals');
    }
};
