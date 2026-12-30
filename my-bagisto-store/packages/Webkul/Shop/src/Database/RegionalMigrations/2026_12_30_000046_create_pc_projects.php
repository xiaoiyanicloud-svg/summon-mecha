<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_market_terms', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('project_id')->constrained('scene_projects')->restrictOnDelete();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('area_id')->constrained('service_areas')->restrictOnDelete();
            $t->string('locale', 16);
            $t->foreignId('quote_id')->constrained('scene_quotes')->restrictOnDelete();
            $t->char('terms_hash', 64);
            $t->unsignedBigInteger('policy_rev');
            $t->string('currency', 3);
            $t->unsignedInteger('exponent');
            $t->json('snapshot');
            $t->dateTime('created_at', 6);
            $t->unique(['project_id'], 'pc_one_project');
            $t->unique(['quote_id'], 'pc_one_conversion');
            $t->index(['market_id', 'area_id', 'created_at'], 'pc_project_area');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
