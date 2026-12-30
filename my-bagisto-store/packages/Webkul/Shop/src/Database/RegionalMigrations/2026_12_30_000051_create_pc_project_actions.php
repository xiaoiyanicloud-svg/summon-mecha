<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_project_proofs', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('project_id')->constrained('scene_projects')->restrictOnDelete();
            $t->foreignId('upload_id')->constrained('pc_private_attachments')->restrictOnDelete();
            $t->foreignId('attachment_id')->constrained('scene_attachments')->restrictOnDelete();
            $t->string('purpose', 24);
            $t->char('digest', 64);
            $t->dateTime('created_at', 6);
            $t->unique(['upload_id'], 'project_proof_object');
            $t->unique(['attachment_id'], 'project_proof_attachment');
        });

        Schema::create('pc_project_actions', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('project_id')->constrained('scene_projects')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->string('kind', 24);
            $t->unsignedBigInteger('source_id')->nullable();
            $t->unsignedBigInteger('base_version');
            $t->json('evidence');
            $t->dateTime('created_at', 6);
            $t->unique(['project_id', 'base_version'], 'project_action_version');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });

        Schema::create('pc_project_reviews', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('project_id')->constrained('scene_projects')->restrictOnDelete();
            $t->unsignedBigInteger('version');
            $t->string('kind', 32);
            $t->uuid('subject');
            $t->uuid('evidence_ref')->nullable();
            $t->char('evidence_hash', 64)->nullable();
            $t->unsignedBigInteger('record_id')->nullable();
            $t->json('decision');
            $t->dateTime('created_at', 6);
            $t->unique(['project_id', 'version'], 'project_review_version');
            $t->unique(['market_id', 'evidence_ref'], 'project_proof_operation');
            $t->index(['project_id', 'record_id'], 'project_review_source');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
