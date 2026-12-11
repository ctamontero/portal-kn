<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.33 · Brigadas del día (jefe + compañeros) para asignar órdenes a los dos técnicos, y ponche del compañero
 * desde otro teléfono con su PIN personal y una foto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brigades', function (Blueprint $table) {
            $table->id();
            $table->date('work_date');
            $table->string('name', 60);
            $table->foreignId('leader_employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['work_date', 'name']);
        });
        Schema::create('brigade_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brigade_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->unique(['work_date', 'employee_id']);   // un técnico, una brigada por día
        });
        Schema::create('work_order_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['work_order_id', 'employee_id']);
        });
        Schema::table('work_orders', function (Blueprint $table) {
            $table->foreignId('brigade_id')->nullable()->after('assigned_employee_id')->constrained()->nullOnDelete();
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->string('punch_pin')->nullable();
            $table->unsignedTinyInteger('punch_pin_failures')->default(0);
            $table->timestamp('punch_pin_locked_until')->nullable();
        });
        Schema::table('attendance_marks', function (Blueprint $table) {
            $table->foreignId('partner_employee_id')->nullable()->constrained('employees')->nullOnDelete();   // quien prestó su teléfono
        });
    }

    public function down(): void
    {
        Schema::table('attendance_marks', fn (Blueprint $t) => $t->dropConstrainedForeignId('partner_employee_id'));
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn(['punch_pin', 'punch_pin_failures', 'punch_pin_locked_until']));
        Schema::table('work_orders', fn (Blueprint $t) => $t->dropConstrainedForeignId('brigade_id'));
        Schema::dropIfExists('work_order_members');
        Schema::dropIfExists('brigade_members');
        Schema::dropIfExists('brigades');
    }
};
