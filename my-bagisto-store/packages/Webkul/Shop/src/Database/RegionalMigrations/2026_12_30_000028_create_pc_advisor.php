<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advisor_sessions', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('area_id')->nullable()->constrained('service_areas')->restrictOnDelete();
            $t->unsignedInteger('customer_id')->nullable();
            $t->char('subject_hash', 64);
            $t->string('locale', 16);
            $t->string('flow', 32);
            $t->longText('facts');
            $t->longText('history');
            $t->string('consent_rev', 80)->nullable();
            $t->unsignedBigInteger('knowledge_rev')->nullable();
            $t->unsignedBigInteger('version')->default(0);
            $t->dateTime('expires_at', 6);
            $t->dateTime('ended_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->index(['market_id', 'subject_hash', 'updated_at'], 'adv_sub');
            $t->index(['expires_at'], 'adv_exp');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });

        Schema::create('advisor_decisions', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('session_id')->constrained('advisor_sessions')->restrictOnDelete();
            $t->uuid('turn_ref');
            $t->unsignedBigInteger('session_version');
            $t->unsignedBigInteger('knowledge_rev')->nullable();
            $t->unsignedBigInteger('tool_policy_rev')->default(0);
            $t->json('evidence_refs');
            $t->string('decision', 40);
            $t->json('reason_codes');
            $t->uuid('request_id');
            $t->unsignedInteger('duration_ms');
            $t->dateTime('created_at', 6);
            $t->unique(['session_id', 'turn_ref'], 'adv_turn');
            $t->unique(['session_id', 'session_version'], 'adv_seq');
            $t->index(['request_id'], 'adv_request');
        });

        Schema::create('advisor_turn_keys', static function (Blueprint $t) {
            $t->id();
            $t->char('scope_hash', 64);
            $t->uuid('turn_ref');
            $t->char('intent_hash', 64);
            $t->uuid('session_ref')->nullable();
            $t->unsignedBigInteger('version')->nullable();
            $t->dateTime('created_at', 6);
            $t->unique(['scope_hash', 'turn_ref'], 'adv_once');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
