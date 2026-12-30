<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pc_service_tickets', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('area_id')->constrained('service_areas')->restrictOnDelete();
            $t->unsignedInteger('customer_id');
            $t->foreignId('project_id')->nullable()->constrained('scene_projects')->restrictOnDelete();
            $t->foreignId('scene_ticket_id')->nullable()->constrained('scene_service_tickets')->restrictOnDelete();
            $t->foreignId('claim_id')->nullable()->constrained('pc_device_claims')->restrictOnDelete();
            $t->uuid('subject_ref');
            $t->string('purpose', 32);
            $t->text('description');
            $t->dateTime('requested_time', 6)->nullable();
            $t->json('evidence');
            $t->string('status', 24);
            $t->unsignedBigInteger('version')->default(1);
            $t->text('resolution')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['scene_ticket_id'], 'service_scene_origin');
            $t->index(['market_id', 'customer_id', 'id'], 'service_customer');
            $t->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });

        Schema::create('pc_service_staff', static function (Blueprint $t) {
            $t->id();
            $t->uuid('staff_ref')->unique();
            $t->dateTime('created_at', 6);
        });

        Schema::create('service_assignments', static function (Blueprint $t) {
            $t->id();
            $t->uuid('ref')->unique();
            $t->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $t->foreignId('project_id')->nullable()->constrained('scene_projects')->restrictOnDelete();
            $t->foreignId('task_id')->nullable()->constrained('scene_project_tasks')->restrictOnDelete();
            $t->foreignId('ticket_id')->nullable()->constrained('pc_service_tickets')->restrictOnDelete();
            $t->foreignId('capability_id')->constrained('partner_capabilities')->restrictOnDelete();
            $t->uuid('assignee_ref');
            $t->dateTime('starts_at', 6);
            $t->dateTime('ends_at', 6);
            $t->string('timezone', 64);
            $t->string('status', 24);
            $t->unsignedBigInteger('revision');
            $t->char('active_key', 64)->nullable();
            $t->json('plan');
            $t->json('evidence')->nullable();
            $t->uuid('created_by');
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['task_id', 'revision'], 'assignment_task_revision');
            $t->unique(['ticket_id', 'revision'], 'assignment_ticket_revision');
            $t->unique(['active_key'], 'assignment_active');
            $t->index(['capability_id', 'status', 'starts_at'], 'dispatch_capacity');
            $t->index(['assignee_ref', 'status', 'starts_at'], 'dispatch_staff');
        });
    }

    public function down(): void
    {
        throw new LogicException('Disable new writes and retain existing records.');
    }
};
