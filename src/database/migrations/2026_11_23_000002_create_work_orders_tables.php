<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Portal KN 2.0 · Fase 3
 * Órdenes de trabajo de campo. Los tickets nacen en DomISP; el portal maneja
 * la ejecución (asignación, etapas, tiempos, notas, evidencias, cierre).
 * work_order_events es la historia de cada orden: solo inserción.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_order_types', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 120);
            $table->string('domisp_type', 40)->nullable()->unique();
            $table->boolean('domisp_closable')->default(false);
            $table->unsignedInteger('sla_minutes')->default(1440);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('work_orders', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('work_order_type_id')->constrained()->restrictOnDelete();
            $table->string('source', 20)->default('domisp');
            $table->unsignedBigInteger('domisp_order_id')->nullable()->unique();
            $table->string('domisp_status', 60)->nullable();
            $table->string('nic', 60)->nullable()->index();
            $table->string('client_name', 190)->nullable();
            $table->string('client_phone', 60)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('zone', 120)->nullable();
            $table->string('plan_name', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('location_reference', 255)->nullable();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->string('priority', 10)->default('normal');
            $table->foreignId('assigned_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('due_at')->nullable()->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('resolution')->nullable();
            $table->date('postponed_until')->nullable();
            $table->string('postpone_reason', 500)->nullable();
            $table->string('remote_close_state', 20)->nullable()->index();
            $table->string('remote_close_error', 1000)->nullable();
            $table->timestamp('remote_synced_at')->nullable();
            $table->json('remote_payload')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['assigned_employee_id', 'status']);
        });

        Schema::create('work_order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 40);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->text('comment')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['work_order_id', 'id']);
        });

        Schema::create('work_order_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('path', 255);
            $table->string('original_name', 190);
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->string('caption', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('domisp_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('trigger', 20);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('received')->default(0);
            $table->unsignedInteger('imported')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('closed_remotely')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->string('message', 1000)->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domisp_sync_runs');
        Schema::dropIfExists('work_order_evidence');
        Schema::dropIfExists('work_order_events');
        Schema::dropIfExists('work_orders');
        Schema::dropIfExists('work_order_types');
    }
};
