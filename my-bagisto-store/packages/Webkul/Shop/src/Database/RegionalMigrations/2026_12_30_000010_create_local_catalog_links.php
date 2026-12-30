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
        Schema::create('local_catalog_links', static function (Blueprint $table) {
            $table->id();
            $table->string('origin', 48)->charset('ascii')->collation('ascii_bin');
            $table->uuid('master_uuid')->nullable();
            $table->string('local_kind', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('local_id');
            $table->unsignedBigInteger('accepted_version')->nullable();
            $table->char('digest', 64)->nullable();
            $table->string('source_sku_id', 128)->collation('utf8mb4_bin')->nullable();
            $table->uuid('public_ref')->unique();
            $table->unsignedBigInteger('withdrawn_version')->nullable();
            $table->string('state', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('row_version')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['local_kind', 'local_id']);
            $table->index(['master_uuid', 'accepted_version']);
            $table->foreign(['master_uuid', 'accepted_version'], 'catalog_local_version_fk')
                ->references(['master_uuid', 'version'])->on('master_releases')->restrictOnDelete();
        });
        Schema::create('local_catalog_reviews', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->string('market_key', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('link_id')->nullable();
            $table->uuid('applicant_ref')->charset('ascii')->collation('ascii_bin');
            $table->uuid('reviewer_ref')->charset('ascii')->collation('ascii_bin')->nullable();
            $table->json('proposal');
            $table->char('digest', 64);
            $table->string('state', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('row_version')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->foreign('link_id')->references('id')->on('local_catalog_links')->restrictOnDelete();
            $table->foreign('applicant_ref')->references('subject')->on('admin_identity_links')->restrictOnDelete();
            $table->foreign('reviewer_ref')->references('subject')->on('admin_identity_links')->restrictOnDelete();
            $table->index(['market_key', 'state', 'id']);
            $table->index(['link_id', 'market_key', 'state']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Stop new imports, retaining local links, approvals and withdrawal markers.');
    }
};
