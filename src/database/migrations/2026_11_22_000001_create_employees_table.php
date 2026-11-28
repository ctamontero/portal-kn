<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Portal KN 2.0 · Fase 2
 * Ficha operativa del empleado. Decisión (21/11/2026): los datos de nómina
 * (salario, cuentas bancarias, TSS) viven solo en el SICF-RD; aquí no se guardan.
 * El enlace entre sistemas es la cédula (document_number) y sicf_employee_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->nullable()->unique();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('document_type', 20)->default('cedula');
            $table->string('document_number', 30)->nullable()->unique();
            $table->string('phone', 30)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('position_title', 120)->nullable();
            $table->string('department', 120)->nullable();
            $table->date('hire_date')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->date('termination_date')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('legacy_employee_id')->nullable()->unique();
            $table->unsignedBigInteger('sicf_employee_id')->nullable()->unique();
            $table->timestamp('sicf_linked_at')->nullable();
            $table->timestamps();
            $table->index(['last_name', 'first_name']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->unique()->after('sicf_employee_id')
                ->constrained('employees')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('employee_id');
        });
        Schema::dropIfExists('employees');
    }
};
