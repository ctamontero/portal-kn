<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.25 · Documentación de la red FTTH: despliegues (proyectos), hilos de cada cable con su código de colores,
 * empalmes en cajas/mufas/ODF, fotos de cada elemento, postes por donde pasa cada fibra y sus extremos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_projects', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->nullable()->unique();
            $table->string('name', 190);
            $table->string('zone', 190)->nullable();
            $table->string('status', 12)->default('building');   // planned | building | done
            $table->date('started_on')->nullable();
            $table->date('finished_on')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->foreignId('ftth_project_id')->nullable()->after('ftth_layer_id')->constrained('ftth_projects')->nullOnDelete();
            $table->json('poles')->nullable()->after('geometry');                 // postes por donde pasa la fibra, en orden
            $table->foreignId('from_element_id')->nullable()->after('parent_id')->constrained('ftth_elements')->nullOnDelete();
            $table->foreignId('to_element_id')->nullable()->after('from_element_id')->constrained('ftth_elements')->nullOnDelete();
            $table->unsignedSmallInteger('gps_accuracy_m')->nullable()->after('longitude');
            $table->string('captured_with', 10)->nullable()->after('gps_accuracy_m');   // gps | mapa | kml
        });

        Schema::create('ftth_strands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cable_id')->constrained('ftth_elements')->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->unsignedSmallInteger('tube');
            $table->string('status', 12)->default('free');   // free | used | reserved | damaged
            $table->string('destination', 190)->nullable();
            $table->string('notes', 255)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['cable_id', 'number']);
        });

        Schema::create('ftth_splices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ftth_element_id')->constrained('ftth_elements')->cascadeOnDelete();   // caja, mufa, ODF o NAP
            $table->string('kind', 12)->default('fusion');   // fusion | mecanico | conector | splitter
            $table->foreignId('in_cable_id')->nullable()->constrained('ftth_elements')->nullOnDelete();
            $table->unsignedSmallInteger('in_strand')->nullable();
            $table->foreignId('out_cable_id')->nullable()->constrained('ftth_elements')->nullOnDelete();
            $table->unsignedSmallInteger('out_strand')->nullable();
            $table->unsignedSmallInteger('tray')->nullable();
            $table->decimal('loss_db', 4, 2)->nullable();
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ftth_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ftth_element_id')->constrained('ftth_elements')->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('caption', 190)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftth_photos');
        Schema::dropIfExists('ftth_splices');
        Schema::dropIfExists('ftth_strands');
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ftth_project_id');
            $table->dropConstrainedForeignId('from_element_id');
            $table->dropConstrainedForeignId('to_element_id');
            $table->dropColumn(['poles', 'gps_accuracy_m', 'captured_with']);
        });
        Schema::dropIfExists('ftth_projects');
    }
};
