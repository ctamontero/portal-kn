<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.16 · (1) Fechas que pidió el empleado (para la carta de «vacaciones diferidas» cuando se aprueban en otras fechas).
 * (2) Datos técnicos de la red FTTH para el expediente del INDOTEL: nivel de red, marca, modelo, ficha técnica,
 * hilos y tipo de cable, reserva, empalmes, fecha de instalación y de qué elemento se alimenta.
 * (3) Datos del expediente técnico (empresa, servicio, zona de servicio).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->date('requested_start_date')->nullable()->after('end_date');
            $table->date('requested_end_date')->nullable()->after('requested_start_date');
            $table->unsignedSmallInteger('requested_days')->nullable()->after('requested_end_date');
        });
        // Las que ya existen: lo pedido es lo de hoy, salvo que se hayan reprogramado (la auditoría guarda las fechas anteriores).
        DB::table('leave_requests')->update(['requested_start_date' => DB::raw('start_date'), 'requested_end_date' => DB::raw('end_date'), 'requested_days' => DB::raw('days')]);
        $first = DB::table('audit_logs')->where('action', 'leave.rescheduled')->where('entity_type', 'like', '%LeaveRequest')->orderBy('id')->get(['entity_id', 'before']);
        foreach ($first->unique('entity_id') as $a) {
            $b = json_decode((string) $a->before, true);
            if (! empty($b['start_date']) && ! empty($b['end_date'])) {
                DB::table('leave_requests')->where('id', $a->entity_id)->update(['requested_start_date' => $b['start_date'], 'requested_end_date' => $b['end_date'],
                    'requested_days' => $b['days'] ?? DB::raw('days')]);
            }
        }

        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->string('network_level', 12)->nullable()->after('status');      // feeder | distribution | access
            $table->foreignId('parent_id')->nullable()->after('network_level')->constrained('ftth_elements')->nullOnDelete();
            $table->string('brand', 80)->nullable()->after('parent_id');
            $table->string('model', 80)->nullable()->after('brand');
            $table->string('datasheet_url', 300)->nullable()->after('model');
            $table->string('cable_type', 30)->nullable()->after('datasheet_url');
            $table->unsignedSmallInteger('fiber_count')->nullable()->after('cable_type');
            $table->unsignedInteger('slack_m')->nullable()->after('fiber_count');
            $table->unsignedSmallInteger('splice_capacity')->nullable()->after('slack_m');
            $table->unsignedSmallInteger('splices_used')->nullable()->after('splice_capacity');
            $table->date('installed_at')->nullable()->after('splices_used');
            $table->string('mounting', 20)->nullable()->after('installed_at');   // poste | pared | subterraneo | interior
        });

        Schema::table('ftth_settings', function (Blueprint $table) {
            $table->json('dossier')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ftth_settings', fn (Blueprint $t) => $t->dropColumn('dossier'));
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['network_level', 'brand', 'model', 'datasheet_url', 'cable_type', 'fiber_count', 'slack_m', 'splice_capacity',
                'splices_used', 'installed_at', 'mounting']);
        });
        Schema::table('leave_requests', fn (Blueprint $t) => $t->dropColumn(['requested_start_date', 'requested_end_date', 'requested_days']));
    }
};
