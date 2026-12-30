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
        Schema::create('catalog_release_decisions', static function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->uuid('draft_ref')->nullable()->unique();
            $table->uuid('reviewer_ref')->charset('ascii')->collation('ascii_bin');
            $table->string('release_note', 400);
            $table->dateTime('created_at', 6);
            $table->foreign('event_id')->references('event_id')->on('master_releases')->restrictOnDelete();
            $table->foreign('draft_ref')->references('ref')->on('master_drafts')->restrictOnDelete();
            $table->foreign('reviewer_ref')->references('subject')->on('admin_identity_links')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Pause new approvals, retaining releases, decisions and withdrawal access.');
    }
};
