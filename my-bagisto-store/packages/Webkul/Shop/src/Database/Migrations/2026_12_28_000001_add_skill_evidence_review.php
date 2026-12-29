<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('skill_compatibility_evidence', function (Blueprint $table) {
            $table->json('test_context')->nullable();
            $table->json('independent_review')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('skill_compatibility_evidence', function (Blueprint $table) {
            $table->dropColumn(['test_context', 'independent_review']);
        });
    }
};
