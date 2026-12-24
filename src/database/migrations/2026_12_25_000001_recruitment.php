<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.45 · Selección de personal: banco de pruebas con versiones, candidatos y evaluaciones (digital o en papel).
 * La versión publicada no se modifica: cada evaluación queda ligada a la versión exacta y a su huella SHA-256.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_tests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 200);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('recruitment_test_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('test_id')->constrained('recruitment_tests')->cascadeOnDelete();
            $table->string('version', 20);
            $table->string('status', 10)->default('draft');   // draft | published | retired
            $table->json('definition');
            $table->string('sha256', 64)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['test_id', 'version']);
        });

        Schema::create('recruitment_candidates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('code', 6)->nullable()->index();
            $table->string('position', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 190)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('recruitment_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('candidate_id')->constrained('recruitment_candidates')->cascadeOnDelete();
            $table->foreignId('test_version_id')->constrained('recruitment_test_versions');
            $table->string('version_sha256', 64);
            $table->string('mode', 10)->default('digital');      // digital | paper
            $table->string('token', 48)->unique();
            $table->string('status', 12)->default('created');    // created | started | submitted | expired | cancelled
            $table->json('layout');                               // orden aleatorio: [{id, opts:[claves originales]}]
            $table->unsignedSmallInteger('time_limit_minutes')->default(45);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->json('answers')->nullable();                  // id => clave original | '' | MULTI
            $table->json('result')->nullable();
            $table->decimal('total', 6, 2)->nullable();
            $table->string('channel', 10)->nullable();            // local | relay | paper
            $table->json('events')->nullable();                   // salidas de la página, IP, navegador
            $table->string('relay_state', 10)->nullable();        // pending | pushed | collected
            $table->timestamp('relay_synced_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'relay_state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruitment_assessments');
        Schema::dropIfExists('recruitment_candidates');
        Schema::dropIfExists('recruitment_test_versions');
        Schema::dropIfExists('recruitment_tests');
    }
};
