<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_private_attachments', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('owner_type', 32);
            $t->uuid('owner_ref');
            $t->char('subject_hash', 64);
            $t->string('purpose', 32);
            $t->string('object_key', 100);
            $t->char('digest', 64);
            $t->unsignedInteger('bytes');
            $t->string('media_type', 80);
            $t->string('scan_state', 24);
            $t->string('policy_rev', 80);
            $t->dateTime('expires_at', 6);
            $t->dateTime('revoked_at', 6)->nullable();
            $t->dateTime('sealed_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['object_key'], 'pc_proof_object');
            $t->index(['market_id', 'owner_type', 'owner_ref', 'purpose'], 'pc_proof_owner');
            $t->index(['scan_state', 'expires_at'], 'pc_proof_scan');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
