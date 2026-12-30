<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_refund_allocations', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $t->foreignId('source_id')->constrained('regional_money_entries')->restrictOnDelete();
            $t->unsignedInteger('order_item_id');
            $t->unsignedBigInteger('after_sale_id')->nullable();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('amount_minor');
            $t->string('kind', 24);
            $t->string('status', 24);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('order_item_id')->references('id')->on('order_items')->restrictOnDelete();
            $t->unique(['attempt_id', 'order_item_id'], 'pc_refund_line');
            $t->index(['after_sale_id', 'status'], 'pc_refund_claim');
            $t->index(['source_id', 'order_item_id', 'status'], 'pc_refund_room');
        });

        Schema::create('pc_statement_rows', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('account_id')->constrained('market_payment_accounts')->restrictOnDelete();
            $t->char('row_digest', 64);
            $t->uuid('batch_ref');
            $t->string('provider_tx', 128);
            $t->string('kind', 32);
            $t->bigInteger('signed_minor');
            $t->string('currency', 3);
            $t->unsignedInteger('exponent');
            $t->dateTime('occurred_at', 6);
            $t->foreignId('entry_id')->nullable()->constrained('regional_money_entries')->restrictOnDelete();
            $t->string('status', 24);
            $t->dateTime('created_at', 6);
            $t->unique(['account_id', 'row_digest'], 'pc_stmt_line');
            $t->index(['market_id', 'batch_ref'], 'pc_stmt_batch');
            $t->index(['entry_id'], 'pc_stmt_entry');
        });

        Schema::create('pc_statement_batches', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('account_id')->constrained('market_payment_accounts')->restrictOnDelete();
            $t->char('digest', 64);
            $t->unsignedInteger('matched');
            $t->unsignedInteger('differences');
            $t->dateTime('from_at', 6);
            $t->dateTime('until_at', 6);
            $t->dateTime('created_at', 6);
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
