<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_reservation_scopes', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('quote_scope_id')->constrained('pc_quote_scopes')->restrictOnDelete();
            $t->uuid('hold_group')->unique();
            $t->json('members');
            $t->char('manifest_hash', 64);
            $t->uuid('held_by');
            $t->dateTime('created_at', 6);
            $t->index(['quote_scope_id', 'id'], 'pc_group_quote');
        });

        Schema::create('pc_commercial_scopes', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('quote_scope_id')->constrained('pc_quote_scopes')->restrictOnDelete();
            $t->unsignedBigInteger('commercial_id');
            $t->uuid('evidence_ref');
            $t->char('proof_hash', 64);
            $t->uuid('created_by');
            $t->uuid('reviewed_by')->nullable();
            $t->dateTime('created_at', 6);
            $t->unique(['commercial_id'], 'pc_commercial_original');
            $t->unique(['evidence_ref'], 'pc_commercial_proof');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
