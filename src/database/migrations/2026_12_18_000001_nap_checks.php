<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.35 · Actualizar la caja NAP al cerrar la orden: el técnico confirma qué puertos ve libres, ocupados o dañados (y lo que
 * se permita en Configuraciones). Lo que no coincide con lo registrado queda para que la oficina lo revise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ftth_nap_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ftth_element_id')->constrained('ftth_elements')->cascadeOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('reported_ports')->nullable();        // puerto → free | occupied | damaged
            $table->unsignedSmallInteger('free_count')->default(0);
            $table->unsignedSmallInteger('occupied_count')->default(0);
            $table->unsignedSmallInteger('damaged_count')->default(0);
            $table->string('condition', 20)->nullable();       // good | damaged | open | wet
            $table->string('notes', 500)->nullable();
            $table->json('discrepancies')->nullable();         // lo que la oficina debe revisar
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['ftth_element_id', 'created_at']);
        });
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('order_settings', function (Blueprint $table) {
            $table->string('nap_check_mode', 10)->default('optional');   // off | optional | required
            $table->json('nap_check_fields')->nullable();                // ports, condition, notes
        });
    }

    public function down(): void
    {
        Schema::table('order_settings', fn (Blueprint $t) => $t->dropColumn(['nap_check_mode', 'nap_check_fields']));
        Schema::table('ftth_elements', function (Blueprint $t) {
            $t->dropConstrainedForeignId('checked_by');
            $t->dropColumn('checked_at');
        });
        Schema::dropIfExists('ftth_nap_checks');
    }
};
