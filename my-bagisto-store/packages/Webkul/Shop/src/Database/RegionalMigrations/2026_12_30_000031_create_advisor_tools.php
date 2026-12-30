<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advisor_tool_policies', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->string('role_key', 80);
            $t->string('tool', 32);
            $t->string('action', 32);
            $t->boolean('allowed')->default(0);
            $t->json('scope');
            $t->unsignedBigInteger('policy_version');
            $t->dateTime('expires_at', 6);
            $t->string('reason', 160);
            $t->uuid('author_ref');
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['market_id', 'role_key', 'tool', 'action'], 'advisor_rule');
        });

        Schema::create('advisor_policy_history', static function (Blueprint $t) {
            $t->id();
            $t->uuid('policy_ref');
            $t->unsignedBigInteger('policy_version');
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->json('scope');
            $t->boolean('allowed');
            $t->uuid('actor_ref');
            $t->string('reason', 160);
            $t->dateTime('occurred_at', 6);
            $t->unique(['policy_ref', 'policy_version'], 'advisor_rule_hist');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
