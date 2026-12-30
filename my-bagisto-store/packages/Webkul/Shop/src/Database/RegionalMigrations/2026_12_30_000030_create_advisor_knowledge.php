<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advisor_knowledge_releases', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('domain', 32);
            $t->unsignedBigInteger('version');
            $t->char('digest', 64);
            $t->longText('content');
            $t->string('index_ref', 96);
            $t->json('evidence');
            $t->dateTime('valid_from', 6);
            $t->dateTime('valid_to', 6);
            $t->string('status', 24);
            $t->unsignedInteger('author_id');
            $t->unsignedInteger('approved_by')->nullable();
            $t->dateTime('published_at', 6)->nullable();
            $t->dateTime('withdrawn_at', 6)->nullable();
            $t->string('withdrawal_reason', 160)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['market_id', 'domain', 'version'], 'kb_release');
            $t->index(['market_id', 'status', 'valid_from'], 'kb_active');
            $t->foreign('author_id')->references('id')->on('admins')->restrictOnDelete();
            $t->foreign('approved_by')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('advisor_knowledge_terms', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('release_id')->constrained('advisor_knowledge_releases')->restrictOnDelete();
            $t->uuid('item_ref');
            $t->char('term_hash', 64);
            $t->boolean('active')->default(0);
            $t->dateTime('indexed_at', 6);
            $t->unique(['release_id', 'item_ref', 'term_hash'], 'kb_unique');
            $t->index(['market_id', 'term_hash', 'active', 'release_id'], 'kb_lookup');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
