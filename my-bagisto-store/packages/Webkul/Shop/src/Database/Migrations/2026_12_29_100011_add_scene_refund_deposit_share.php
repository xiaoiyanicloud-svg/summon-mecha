<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scene_commercial_records', function (Blueprint $table) {
            $table->unsignedBigInteger('deposit_minor')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('scene_commercial_records')->whereNotNull('deposit_minor')->exists()) {
            throw new RuntimeException('已记录退押分项，请保留历史字段并仅回退应用。');
        }
        Schema::table('scene_commercial_records', fn (Blueprint $table) => $table->dropColumn('deposit_minor'));
    }
};
