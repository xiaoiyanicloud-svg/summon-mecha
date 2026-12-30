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
        Schema::create('catalog_sync_cursors', static function (Blueprint $table) {
            $table->id();
            $table->string('stream', 48)->charset('ascii')->collation('ascii_bin');
            $table->string('consumer', 60)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('contiguous_seq')->default(0);
            $table->uuid('last_event_id')->nullable();
            $table->dateTime('last_ok_at', 6)->nullable();
            $table->unsignedBigInteger('gap_from')->nullable();
            $table->string('last_error', 48)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->dateTime('lease_until', 6)->nullable();
            $table->unsignedBigInteger('row_version')->default(1);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['stream', 'consumer']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Pause distribution and retain all stream positions.');
    }
};
