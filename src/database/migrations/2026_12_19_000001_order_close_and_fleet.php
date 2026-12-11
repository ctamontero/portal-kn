<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.36 · Cierre de la orden por la oficina: el técnico la completa (para él queda completada) y la secretaría, el encargado
 * o un superusuario la cierran después de la encuesta (ahí se cierra en DomISP). Flota en uso: el teléfono de la empresa
 * (etiqueta de Kamsys MDM) con el que el técnico inició sesión en la app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('completed_at');
            $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
        });
        // las completadas de antes quedan cerradas, salvo las que esperan la encuesta o el cierre en DomISP
        DB::table('work_orders')->where('status', 'completed')->whereNull('closed_at')
            ->where(fn ($q) => $q->whereNull('survey_status')->orWhere('survey_status', '!=', 'pending'))
            ->where(fn ($q) => $q->whereNull('remote_close_state')->orWhere('remote_close_state', '!=', 'survey'))
            ->update(['closed_at' => DB::raw('completed_at')]);

        Schema::table('device_tokens', function (Blueprint $table) {
            $table->string('fleet_label', 60)->nullable();   // etiqueta del teléfono en Kamsys MDM (número de la flota)
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->string('fleet_label', 60)->nullable();   // flota que está usando
            $table->timestamp('fleet_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('employees', fn (Blueprint $t) => $t->dropColumn(['fleet_label', 'fleet_at']));
        Schema::table('device_tokens', fn (Blueprint $t) => $t->dropColumn('fleet_label'));
        Schema::table('work_orders', function (Blueprint $t) {
            $t->dropConstrainedForeignId('closed_by');
            $t->dropColumn('closed_at');
        });
    }
};
