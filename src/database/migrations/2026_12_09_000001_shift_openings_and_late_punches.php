<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.22 · Apertura de turno: la secretaría hala los ponches del ponchador (por la red o con el archivo) y pasa lista
 * (presente con su hora de entrada, o ausente). Si un técnico poncha tarde, o después del pase de lista, queda un
 * aviso con bandera roja (hora y ubicación del ponche) que se le muestra hasta que lo lea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->string('clock_ip', 45)->nullable()->after('tolerance_minutes');
            $table->unsignedInteger('clock_port')->default(4370)->after('clock_ip');
            $table->string('clock_protocol', 3)->default('udp')->after('clock_port');
            $table->unsignedInteger('clock_comm_key')->nullable()->after('clock_protocol');
        });

        Schema::create('shift_openings', function (Blueprint $table) {
            $table->id();
            $table->date('shift_date')->unique();
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('opened_at');
            $table->timestamp('roll_taken_at')->nullable();
            $table->foreignId('roll_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('clock_pulled_at')->nullable();
            $table->string('clock_result', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('shift_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shift_opening_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('status', 10);   // present | absent
            $table->dateTime('entry_at')->nullable();
            $table->foreignId('attendance_mark_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique(['shift_opening_id', 'employee_id']);
        });

        Schema::create('late_punch_warnings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('attendance_mark_id')->unique()->constrained()->restrictOnDelete();
            $table->date('shift_date');
            $table->dateTime('punched_at');
            $table->string('source', 10);
            $table->boolean('late')->default(false);
            $table->unsignedInteger('late_minutes')->default(0);
            $table->boolean('after_roll')->default(false);
            $table->timestamp('roll_at')->nullable();
            $table->string('roll_status', 10)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->string('place', 120)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'shift_date']);
            $table->index(['user_id', 'acknowledged_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('late_punch_warnings');
        Schema::dropIfExists('shift_attendance');
        Schema::dropIfExists('shift_openings');
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->dropColumn(['clock_ip', 'clock_port', 'clock_protocol', 'clock_comm_key']);
        });
    }
};
