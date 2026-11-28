<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Portal KN 2.0 · Fase 3
 * Configuración de integraciones externas (DomISP). La clave se guarda cifrada
 * con la APP_KEY del portal; nunca en texto plano ni en el código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->boolean('is_enabled')->default(false);
            $table->json('config')->nullable();
            $table->text('secret')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->unsignedBigInteger('domisp_staff_id')->nullable()->unique()->after('sicf_linked_at');
            $table->string('domisp_staff_name', 190)->nullable()->after('domisp_staff_id');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['domisp_staff_id']);
            $table->dropColumn(['domisp_staff_id', 'domisp_staff_name']);
        });
        Schema::dropIfExists('integration_settings');
    }
};
