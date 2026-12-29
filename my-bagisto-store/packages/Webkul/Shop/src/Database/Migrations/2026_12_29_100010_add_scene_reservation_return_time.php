<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scene_reservations', function (Blueprint $table) {
            $table->dateTime('returned_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('scene_reservations')->whereNotNull('returned_at')->exists()) {
            throw new RuntimeException('已记录逐台返库，请保留历史字段并仅回退应用。');
        }
        Schema::table('scene_reservations', fn (Blueprint $table) => $table->dropColumn('returned_at'));
    }
};
