<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                if (! Schema::hasColumn('customers', 'wechat_openid')) {
                    $table->string('wechat_openid', 64)->nullable()->unique('uk_customers_wechat_openid');
                }
                if (! Schema::hasColumn('customers', 'wechat_unionid')) {
                    $table->string('wechat_unionid', 64)->nullable()->index('idx_customers_wechat_unionid');
                }
            });
        }

        if (! Schema::hasTable('order_corporate_payments')) {
            Schema::create('order_corporate_payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('order_id')->index();
                $table->unsignedInteger('customer_id')->nullable()->index();
                $table->string('payer_name', 120);
                $table->string('bank_reference', 120);
                $table->unsignedBigInteger('amount_cents');
                $table->dateTime('transferred_at')->nullable();
                $table->string('remark', 500)->nullable();
                $table->string('status', 24)->default('submitted')->index();
                $table->timestamps();

                $table->unique(['order_id', 'bank_reference'], 'uk_corp_pay_order_ref');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_corporate_payments');

        if (Schema::hasTable('customers')) {
            Schema::table('customers', function (Blueprint $table) {
                if (Schema::hasColumn('customers', 'wechat_unionid')) {
                    $table->dropIndex('idx_customers_wechat_unionid');
                    $table->dropColumn('wechat_unionid');
                }
                if (Schema::hasColumn('customers', 'wechat_openid')) {
                    $table->dropUnique('uk_customers_wechat_openid');
                    $table->dropColumn('wechat_openid');
                }
            });
        }
    }
};
