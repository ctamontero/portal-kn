<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.28 · «Elementos y Recorridos FTTH»: lo que los técnicos levantan en campo con la app (modo Mapeo): el recorrido GPS, los
 * elementos marcados (mangas, cajas NAP, postes…) y sus archivos KMZ, KML, CSV y PDF guardados en el servidor.
 * No toca la red documentada: la gerencia decide luego si lo agrega a la red.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_surveys', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_s')->default(0);
            $table->unsignedInteger('distance_m')->default(0);
            $table->unsignedInteger('element_count')->default(0);
            $table->json('items')->nullable();     // [{type, code, lat, lng, acc, t}]
            $table->json('track')->nullable();     // [[lat, lng, acc, t], …]
            $table->json('files')->nullable();     // {kmz: ruta, kml: ruta, csv: ruta, pdf: ruta}
            $table->text('notes')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftth_surveys');
    }
};
