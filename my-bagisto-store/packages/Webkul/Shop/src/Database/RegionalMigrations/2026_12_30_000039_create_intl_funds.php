<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('account_id')->constrained('market_payment_accounts')->restrictOnDelete();
            $t->unsignedInteger('order_id');
            $t->string('operation', 24);
            $t->foreignId('original_id')->nullable()->constrained('payment_attempts')->restrictOnDelete();
            $t->char('attempt_key', 64);
            $t->string('merchant_order_no', 64);
            $t->string('method', 40);
            $t->unsignedBigInteger('amount_minor');
            $t->string('currency', 3);
            $t->unsignedInteger('exponent');
            $t->string('status', 32);
            $t->dateTime('expires_at', 6)->nullable();
            $t->string('provider_ref', 128)->nullable();
            $t->char('bank_digest', 64)->nullable();
            $t->unsignedInteger('reviewed_by')->nullable();
            $t->unsignedInteger('recorded_by')->nullable();
            $t->longText('proof')->nullable();
            $t->longText('review')->nullable();
            $t->unsignedBigInteger('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['account_id', 'merchant_order_no'], 'pay_order_no');
            $t->unique(['order_id', 'operation', 'attempt_key'], 'pay_op_key');
            $t->unique(['account_id', 'bank_digest'], 'pay_bank_digest');
            $t->index(['order_id', 'status'], 'pay_open');
            $t->index(['account_id', 'provider_ref'], 'pay_external');
            $t->index(['market_id', 'status', 'id'], 'pay_market');
            $t->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $t->foreign('recorded_by')->references('id')->on('admins')->restrictOnDelete();
            $t->foreign('reviewed_by')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('payment_event_receipts', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('market_payment_accounts')->restrictOnDelete();
            $t->char('event_key', 64);
            $t->char('payload_digest', 64);
            $t->foreignId('attempt_id')->nullable()->constrained('payment_attempts')->restrictOnDelete();
            $t->string('provider_tx', 128)->nullable();
            $t->dateTime('verified_at', 6);
            $t->dateTime('received_at', 6);
            $t->string('status', 32);
            $t->string('result_code', 48)->nullable();
            $t->string('event_type', 40);
            $t->unique(['account_id', 'event_key'], 'pay_notification');
            $t->index(['attempt_id', 'event_type'], 'pay_event_attempt');
        });

        Schema::create('regional_money_entries', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->unsignedInteger('order_id');
            $t->foreignId('attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $t->foreignId('account_id')->constrained('market_payment_accounts')->restrictOnDelete();
            $t->char('external_fact_key', 64);
            $t->foreignId('original_entry_id')->nullable()->constrained('regional_money_entries')->restrictOnDelete();
            $t->string('kind', 32);
            $t->bigInteger('signed_minor');
            $t->string('currency', 3);
            $t->unsignedInteger('exponent');
            $t->dateTime('occurred_at', 6);
            $t->foreignId('source_receipt_id')->nullable()->constrained('payment_event_receipts')->restrictOnDelete();
            $t->unsignedInteger('reviewer_id')->nullable();
            $t->dateTime('created_at', 6);
            $t->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $t->foreign('reviewer_id')->references('id')->on('admins')->restrictOnDelete();
            $t->unique(['account_id', 'external_fact_key', 'kind'], 'pay_fact');
            $t->index(['order_id', 'currency', 'occurred_at'], 'pay_journal');
            $t->index(['original_entry_id', 'kind'], 'pay_original');
        });

        Schema::create('reconciliation_cases', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->char('case_key', 64);
            $t->unsignedInteger('order_id')->nullable();
            $t->foreignId('attempt_id')->nullable()->constrained('payment_attempts')->restrictOnDelete();
            $t->string('reason', 64);
            $t->json('expected');
            $t->json('observed');
            $t->unsignedInteger('owner_id')->nullable();
            $t->string('status', 24);
            $t->longText('resolution')->nullable();
            $t->dateTime('closed_at', 6)->nullable();
            $t->unsignedBigInteger('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->unique(['market_id', 'case_key'], 'pay_case_key');
            $t->index(['market_id', 'status', 'created_at'], 'pay_cases');
            $t->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $t->foreign('owner_id')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('pc_finance_reviews', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->uuid('target_ref');
            $t->string('action', 48);
            $t->unsignedInteger('actor_id');
            $t->uuid('evidence_ref');
            $t->text('reason');
            $t->dateTime('created_at', 6);
            $t->foreign('actor_id')->references('id')->on('admins')->restrictOnDelete();
            $t->index(['market_id', 'target_ref', 'id'], 'pay_decisions');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
