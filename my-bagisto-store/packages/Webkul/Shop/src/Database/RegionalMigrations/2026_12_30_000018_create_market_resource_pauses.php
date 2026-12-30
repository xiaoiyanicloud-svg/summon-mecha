<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_resource_pauses', function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('source_id')->constrained('market_supply_sources')->restrictOnDelete();
            $table->string('sku_kind', 48);
            $table->unsignedBigInteger('sku_id');
            $table->unsignedBigInteger('version');
            $table->string('reason', 200);
            $table->dateTime('until_at', 6)->nullable();
            $table->unsignedInteger('paused_by');
            $table->foreign('paused_by')->references('id')->on('admins')->restrictOnDelete();
            $table->unsignedBigInteger('review_count')->nullable();
            $table->timestamps(6);
            $table->unique(['market_id', 'sku_kind', 'sku_id', 'version'], 'resource_stop_revision');
        });
    }

    public function down(): void
    {
        throw new LogicException('Keep reservations, stock, and the history of pauses. Disable new commitments by market.');
    }
};
