<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_order_cancellations', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('context_id')->constrained('pc_order_contexts')->restrictOnDelete();
            $t->string('status', 24);
            $t->text('reason');
            $t->dateTime('created_at', 6);
            $t->dateTime('released_at', 6)->nullable();
            $t->unique(['context_id'], 'pc_cancel_receipt');
            $t->index(['status', 'id'], 'pc_cancel_state');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
