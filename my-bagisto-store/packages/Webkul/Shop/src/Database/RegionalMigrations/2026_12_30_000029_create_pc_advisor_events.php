<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advisor_interactions', static function (Blueprint $t) {
            $t->id();
            $t->uuid('event_ref')->unique();
            $t->foreignId('session_id')->constrained('advisor_sessions')->restrictOnDelete();
            $t->string('event', 32);
            $t->string('entry', 32);
            $t->string('flow', 32);
            $t->uuid('card_ref')->nullable();
            $t->char('intent_hash', 64);
            $t->dateTime('occurred_at', 6);
            $t->dateTime('received_at', 6);
            $t->index(['session_id', 'event', 'occurred_at'], 'advisor_event_time');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
