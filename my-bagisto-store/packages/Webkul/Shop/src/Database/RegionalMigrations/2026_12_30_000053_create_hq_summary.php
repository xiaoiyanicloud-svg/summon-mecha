<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hq_metric_receipts', static function (Blueprint $t) {
            $t->id();
            $t->string('region', 8);
            $t->string('market', 32);
            $t->date('day');
            $t->unsignedBigInteger('definition_version');
            $t->json('payload');
            $t->char('digest', 64);
            $t->dateTime('checked_at', 6);
            $t->dateTime('offline_at', 6)->nullable();
            $t->unique(['region', 'market', 'day', 'definition_version'], 'hq_metric_book');
            $t->index(['day', 'checked_at'], 'hq_metric_date');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
