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
        Schema::create('admin_switch_sessions', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->uuid('subject')->charset('ascii')->collation('ascii_bin');
            $table->enum('direction', ['issued', 'received']);
            $table->char('ticket_digest', 64)->nullable()->unique();
            $table->char('session_hash', 64);
            $table->string('market_key', 48);
            $table->unsignedBigInteger('source_version');
            $table->unsignedBigInteger('local_version');
            $table->dateTime('expires_at', 6);
            $table->dateTime('activated_at', 6)->nullable();
            $table->dateTime('revoked_at', 6)->nullable();
            $table->uuid('revoke_event')->nullable()->unique();
            $table->string('revoke_reason', 32)->nullable();
            $table->dateTime('notified_at', 6)->nullable();
            $table->index(['direction', 'notified_at', 'revoked_at'], 'admin_lease_notify');
            $table->index(['subject', 'session_hash', 'revoked_at'], 'admin_lease_session');
            $table->index(['direction', 'expires_at'], 'admin_lease_expiry');
            $table->foreign('subject')->references('subject')->on('admin_identity_links')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('关闭接续与交换，保留消耗证据和撤权记录。');
    }
};
