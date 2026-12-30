<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_customer_links', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
            $t->string('consent_rev', 80)->nullable();
            $t->timestamps(6);
            $t->unique(['market_id', 'customer_id']);
        });

        Schema::create('pc_identity_challenges', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('customer_id')->nullable();
            $t->string('purpose', 24);
            $t->char('target_hash', 64);
            $t->char('scope_hash', 64);
            $t->char('proof_hash', 64)->unique();
            $t->char('binding_hash', 64);
            $t->text('delivery')->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('consumed_at')->nullable();
            $t->dateTime('created_at');
            $t->index(['market_id', 'purpose', 'target_hash', 'expires_at'], 'pc_identity_target');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
