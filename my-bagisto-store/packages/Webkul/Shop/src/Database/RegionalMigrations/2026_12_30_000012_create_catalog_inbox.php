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
        Schema::create('catalog_inbox', static function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stream_seq')->unique();
            $table->uuid('event_id')->nullable()->unique();
            $table->uuid('master_uuid')->nullable();
            $table->unsignedBigInteger('version')->nullable();
            $table->char('digest', 64)->nullable();
            $table->char('fingerprint', 64);
            $table->string('result', 24);
            $table->dateTime('confirmed_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->unique(['master_uuid', 'version']);
            $table->index(['confirmed_at', 'stream_seq']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Pause intake only. Retain withdrawal barriers, acknowledgments, history and cursors.');
    }
};
