<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.10 · Mapa FTTH: capas, elementos de la red (OLT, NAP, mufas, postes, rutas de fibra, zonas de cobertura),
 * puertos de las NAP con el cliente conectado, importaciones de Google Earth (KML/KMZ) y ajustes del mapa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_settings', function (Blueprint $table) {
            $table->id();
            $table->decimal('center_lat', 10, 7)->default(18.4500000);
            $table->decimal('center_lng', 10, 7)->default(-69.6800000);
            $table->unsignedTinyInteger('zoom')->default(13);
            $table->unsignedInteger('default_service_radius_m')->default(250);
            $table->unsignedInteger('nearby_radius_m')->default(500);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ftth_layers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160)->unique();
            $table->string('color', 9)->default('#008dd4');
            $table->boolean('visible')->default(true);
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('ftth_elements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ftth_layer_id')->nullable()->constrained('ftth_layers')->nullOnDelete();
            $table->string('type', 20)->index();
            $table->string('code', 80)->nullable()->unique();
            $table->string('name', 190)->nullable();
            $table->string('geometry_type', 12);
            $table->json('geometry');
            // Punto (o centro de líneas y zonas) para búsquedas de cercanía
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('min_lat', 10, 7)->nullable();
            $table->decimal('max_lat', 10, 7)->nullable();
            $table->decimal('min_lng', 10, 7)->nullable();
            $table->decimal('max_lng', 10, 7)->nullable();
            $table->string('color', 9)->nullable();
            $table->string('status', 12)->default('active')->index();
            $table->unsignedSmallInteger('total_ports')->nullable();
            $table->unsignedSmallInteger('reserved_ports')->default(0);
            $table->string('splitter', 40)->nullable();
            $table->unsignedInteger('service_radius_m')->nullable();
            $table->unsignedInteger('length_m')->nullable();
            $table->string('address', 500)->nullable();
            $table->text('notes')->nullable();
            $table->char('source_fingerprint', 64)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['latitude', 'longitude']);
        });

        Schema::create('ftth_ports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ftth_element_id')->constrained('ftth_elements')->cascadeOnDelete();
            $table->unsignedSmallInteger('port');
            // «nap-puerto» mientras el puerto está ocupado: impide dos clientes en el mismo puerto
            $table->string('active_key', 40)->nullable()->unique();
            $table->string('nic', 60)->nullable()->index();
            $table->string('client_name', 190)->nullable();
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->string('status', 12)->default('active');
            $table->string('notes', 500)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('release_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['ftth_element_id', 'status']);
        });

        Schema::create('ftth_imports', function (Blueprint $table) {
            $table->id();
            $table->string('file_name', 255);
            $table->foreignId('ftth_layer_id')->nullable()->constrained('ftth_layers')->nullOnDelete();
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->json('summary')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ftth_imports');
        Schema::dropIfExists('ftth_ports');
        Schema::dropIfExists('ftth_elements');
        Schema::dropIfExists('ftth_layers');
        Schema::dropIfExists('ftth_settings');
    }
};
