<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Portal KN 2.9 · Fase 6 — Flotilla.
 * Vehículos y asignación, combustible, mantenimiento y reparaciones, documentos con vencimiento e
 * inspección diaria. Los gastos (combustible y mantenimiento) se aprueban y se ofrecen al SICF-RD.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('kind', 20);
            $table->string('plate', 20)->unique();
            $table->string('brand', 60);
            $table->string('model', 60)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->string('color', 40)->nullable();
            $table->string('vin', 40)->nullable();
            $table->string('fuel_type', 20)->default('gasolina');
            $table->unsignedInteger('odometer_km')->default(0);
            $table->string('status', 20)->default('active');
            $table->foreignId('assigned_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('vehicle_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('from_at');
            $table->timestamp('to_at')->nullable();
            $table->unsignedInteger('odometer_start')->nullable();
            $table->unsignedInteger('odometer_end')->nullable();
            $table->string('note', 500)->nullable();
            $table->index(['vehicle_id', 'from_at']);
        });

        Schema::create('fuel_loads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('loaded_at');
            $table->unsignedInteger('odometer_km');
            $table->decimal('gallons', 8, 3);
            $table->decimal('amount', 12, 2);
            $table->string('station', 120)->nullable();
            $table->string('payment', 20)->default('efectivo');
            $table->string('receipt_path', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->string('sicf_reference', 60)->nullable();
            $table->timestamp('sicf_synced_at')->nullable();
            $table->timestamps();
            $table->index(['vehicle_id', 'loaded_at']);
            $table->index(['status', 'updated_at']);
        });

        Schema::create('maintenance_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('every_km')->nullable();
            $table->unsignedSmallInteger('every_days')->nullable();
            $table->unsignedInteger('last_km')->nullable();
            $table->date('last_date')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('maintenance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('maintenance_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('description', 1000);
            $table->string('workshop', 120)->nullable();
            $table->date('performed_at');
            $table->unsignedInteger('odometer_km')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('payment', 20)->default('efectivo');
            $table->string('invoice_path', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->string('sicf_reference', 60)->nullable();
            $table->timestamp('sicf_synced_at')->nullable();
            $table->timestamps();
            $table->index(['vehicle_id', 'performed_at']);
            $table->index(['status', 'updated_at']);
        });

        Schema::create('fleet_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('number', 60)->nullable();
            $table->date('issued_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->string('file_path', 255)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index('expires_at');
        });

        Schema::create('vehicle_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('inspected_at');
            $table->unsignedInteger('odometer_km');
            $table->json('items');
            $table->boolean('has_issues')->default(false);
            $table->text('notes')->nullable();
            $table->json('photos')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['vehicle_id', 'inspected_at']);
        });
    }

    public function down(): void
    {
        foreach (['vehicle_inspections', 'fleet_documents', 'maintenance_records', 'maintenance_plans', 'fuel_loads', 'vehicle_assignments', 'vehicles'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
