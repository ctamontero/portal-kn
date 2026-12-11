<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.34 · Encuesta de satisfacción al cerrar la orden (la secretaría llama al cliente): preguntas cerradas (sí/no y de 1 pésimo
 * a 5 excelente), puntuación del técnico, resultado en el comentario del cierre del ticket en DomISP y en las métricas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_surveys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('on_time');                       // ¿llegó en el tiempo acordado?
            $table->unsignedTinyInteger('treatment');         // trato 1–5
            $table->unsignedTinyInteger('cleanliness');       // limpieza y orden 1–5
            $table->boolean('explained');                     // ¿le explicó lo que hizo?
            $table->boolean('working');                       // ¿el servicio quedó funcionando?
            $table->string('comment', 1000)->nullable();
            $table->decimal('score', 3, 2);                   // 1.00 – 5.00
            $table->foreignId('surveyed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('work_orders', function (Blueprint $table) {
            $table->string('survey_status', 12)->nullable();          // pending, done, no_answer, refused, skipped
            $table->unsignedTinyInteger('survey_attempts')->default(0);
            $table->index('survey_status');
        });
        Schema::table('order_settings', function (Blueprint $table) {
            $table->boolean('survey_enabled')->default(true);
            $table->unsignedSmallInteger('survey_close_hours')->default(24);   // sin encuesta en ese plazo: se cierra en DomISP sin ella
        });
    }

    public function down(): void
    {
        Schema::table('order_settings', fn (Blueprint $t) => $t->dropColumn(['survey_enabled', 'survey_close_hours']));
        Schema::table('work_orders', function (Blueprint $t) {
            $t->dropIndex(['survey_status']);
            $t->dropColumn(['survey_status', 'survey_attempts']);
        });
        Schema::dropIfExists('order_surveys');
    }
};
