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
        Schema::create('master_releases', static function (Blueprint $table) {
            $table->id();
            $table->uuid('master_uuid');
            $table->unsignedBigInteger('version');
            $table->unsignedBigInteger('stream_seq')->unique();
            $table->uuid('event_id')->unique();
            $table->string('action', 48)->charset('ascii')->collation('ascii_bin');
            $table->unsignedInteger('schema_version');
            $table->json('payload');
            $table->char('digest', 64);
            $table->uuid('approved_actor_ref');
            $table->dateTime('published_at', 6);
            $table->dateTime('valid_until', 6)->nullable();
            $table->string('reason', 48)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->dateTime('created_at', 6);
            $table->unique(['master_uuid', 'version']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Pause new distribution. Preserve versions and withdrawals.');
    }
};
