<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regional_metric_snapshots', static function (Blueprint $t) {
            $t->id();
            $t->string('region', 8);
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->date('day');
            $t->string('timezone', 64);
            $t->string('currency_key', 8);
            $t->string('metric', 36);
            $t->unsignedBigInteger('definition_version');
            $t->unsignedBigInteger('revision');
            $t->bigInteger('value')->nullable();
            $t->dateTime('as_of', 6);
            $t->string('coverage', 24);
            $t->char('digest', 64);
            $t->unique(['region', 'market_id', 'day', 'timezone', 'currency_key', 'metric', 'definition_version', 'revision'], 'metric_dimension_revision');
            $t->index(['market_id', 'day', 'as_of'], 'metric_day_watermark');
        });

        Schema::create('regional_metric_refreshes', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->date('day');
            $t->unsignedBigInteger('definition_version');
            $t->char('definition_digest', 64);
            $t->dateTime('refreshed_at', 6);
            $t->unique(['market_id', 'day', 'definition_version'], 'metric_latest');
        });

        Schema::create('regional_metric_definitions', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedBigInteger('definition_version');
            $t->char('digest', 64);
            $t->dateTime('created_at', 6);
            $t->unique(['market_id', 'definition_version'], 'metric_definition');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
