<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.40 · Troncales (feeder): cuántas hay y cuántos hilos tiene cada una (ajustes del mapa); cada tramo
 * de fibra troncal indica a qué troncal pertenece. Calle de cada elemento para ver el mapa por calle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_settings', function (Blueprint $table) {
            $table->json('feeders')->nullable()->after('nearby_radius_m');   // [{no, name, strands}]
        });
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->unsignedTinyInteger('feeder_no')->nullable()->after('network_level');
            $table->string('street', 160)->nullable()->after('address')->index();
        });
    }

    public function down(): void
    {
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->dropIndex(['street']);
            $table->dropColumn(['feeder_no', 'street']);
        });
        Schema::table('ftth_settings', fn (Blueprint $table) => $table->dropColumn('feeders'));
    }
};
