<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_bank_intents', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->string('method', 32);
            $t->char('account_digest', 64);
            $t->uuid('approval_ref');
            $t->unsignedBigInteger('amount_minor');
            $t->dateTime('expires_at', 6);
            $t->char('bank_digest', 64)->nullable();
            $t->uuid('notice_ref')->nullable();
            $t->unsignedBigInteger('notice_id')->nullable();
            $t->uuid('proof_ref')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['context_id'], 'pc_bank_intent');
            $t->unique(['bank_digest'], 'pc_bank_reference');
            $t->unique(['notice_id'], 'pc_bank_notice');
            $t->unique(['notice_ref'], 'pc_bank_receipt');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
