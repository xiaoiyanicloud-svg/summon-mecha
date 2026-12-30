<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offer_price_reviews', function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->foreignId('offer_id')->constrained('market_offers')->restrictOnDelete();
            $table->foreignId('source_id')->constrained('market_supply_sources')->restrictOnDelete();
            $table->unsignedBigInteger('binding_version');
            $table->uuid('prepared_by');
            $table->json('payload');
            $table->char('digest', 64);
            $table->string('status', 20);
            $table->timestamps(6);
            $table->index(['market_id', 'offer_id', 'status', 'id'], 'pc_price_queue');
        });
        Schema::create('offer_prices', function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('offer_id')->constrained('market_offers')->restrictOnDelete();
            $table->foreignId('review_id')->unique()->constrained('offer_price_reviews')->restrictOnDelete();
            $table->foreignId('source_id')->constrained('market_supply_sources')->restrictOnDelete();
            $table->unsignedBigInteger('binding_version');
            $table->unsignedBigInteger('version');
            $table->string('tier', 32);
            $table->string('kind', 20);
            $table->char('currency', 3);
            $table->unsignedTinyInteger('exponent');
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->unsignedBigInteger('deposit_minor')->nullable();
            $table->string('unit', 20);
            $table->string('tax_mode', 20);
            $table->unsignedInteger('tax_bps')->nullable();
            $table->json('terms');
            $table->uuid('terms_ref');
            $table->dateTime('valid_from', 6);
            $table->dateTime('valid_to', 6)->nullable();
            $table->unsignedInteger('approved_by');
            $table->foreign('approved_by')->references('id')->on('admins')->restrictOnDelete();
            $table->string('state', 20);
            $table->timestamps(6);
            $table->unique(['offer_id', 'tier', 'version'], 'pc_price_rev');
            $table->index(['offer_id', 'tier', 'state', 'valid_from', 'valid_to'], 'pc_price_interval');
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain approved prices and reviews for existing quotes. Disable new pricing by market.');
    }
};
