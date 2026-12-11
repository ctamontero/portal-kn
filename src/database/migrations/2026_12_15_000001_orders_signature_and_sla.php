<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.32 · Firma del cliente en las evidencias (obligatoria según el tipo de orden; «cliente no presente» con motivo, que aprueba la oficina)
 * y SLA que empieza a contar al marcar «En camino» (se pausa mientras está pospuesta). Alertas: orden asignada sin salir
 * (6 h laborables por omisión) y vencida, con recordatorio cada 5 minutos al técnico y a la secretaría.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_types', function (Blueprint $table) {
            $table->boolean('requires_signature')->default(true)->after('sla_minutes');
        });

        Schema::table('work_orders', function (Blueprint $table) {
            $table->timestamp('en_route_at')->nullable()->after('assigned_at');
            $table->timestamp('postponed_at')->nullable()->after('postponed_until');
            $table->string('signature_path')->nullable();
            $table->string('signer_name', 120)->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->string('client_absent_reason', 500)->nullable();
            $table->timestamp('no_signature_approved_at')->nullable();
            $table->foreignId('no_signature_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('alert_sent_at')->nullable();
        });

        Schema::create('order_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('unstarted_hours')->default(6);      // asignada sin «En camino» por más de N horas → alerta
            $table->unsignedSmallInteger('reminder_minutes')->default(5);     // recordatorio al técnico y a la secretaría
            $table->boolean('business_hours_only')->default(true);            // contar y avisar solo en horario laboral
            $table->timestamps();
        });
        DB::table('order_settings')->insert(['created_at' => now(), 'updated_at' => now()]);

        // Órdenes abiertas: el plazo ahora corre desde «En camino».
        $sla = DB::table('work_order_types')->pluck('sla_minutes', 'id');
        $orders = DB::table('work_orders')->whereIn('status', ['pending', 'assigned', 'en_route', 'in_progress', 'postponed'])
            ->get(['id', 'work_order_type_id', 'status', 'status_before_postpone', 'step_at', 'assigned_at']);
        foreach ($orders as $o) {
            $status = $o->status === 'postponed' ? $o->status_before_postpone : $o->status;
            $data = ['postponed_at' => $o->status === 'postponed' ? $o->step_at : null];
            if (in_array($status, ['en_route', 'in_progress'], true)) {
                $enRoute = DB::table('work_order_events')->where('work_order_id', $o->id)->where('to_status', 'en_route')->max('created_at')
                    ?? $o->assigned_at ?? $o->step_at;
                $data['en_route_at'] = $enRoute;
                $data['due_at'] = $enRoute ? Carbon::parse($enRoute)->addMinutes((int) ($sla[$o->work_order_type_id] ?? 0)) : null;
            } else {
                $data['en_route_at'] = null;
                $data['due_at'] = null;
            }
            DB::table('work_orders')->where('id', $o->id)->update($data);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_settings');
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('no_signature_approved_by');
            $table->dropColumn(['en_route_at', 'postponed_at', 'signature_path', 'signer_name', 'signed_at', 'client_absent_reason',
                'no_signature_approved_at', 'alert_sent_at']);
        });
        Schema::table('work_order_types', function (Blueprint $table) {
            $table->dropColumn('requires_signature');
        });
    }
};
