<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_proposal_scopes', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('scope_id')->constrained('pc_scene_scopes')->restrictOnDelete();
            $t->unsignedInteger('request_revision');
            $t->uuid('design_ref');
            $t->char('design_hash', 64);
            $t->foreignId('assessment_id')->constrained('scene_assessments')->restrictOnDelete();
            $t->foreignId('proposal_id')->nullable()->constrained('scene_proposals')->restrictOnDelete();
            $t->dateTime('created_at', 6);
            $t->unique(['assessment_id'], 'pc_market_assessment');
            $t->unique(['proposal_id'], 'pc_market_proposal');
            $t->index(['scope_id', 'request_revision'], 'pc_proposal_revision');
        });

        Schema::create('pc_quote_scopes', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('proposal_scope_id')->constrained('pc_proposal_scopes')->restrictOnDelete();
            $t->foreignId('quote_id')->constrained('scene_quotes')->restrictOnDelete();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->uuid('terms_ref');
            $t->char('policy_hash', 64);
            $t->json('prices');
            $t->uuid('acceptance_ref')->nullable();
            $t->dateTime('created_at', 6);
            $t->unique(['quote_id'], 'pc_market_quote');
            $t->index(['market_id', 'proposal_scope_id'], 'pc_scope_quotes');
        });

        Schema::create('pc_scene_supplements', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('scope_id')->constrained('pc_scene_scopes')->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->text('note')->nullable();
            $t->json('evidence');
            $t->dateTime('created_at', 6);
            $t->unique(['scope_id', 'revision'], 'pc_scope_supplement');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
