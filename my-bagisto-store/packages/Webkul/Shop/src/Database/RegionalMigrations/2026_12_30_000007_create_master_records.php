<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;

return new class extends Migration
{
    public function up(): void
    {
        Deployment::require(app(RegionRuntime::class)->role === 'deploy');
        Schema::create('master_records', static function (Blueprint $table) {
            $table->id();
            $table->uuid('master_uuid')->unique();
            $table->string('kind', 48)->charset('ascii')->collation('ascii_bin');
            $table->string('source_key', 120)->charset('ascii')->collation('ascii_bin');
            $table->string('market_key', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('current_version')->default(0);
            $table->string('status', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedInteger('owner_id');
            $table->unsignedBigInteger('row_version')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->foreign('owner_id')->references('id')->on('admins')->restrictOnDelete();
            $table->unique(['kind', 'source_key']);
            $table->index(['market_key', 'status', 'id']);
        });
        Schema::create('master_drafts', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->unsignedBigInteger('record_id');
            $table->unsignedBigInteger('base_version');
            $table->unsignedBigInteger('input_version');
            $table->uuid('author_ref')->charset('ascii')->collation('ascii_bin');
            $table->json('payload');
            $table->char('digest', 64);
            $table->string('status', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('row_version')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->foreign('record_id')->references('id')->on('master_records')->restrictOnDelete();
            $table->foreign('author_ref')->references('subject')->on('admin_identity_links')->restrictOnDelete();
            $table->index(['record_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Freeze pending drafts and disable intake. Do not remove the registry.');
    }
};
