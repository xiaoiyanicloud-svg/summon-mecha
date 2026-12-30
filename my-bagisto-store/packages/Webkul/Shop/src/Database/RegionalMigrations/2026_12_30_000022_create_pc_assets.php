<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_asset_scopes', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->string('kind', 32);
            $t->unsignedBigInteger('record_id');
            $t->foreignId('area_id')->nullable()->constrained('service_areas')->restrictOnDelete();
            $t->dateTime('updated_at', 6);
            $t->unique(['market_id', 'customer_id', 'kind', 'record_id'], 'pc_owner_asset');
            $t->index(['customer_id', 'kind', 'record_id']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
