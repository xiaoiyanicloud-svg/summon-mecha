<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (app(\Webkul\Shop\Services\Region\RegionRuntime::class)->region !== 'INTL') {
            throw new LogicException('Partner registry outside its region.');
        }
        Schema::create('regional_partners', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->string('partner_code', 64);
            $table->uuid('legal_ref');
            $table->string('display_name', 200);
            $table->text('profile');
            $table->foreignId('merchant_shop_id')->nullable()->constrained('merchant_shops')->restrictOnDelete();
            $table->uuid('application_ref')->unique();
            $table->uuid('agreement_ref')->nullable();
            foreach (['application_ref', 'agreement_ref'] as $field) {
                $table->foreign($field)->references('ref')->on('partner_evidence')->restrictOnDelete();
            }
            $table->uuid('applicant_ref');
            $table->string('status', 24)->default('pending');
            $table->dateTime('approved_at', 6)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->unsignedBigInteger('row_version')->default(1);
            $table->timestamps(6);
            $table->unique(['market_id', 'partner_code']);
            $table->unique(['market_id', 'legal_ref']);
            $table->unique(['market_id', 'merchant_shop_id']);
            $table->index(['market_id', 'status', 'expires_at']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Retain the local registry and pending reviews.');
    }
};
