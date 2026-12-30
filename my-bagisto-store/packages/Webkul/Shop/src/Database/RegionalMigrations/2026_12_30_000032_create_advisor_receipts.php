<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advisor_receipts', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('session_id')->constrained('advisor_sessions')->restrictOnDelete();
            $t->unsignedBigInteger('session_version');
            $t->foreignId('inquiry_id')->constrained('pc_inquiries')->restrictOnDelete();
            $t->char('review_digest', 64);
            $t->string('catalog_rev', 80)->nullable();
            $t->unsignedBigInteger('knowledge_rev')->nullable();
            $t->dateTime('received_at', 6);
            $t->unique(['session_id', 'session_version'], 'adv_inquiry_origin');
            $t->unique(['inquiry_id'], 'adv_once_inquiry');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
