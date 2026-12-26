<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.48 · Inducción: cursos (paquetes con lecciones, videos, simulaciones y quiz), inscripciones con automarcador de nivel,
 * intentos de quiz y la evaluación práctica en campo, que queda en la ficha del empleado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('training_courses', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30);
            $table->string('version', 20);
            $table->string('title', 200);
            $table->string('kind', 12)->default('general');   // general | position
            $table->foreignId('job_position_id')->nullable()->constrained('job_positions')->nullOnDelete();
            $table->json('definition');
            $table->string('media_dir', 190);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['code', 'version']);
        });
        Schema::create('training_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('training_courses')->cascadeOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 12)->default('asignado');   // asignado | en_curso | aprobado
            $table->json('progress')->nullable();
            $table->unsignedTinyInteger('score')->default(0);
            $table->string('level', 30)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'course_id']);
        });
        Schema::create('training_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('training_enrollments')->cascadeOnDelete();
            $table->string('scope', 40);   // id de la lección o «final»
            $table->json('questions');   // orden de preguntas y de opciones entregado
            $table->json('answers')->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->boolean('passed')->default(false);
            $table->boolean('critical_fail')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['enrollment_id', 'scope']);
        });
        Schema::create('training_field_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->nullable()->constrained('training_courses')->nullOnDelete();
            $table->json('template');
            $table->json('results')->nullable();
            $table->text('notes')->nullable();
            $table->string('place', 190)->nullable();
            $table->string('order_ref', 60)->nullable();
            $table->unsignedTinyInteger('score')->nullable();
            $table->string('decision', 20)->nullable();   // apto | observaciones | no_apto
            $table->string('status', 10)->default('draft');   // draft | final
            $table->foreignId('evaluator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('held_on')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_field_evaluations');
        Schema::dropIfExists('training_attempts');
        Schema::dropIfExists('training_enrollments');
        Schema::dropIfExists('training_courses');
    }
};
