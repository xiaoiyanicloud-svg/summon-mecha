<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_writer_transfers', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('partition_id')->constrained('legacy_source_partitions')->restrictOnDelete();
            $t->string('from_writer', 24);
            $t->string('writer', 24);
            $t->unsignedBigInteger('writer_epoch');
            $t->uuid('batch_ref');
            $t->uuid('approval_ref');
            $t->uuid('operator_ref');
            $t->uuid('reviewer_ref');
            $t->uuid('evidence_ref');
            $t->char('source_digest', 64);
            $t->char('approval_digest', 64);
            $t->char('gateway_digest', 64)->nullable();
            $t->unsignedBigInteger('delta_count');
            $t->char('delta_digest', 64);
            $t->dateTime('applied_at', 6);
            $t->unique(['partition_id', 'writer_epoch'], 'transfer_version');
            $t->unique(['approval_ref'], 'transfer_approval');
        });

        Schema::create('legacy_writer_changes', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('partition_id')->constrained('legacy_source_partitions')->restrictOnDelete();
            $t->unsignedBigInteger('writer_epoch');
            $t->unsignedBigInteger('seq');
            $t->uuid('inquiry_ref');
            $t->string('action', 16);
            $t->char('digest', 64);
            $t->dateTime('created_at', 6);
            $t->unique(['partition_id', 'seq'], 'writer_delta');
            $t->index(['partition_id', 'inquiry_ref'], 'writer_inquiry');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
