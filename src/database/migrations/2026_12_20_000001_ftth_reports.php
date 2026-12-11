<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.38 · Reporte FTTH del técnico: desde la factibilidad en la app, el técnico documenta una NAP existente (puertos, daños,
 * potencia, ubicación real, nombre) o una NAP nueva; el administrador lo verifica, lo corrige y lo incorpora al mapa FTTH.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_reports', function (Blueprint $table) {
            $table->id();
            $table->string('client_uuid', 64)->nullable()->unique();          // envío sin conexión: no se duplica
            $table->string('kind', 10);                                        // update | new
            $table->foreignId('ftth_element_id')->nullable()->constrained('ftth_elements')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('nap_name', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedSmallInteger('gps_accuracy_m')->nullable();
            $table->unsignedSmallInteger('total_ports')->nullable();
            $table->unsignedSmallInteger('free_ports')->nullable();
            $table->json('ports')->nullable();                                 // puerto → free | occupied | damaged
            $table->string('splitter', 20)->nullable();
            $table->json('damage')->nullable();                                // códigos de daño
            $table->string('damage_notes', 500)->nullable();
            $table->decimal('power_dbm', 5, 2)->nullable();
            $table->string('power_level', 10)->nullable();                     // alta | buena | limite | baja
            $table->string('feed_hint', 190)->nullable();                      // de dónde parece venir la fibra
            $table->string('notes', 1000)->nullable();
            $table->string('photo_path')->nullable();
            $table->string('status', 10)->default('pending');                  // pending | approved | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignId('result_element_id')->nullable()->constrained('ftth_elements')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->string('condition', 20)->nullable();          // null/good | damaged
            $table->string('condition_notes', 500)->nullable();
            $table->decimal('power_dbm', 5, 2)->nullable();
            $table->string('power_level', 10)->nullable();
            $table->timestamp('power_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ftth_elements', fn (Blueprint $t) => $t->dropColumn(['condition', 'condition_notes', 'power_dbm', 'power_level', 'power_at']));
        Schema::dropIfExists('ftth_reports');
    }
};
