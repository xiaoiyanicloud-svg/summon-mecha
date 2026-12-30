<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiry_followups', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('pc_inquiries')->restrictOnDelete();
            $t->unsignedBigInteger('seq');
            $t->unsignedInteger('actor_id');
            $t->uuid('actor_ref');
            $t->uuid('owner_ref')->nullable();
            $t->string('from_status', 24);
            $t->string('to_status', 24);
            $t->string('from_stage', 32)->nullable();
            $t->string('to_stage', 32)->nullable();
            $t->string('reason', 48)->nullable();
            $t->text('note')->nullable();
            $t->text('reply')->nullable();
            $t->dateTime('occurred_at', 6);
            $t->uuid('event_id')->unique();
            $t->unique(['inquiry_id', 'seq'], 'pc_follow_seq');
            $t->index(['actor_id', 'occurred_at'], 'pc_follow_actor');
            $t->foreign('actor_id')->references('id')->on('admins')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
