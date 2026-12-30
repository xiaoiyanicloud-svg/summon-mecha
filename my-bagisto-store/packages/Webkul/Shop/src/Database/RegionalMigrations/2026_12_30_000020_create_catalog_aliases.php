<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_url_aliases', static function (Blueprint $table) {
            $table->id();
            $table->string('locale', 16);
            $table->string('path', 255);
            $table->foreignId('link_id')->constrained('local_catalog_links')->restrictOnDelete();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('canonical_path', 255)->nullable();
            $table->string('status', 20);
            $table->unsignedBigInteger('revision');
            $table->uuid('approval_ref');
            $table->char('digest', 64);
            $table->dateTime('valid_until');
            $table->dateTime('updated_at', 6);
            $table->unique(['locale', 'path']);
            $table->index(['link_id', 'locale', 'status']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Withdraw the public manifest and preserve canonical history.');
    }
};
