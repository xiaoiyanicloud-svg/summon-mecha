<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_exports', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->uuid('subject');
            $table->string('region', 8);
            $table->string('market_key', 48);
            $table->char('scope_digest', 64);
            $table->char('session_hash', 64);
            $table->uuid('link_ref')->nullable();
            $table->unsignedBigInteger('grant_version');
            $table->unsignedBigInteger('high_water');
            $table->json('criteria');
            $table->string('status', 16);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedInteger('row_count')->nullable();
            $table->char('file_hash', 64)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('expires_at', 6);
            $table->dateTime('finished_at', 6)->nullable();
            $table->dateTime('purged_at', 6)->nullable();
            $table->index(['status', 'attempts', 'id']);
            $table->index(['subject', 'session_hash', 'status']);
            $table->index(['purged_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable export intake, serving and workers. Preserve export records.');
    }
};
