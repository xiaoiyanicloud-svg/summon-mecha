<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiry_claims', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('inquiry_id')->constrained('pc_inquiries')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->foreignId('area_id')->constrained('service_areas')->restrictOnDelete();
            $t->char('proof_hash', 64);
            $t->string('consent_rev', 80);
            $t->unsignedBigInteger('prior_version');
            $t->longText('snapshot');
            $t->dateTime('recorded_at', 6);
            $t->unique(['inquiry_id'], 'claim_source');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });

        Schema::create('inquiry_links', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('inquiry_id')->constrained('pc_inquiries')->restrictOnDelete();
            $t->string('target_kind', 40);
            $t->unsignedBigInteger('target_id');
            $t->uuid('target_ref');
            $t->string('linked_by', 96);
            $t->string('consent_rev', 80);
            $t->dateTime('linked_at', 6);
            $t->char('intent_hash', 64);
            $t->unique(['inquiry_id', 'target_kind'], 'claim_target');
            $t->unique(['target_kind', 'target_id'], 'destination_link');
        });

        Schema::create('pc_scene_scopes', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('area_id')->constrained('service_areas')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->foreignId('request_id')->constrained('scene_requests')->restrictOnDelete();
            $t->string('flow', 32);
            $t->uuid('revision_ref');
            $t->uuid('scene_ref');
            $t->string('origin', 32);
            $t->string('consent_rev', 80);
            $t->char('intent_hash', 64);
            $t->dateTime('created_at', 6);
            $t->unique(['request_id'], 'pc_request');
            $t->index(['market_id', 'customer_id', 'id'], 'pc_scene_owned');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
