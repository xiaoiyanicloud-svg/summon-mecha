<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skill_market_grants', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('skill_version_id');
            $t->string('model_key', 96);
            $t->string('delivery_channel', 24);
            $t->json('license_scope');
            $t->char('asset_digest', 64);
            $t->uuid('evidence_ref');
            $t->dateTime('valid_from', 6);
            $t->dateTime('valid_to', 6);
            $t->string('state', 24);
            $t->unsignedInteger('reviewer_id');
            $t->unsignedBigInteger('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->unique(['market_id', 'skill_version_id', 'model_key', 'delivery_channel', 'valid_from'], 'pc_market_license');
            $t->unique(['evidence_ref'], 'pc_market_evidence');
            $t->index(['market_id', 'state', 'valid_to'], 'pc_market_expiry');
            $t->foreign('skill_version_id')->references('id')->on('skill_versions')->restrictOnDelete();
            $t->foreign('reviewer_id')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('pc_device_claims', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->unsignedInteger('device_id');
            $t->unsignedInteger('binding_id');
            $t->char('hardware_hash', 64);
            $t->char('owner_hash', 64);
            $t->uuid('evidence_ref');
            $t->char('proof_hash', 64);
            $t->uuid('model_ref');
            $t->string('model_key', 96);
            $t->string('firmware', 96);
            $t->dateTime('valid_from', 6);
            $t->dateTime('valid_to', 6);
            $t->string('status', 24);
            $t->unsignedBigInteger('version')->default(1);
            $t->unsignedInteger('reviewer_id');
            $t->dateTime('created_at', 6);
            $t->unique(['device_id'], 'pc_claim_device');
            $t->unique(['binding_id'], 'pc_claim_binding');
            $t->unique(['hardware_hash'], 'pc_claim_hardware');
            $t->unique(['evidence_ref'], 'pc_claim_proof');
            $t->index(['market_id', 'customer_id'], 'pc_claim_person');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
            $t->foreign('device_id')->references('id')->on('devices')->restrictOnDelete();
            $t->foreign('binding_id')->references('id')->on('device_binding')->restrictOnDelete();
            $t->foreign('reviewer_id')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('pc_skill_decisions', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('kind', 24);
            $t->uuid('target_ref');
            $t->uuid('evidence_ref');
            $t->string('action', 32);
            $t->string('status', 32);
            $t->uuid('actor');
            $t->char('proof_hash', 64);
            $t->dateTime('created_at', 6);
            $t->index(['market_id', 'target_ref', 'id'], 'pc_skill_log');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
