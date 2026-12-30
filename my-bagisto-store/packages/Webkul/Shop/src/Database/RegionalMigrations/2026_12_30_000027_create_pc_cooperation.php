<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_cooperation_intakes', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('area_id')->constrained('service_areas')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->unsignedBigInteger('legacy_id')->nullable();
            $t->string('kind', 40);
            $t->uuid('contact_ref')->unique();
            $t->char('fingerprint', 64);
            $t->longText('snapshot');
            $t->string('status', 32);
            $t->uuid('legal_ref')->nullable();
            $t->uuid('evidence_ref')->nullable();
            $t->string('reason', 120)->nullable();
            $t->uuid('reviewer_ref')->nullable();
            $t->dateTime('reviewed_at', 6)->nullable();
            $t->unsignedBigInteger('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['legacy_id'], 'pc_coop_legacy');
            $t->unique(['evidence_ref'], 'pc_coop_proof');
            $t->index(['market_id', 'fingerprint', 'status'], 'pc_coop_active');
            $t->index(['market_id', 'status', 'id'], 'pc_coop_contact');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
