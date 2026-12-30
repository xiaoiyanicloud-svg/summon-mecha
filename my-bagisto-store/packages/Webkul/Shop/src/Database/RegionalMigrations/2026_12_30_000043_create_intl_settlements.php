<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_partner_settlements', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('fulfillment_id')->constrained('market_fulfillments')->restrictOnDelete();
            $t->foreignId('partner_id')->constrained('regional_partners')->restrictOnDelete();
            $t->uuid('agreement_ref');
            $t->unsignedBigInteger('revision');
            $t->unsignedBigInteger('version')->default(1);
            $t->string('currency', 3);
            $t->unsignedInteger('exponent');
            $t->bigInteger('delta_minor');
            $t->unsignedBigInteger('expected_minor');
            $t->json('snapshot');
            $t->char('facts_digest', 64);
            $t->string('status', 32);
            $t->unsignedInteger('preparer_id');
            $t->unsignedInteger('reviewer_id')->nullable();
            $t->uuid('evidence_ref')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('preparer_id')->references('id')->on('admins')->restrictOnDelete();
            $t->foreign('reviewer_id')->references('id')->on('admins')->restrictOnDelete();
            $t->unique(['fulfillment_id', 'revision'], 'pc_partner_revision');
            $t->index(['market_id', 'partner_id', 'status', 'id'], 'pc_partner_market');
        });

        Schema::create('pc_partner_settlement_items', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('settlement_id')->constrained('pc_partner_settlements')->restrictOnDelete();
            $t->foreignId('entry_id')->constrained('regional_money_entries')->restrictOnDelete();
            $t->string('kind', 32);
            $t->bigInteger('signed_minor');
            $t->bigInteger('basis_minor');
            $t->dateTime('created_at', 6);
            $t->unique(['settlement_id', 'entry_id'], 'pc_partner_basis');
        });

        Schema::create('pc_settlement_notices', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('settlement_id')->constrained('pc_partner_settlements')->restrictOnDelete();
            $t->uuid('recipient_ref');
            $t->string('status', 24);
            $t->char('digest', 64);
            $t->uuid('proof_ref')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['settlement_id'], 'pc_partner_notice');
            $t->unique(['proof_ref'], 'pc_partner_acknowledge');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
