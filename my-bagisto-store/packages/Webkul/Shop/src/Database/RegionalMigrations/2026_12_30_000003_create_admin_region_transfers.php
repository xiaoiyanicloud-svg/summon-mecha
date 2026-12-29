<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;

return new class extends Migration
{
    public function up(): void
    {
        Deployment::require(app(RegionRuntime::class)->role === 'deploy');
        Schema::create('admin_switch_tickets', static function (Blueprint $table) {
            $table->id();
            $table->char('digest', 64)->unique();
            $table->char('state_digest', 64)->unique();
            $table->string('issuer', 80);
            $table->uuid('subject')->charset('ascii')->collation('ascii_bin');
            $table->string('audience', 120);
            $table->enum('target_region', ['CN', 'INTL']);
            $table->string('source_market', 48);
            $table->string('target_market', 48);
            $table->string('return_key', 32);
            $table->char('origin_session_hash', 64);
            $table->char('scope_digest', 64);
            $table->unsignedBigInteger('grant_version');
            $table->unsignedBigInteger('generation');
            $table->dateTime('expires_at', 6);
            $table->dateTime('used_at', 6)->nullable();
            $table->dateTime('revoked_at', 6)->nullable();
            $table->index(['expires_at', 'used_at'], 'switch_expiry');
            $table->index(['subject', 'origin_session_hash', 'revoked_at'], 'switch_session');
            $table->foreign('subject')->references('subject')->on('admin_identity_links')->restrictOnDelete();
        });
        Schema::create('admin_region_audits', static function (Blueprint $table) {
            $table->id();
            $table->uuid('event_ref')->unique();
            $table->uuid('subject')->charset('ascii')->collation('ascii_bin');
            $table->string('market_key', 48);
            $table->string('action', 96);
            $table->string('target_type', 48);
            $table->string('target_ref', 96)->nullable();
            $table->string('result', 32);
            $table->string('reason', 64)->nullable();
            $table->uuid('request_id')->index();
            $table->dateTime('occurred_at', 6);
            $table->json('detail');
            $table->index(['subject', 'occurred_at'], 'staff_audit_subject');
            $table->index(['market_key', 'occurred_at'], 'staff_audit_market');
        });
    }

    public function down(): void
    {
        throw new LogicException('停止签发并使未用凭据失效。保留授权历史和审计。');
    }
};
