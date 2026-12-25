<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.46 · Entrevista estructurada después de la evaluación, y perfil de estilo de trabajo que se guarda en la ficha del empleado
 * con su verificación y seguimiento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_interviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->unique()->constrained('recruitment_assessments')->cascadeOnDelete();
            $table->string('status', 10)->default('draft');      // draft | final
            $table->timestamp('held_at')->nullable();
            $table->string('interviewers', 300)->nullable();
            $table->json('ratings')->nullable();                 // competencia => 1..5
            $table->json('notes')->nullable();                   // competencia|alertas|práctico|general => texto
            $table->json('observed')->nullable();                // índices de conductas de estilo marcadas
            $table->decimal('score', 5, 2)->nullable();          // 0–100
            $table->string('decision', 12)->nullable();          // recomendado | reservas | no
            $table->text('decision_notes')->nullable();
            $table->boolean('references_checked')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });

        Schema::create('work_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('candidate_id')->nullable()->constrained('recruitment_candidates')->nullOnDelete();
            $table->foreignId('assessment_id')->nullable()->constrained('recruitment_assessments')->nullOnDelete();
            $table->string('source', 12)->default('seleccion');    // seleccion | seguimiento
            $table->string('model', 10)->default('DISC');
            $table->json('scores');
            $table->char('primary_style', 1)->nullable();
            $table->char('secondary_style', 1)->nullable();
            $table->string('label', 200);
            $table->json('detail')->nullable();                   // fuentes, puntajes de evaluación y entrevista, decisión
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('verification', 12)->default('pending'); // pending | confirmed | adjusted
            $table->char('verified_style', 1)->nullable();
            $table->text('verification_notes')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->index(['employee_id', 'created_at']);
        });

        Schema::create('work_profile_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_profile_id')->constrained('work_profiles')->cascadeOnDelete();
            $table->char('observed_style', 1)->nullable();
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_profile_notes');
        Schema::dropIfExists('work_profiles');
        Schema::dropIfExists('recruitment_interviews');
    }
};
