<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_batches', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->string('source', 32);
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('partition_key', 80);
            $t->string('start_mark', 160);
            $t->string('end_mark', 160);
            $t->char('manifest_digest', 64);
            $t->json('totals');
            $t->string('state', 24);
            $t->unsignedInteger('checked_by')->nullable();
            $t->dateTime('checked_at', 6)->nullable();
            $t->unsignedBigInteger('writer_epoch');
            $t->dateTime('created_at', 6);
            $t->unique(['source', 'partition_key', 'start_mark', 'end_mark'], 'migration_window');
            $t->index(['market_id', 'state'], 'migration_market_state');
            $t->foreign('checked_by')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('legacy_import_map', static function (Blueprint $t) {
            $t->id();
            $t->string('source', 32);
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('partition_key', 80);
            $t->char('source_ref_hash', 64);
            $t->string('source_rev', 96);
            $t->string('kind', 24);
            $t->uuid('target_ref')->nullable();
            $t->uuid('batch_ref');
            $t->char('source_digest', 64);
            $t->boolean('tombstone');
            $t->string('writer', 32);
            $t->dateTime('applied_at', 6);
            $t->unique(['source', 'kind', 'source_ref_hash'], 'legacy_source_key');
            $t->index(['batch_ref', 'tombstone'], 'legacy_batch_tombstone');
            $t->index(['market_id', 'target_ref'], 'legacy_target');
        });

        Schema::create('legacy_followup_entries', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('pc_inquiries')->restrictOnDelete();
            $t->unsignedBigInteger('seq');
            $t->string('kind', 12);
            $t->string('prior', 32);
            $t->string('status', 32);
            $t->string('reason', 32)->nullable();
            $t->dateTime('occurred_at', 6);
            $t->char('digest', 64);
            $t->unique(['inquiry_id', 'seq'], 'legacy_history_seq');
        });

        Schema::create('legacy_source_partitions', static function (Blueprint $t) {
            $t->id();
            $t->string('source', 32);
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('partition_key', 80);
            $t->unsignedBigInteger('writer_epoch');
            $t->string('writer', 24);
            $t->string('watermark', 160);
            $t->uuid('batch_ref')->nullable();
            $t->dateTime('updated_at', 6);
            $t->unique(['source', 'partition_key'], 'legacy_partition');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
