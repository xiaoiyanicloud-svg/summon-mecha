<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_gateway_dispatches', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained('payment_attempts')->restrictOnDelete();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('operation', 16);
            $t->string('status', 24);
            $t->json('payload');
            $t->char('digest', 64);
            $t->dateTime('next_at', 6);
            $t->uuid('lease_ref')->nullable();
            $t->dateTime('lease_until', 6)->nullable();
            $t->unsignedInteger('tries')->default(0);
            $t->string('last_error', 48)->nullable();
            $t->dateTime('updated_at', 6);
            $t->dateTime('created_at', 6);
            $t->unique(['attempt_id'], 'pay_dispatch_once');
            $t->index(['status', 'next_at'], 'pay_dispatch_poll');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
