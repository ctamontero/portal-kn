<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Portal KN 2.7 · Fase 5 — Asistencia y desempeño.
 * Marcajes (app, portal, reloj biométrico o manual), horarios, feriados y configuración de la oficina.
 * Los marcajes no se borran: se anulan con motivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_settings', function (Blueprint $table) {
            $table->id();
            $table->string('office_name', 120)->default('Oficina principal');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('radius_m')->default(100);
            $table->unsignedInteger('max_accuracy_m')->default(100);
            $table->text('office_networks')->nullable();
            $table->unsignedSmallInteger('tolerance_minutes')->default(10);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->json('days');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name', 120);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('work_schedule_id')->nullable()->after('department')->constrained()->nullOnDelete();
            $table->string('attendance_code', 20)->nullable()->unique()->after('work_schedule_id');
        });

        Schema::create('attendance_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 8);
            $table->dateTime('marked_at');
            $table->string('source', 10);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('accuracy_m')->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('import_id')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['employee_id', 'marked_at']);
            $table->index('marked_at');
        });

        Schema::create('attendance_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_name', 190);
            $table->char('sha256', 64);
            $table->unsignedInteger('lines')->default(0);
            $table->unsignedInteger('imported')->default(0);
            $table->unsignedInteger('duplicates')->default(0);
            $table->json('unknown_codes')->nullable();
            $table->unsignedInteger('invalid')->default(0);
            $table->timestamp('created_at')->nullable();
        });

        // Horario por omisión (editable en Personal → Asistencia → Configuración).
        DB::table('work_schedules')->insert([
            'name' => 'General', 'is_default' => true, 'created_at' => now(), 'updated_at' => now(),
            'days' => json_encode([
                '1' => ['start' => '08:00', 'end' => '17:00'], '2' => ['start' => '08:00', 'end' => '17:00'],
                '3' => ['start' => '08:00', 'end' => '17:00'], '4' => ['start' => '08:00', 'end' => '17:00'],
                '5' => ['start' => '08:00', 'end' => '17:00'], '6' => ['start' => '08:00', 'end' => '12:00'],
            ]),
        ]);
        DB::table('attendance_settings')->insert(['created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_imports');
        Schema::dropIfExists('attendance_marks');
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('work_schedule_id');
            $table->dropUnique(['attendance_code']);
            $table->dropColumn('attendance_code');
        });
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('work_schedules');
        Schema::dropIfExists('attendance_settings');
    }
};
