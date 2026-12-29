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
        Schema::create('admin_identity_links', static function (Blueprint $table) {
            $table->id();
            $table->string('issuer', 80)->charset('ascii')->collation('ascii_bin');
            $table->uuid('subject')->charset('ascii')->collation('ascii_bin');
            $table->unsignedInteger('admin_id')->unique();
            $table->string('status', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('auth_version');
            $table->dateTime('revoked_at', 6)->nullable();
            $table->unique(['issuer', 'subject']);
            $table->unique('subject');
            $table->foreign('admin_id')->references('id')->on('admins')->restrictOnDelete();
        });
        Schema::create('admin_region_grants', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->uuid('subject')->charset('ascii')->collation('ascii_bin');
            $table->enum('target_region', ['CN', 'INTL']);
            $table->string('market_key', 48)->charset('ascii')->collation('ascii_bin');
            $table->json('permissions');
            $table->unsignedBigInteger('grant_version');
            $table->dateTime('valid_from', 6);
            $table->dateTime('expires_at', 6)->nullable();
            $table->dateTime('revoked_at', 6)->nullable();
            $table->unsignedInteger('approved_by');
            $table->unique(['subject', 'target_region', 'market_key'], 'admin_grant_scope');
            $table->index(['target_region', 'market_key', 'expires_at'], 'admin_grant_expiry');
            $table->foreign('subject')->references('subject')->on('admin_identity_links')->restrictOnDelete();
            $table->foreign('approved_by')->references('id')->on('admins')->restrictOnDelete();
        });
    }
};
