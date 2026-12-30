<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_evidence', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->uuid('legal_ref');
            $table->string('kind', 24);
            $table->text('claims');
            $table->char('digest', 64);
            $table->dateTime('valid_until');
            $table->uuid('recorded_by');
            $table->dateTime('revoked_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->index(['market_id', 'legal_ref', 'kind', 'valid_until'], 'pc_partner_proof');
        });

        Schema::create('partner_obligations', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->uuid('legal_ref');
            $table->uuid('recorded_by');
            $table->uuid('review_event')->nullable();
            $table->dateTime('review_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->index(['market_id', 'legal_ref', 'review_at'], 'pc_partner_open');
        });

        Schema::create('partner_capabilities', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->string('partner_kind', 24);
            $table->unsignedBigInteger('partner_id');
            $table->foreignId('area_id')->constrained('service_areas')->restrictOnDelete();
            $table->string('flow', 32);
            $table->string('scope_key', 100);
            $table->string('mode', 32);
            $table->json('limits');
            $table->uuid('evidence_ref')->unique();
            $table->uuid('agreement_ref');
            foreach (['evidence_ref', 'agreement_ref'] as $field) {
                $table->foreign($field)->references('ref')->on('partner_evidence')->restrictOnDelete();
            }
            $table->string('status', 24);
            $table->dateTime('valid_from');
            $table->dateTime('valid_to');
            $table->unsignedInteger('reviewer_id');
            $table->foreign('reviewer_id')->references('id')->on('admins')->restrictOnDelete();
            $table->timestamps(6);
            $table->unique(['market_id', 'partner_kind', 'partner_id', 'area_id', 'flow', 'scope_key', 'mode'], 'pc_coverage_key');
            $table->index(['market_id', 'area_id', 'flow', 'status'], 'pc_coverage_search');
        });

        Schema::create('partner_decisions', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->uuid('partner_ref');
            $table->uuid('actor_ref');
            $table->string('action', 24);
            $table->uuid('evidence_ref');
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('version');
            $table->dateTime('created_at', 6);
            $table->unique(['partner_ref', 'version']);
            $table->unique(['market_id', 'action', 'evidence_ref'], 'pc_partner_action');
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain partner evidence, approvals and pending obligations.');
    }
};
