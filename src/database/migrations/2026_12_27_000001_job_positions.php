<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.47 · Perfiles de puesto (modelo de cada posición): misión, dependencia, funciones, decisiones, indicadores, requisitos,
 * competencias y estilo de trabajo esperado. Se enlazan con la ficha del empleado y con la prueba de selección del puesto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_positions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 160);
            $table->string('area', 120)->nullable();
            $table->string('level', 120)->nullable();
            $table->foreignId('reports_to_id')->nullable()->constrained('job_positions')->nullOnDelete();
            $table->string('version', 20)->default('1.0');
            $table->json('definition');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('job_position_id')->nullable()->after('position_title')->constrained('job_positions')->nullOnDelete();
        });
        Schema::table('recruitment_tests', function (Blueprint $table) {
            $table->foreignId('job_position_id')->nullable()->after('code')->constrained('job_positions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recruitment_tests', fn (Blueprint $t) => $t->dropConstrainedForeignId('job_position_id'));
        Schema::table('employees', fn (Blueprint $t) => $t->dropConstrainedForeignId('job_position_id'));
        Schema::dropIfExists('job_positions');
    }
};
