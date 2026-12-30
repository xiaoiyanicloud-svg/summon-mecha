<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_resource_links', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('source_id')->constrained('market_supply_sources')->restrictOnDelete();
            $table->foreignId('resource_id')->unique()->constrained('scene_resources')->restrictOnDelete();
            $table->string('kind', 20);
            $table->char('identity_hash', 64)->unique();
            $table->dateTime('created_at', 6);
        });
        Schema::create('market_calendars', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('source_id')->constrained('market_supply_sources')->restrictOnDelete();
            $table->unsignedBigInteger('version');
            $table->uuid('approval_ref')->unique();
            $table->json('manifest');
            $table->char('digest', 64);
            $table->uuid('entered_by');
            $table->dateTime('valid_until', 6);
            $table->dateTime('created_at', 6);
            $table->unique(['market_id', 'source_id', 'version'], 'market_calendar_revision');
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain calendar revisions and commitments. Disable new bookings.');
    }
};
