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
        Schema::create('catalog_asset_receipts', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->string('market_key', 48)->charset('ascii')->collation('ascii_bin');
            $table->uuid('master_uuid');
            $table->unsignedBigInteger('version');
            $table->char('release_digest', 64);
            $table->uuid('asset_ref');
            $table->char('content_sha256', 64);
            $table->unsignedBigInteger('bytes');
            $table->uuid('license_ref');
            $table->string('purpose', 16);
            $table->unsignedInteger('skill_asset_id')->nullable();
            $table->string('state', 16);
            $table->dateTime('received_at', 6);
            $table->dateTime('frozen_at', 6)->nullable();
            $table->unique(['market_key', 'master_uuid', 'version'], 'catalog_asset_receipt_once');
            $table->index(['asset_ref', 'state']);
            $table->foreign(['master_uuid', 'version'], 'catalog_asset_release_fk')
                ->references(['master_uuid', 'version'])->on('master_releases')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Freeze intake and new reads. Preserve private objects, receipts and audits.');
    }
};
