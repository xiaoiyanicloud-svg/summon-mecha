<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_device_disputes', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->char('hardware_hash', 64);
            $t->char('evidence_hash', 64);
            $t->string('status', 24);
            $t->dateTime('created_at', 6);
            $t->unique(['hardware_hash'], 'pc_hold_hardware');
        });

        Schema::create('pc_skill_suspensions', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->unsignedInteger('entitlement_id');
            $t->string('reason', 36);
            $t->unsignedInteger('order_item_id');
            $t->dateTime('created_at', 6);
            $t->unique(['market_id', 'entitlement_id'], 'pc_stop_license');
            $t->foreign('entitlement_id')->references('id')->on('skill_entitlements')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
