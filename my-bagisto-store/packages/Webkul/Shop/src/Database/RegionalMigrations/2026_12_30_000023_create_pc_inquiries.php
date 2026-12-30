<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_inquiries', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('area_id')->nullable()->constrained('service_areas')->restrictOnDelete();
            $t->string('kind', 24);
            $t->string('flow', 32)->nullable();
            $t->string('origin_key', 48);
            $t->string('source', 120);
            $t->string('locale', 16);
            $t->boolean('spam')->default(0);
            $t->dateTime('received_at', 6);
            $t->unsignedInteger('dup_count')->default(0);
            $t->dateTime('last_merged_at', 6)->nullable();
            $t->unsignedInteger('customer_id')->nullable();
            $t->char('guest_proof_hash', 64)->nullable();
            $t->dateTime('guest_expires_at', 6)->nullable();
            $t->string('submission_id', 128)->nullable();
            $t->char('fingerprint', 64);
            $t->text('contact');
            $t->longText('facts');
            $t->string('consent_rev', 80);
            $t->string('catalog_rev', 80)->nullable();
            $t->string('knowledge_rev', 80)->nullable();
            $t->string('stage', 32)->nullable();
            $t->string('status', 32);
            $t->unsignedInteger('assignee_id')->nullable();
            $t->dateTime('first_followed_at', 6)->nullable();
            $t->dateTime('first_quoted_at', 6)->nullable();
            $t->dateTime('deleted_at', 6)->nullable();
            $t->unsignedBigInteger('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['origin_key', 'submission_id'], 'pc_submission');
            $t->index(['market_id', 'status', 'created_at', 'id'], 'pc_inq_desk');
            $t->index(['customer_id', 'market_id', 'created_at'], 'pc_inq_owned');
            $t->index(['market_id', 'fingerprint', 'received_at'], 'pc_inq_dup');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
            $t->foreign('assignee_id')->references('id')->on('admins')->restrictOnDelete();
        });

        Schema::create('pc_inquiry_locks', static function (Blueprint $t) {
            $t->id();
            $t->char('fingerprint', 64);
            $t->dateTime('created_at', 6);
            $t->unique(['fingerprint'], 'pc_inq_mutex');
        });

        Schema::create('pc_inquiry_notices', static function (Blueprint $t) {
            $t->id();
            $t->foreignId('inquiry_id')->constrained('pc_inquiries')->restrictOnDelete();
            $t->uuid('event_id')->unique();
            $t->dateTime('created_at', 6);
            $t->unique(['inquiry_id'], 'pc_inq_notice');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
