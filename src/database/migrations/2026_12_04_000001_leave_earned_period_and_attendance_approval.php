<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.15 · (1) Las vacaciones se ganan con un año de servicio cumplido y se disfrutan después: cada solicitud guarda
 * el año trabajado al que corresponde (earned_from/earned_to). (2) Marcajes registrados por la secretaría quedan
 * pendientes de aprobación (gerencia, encargado/a o superusuario).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->date('earned_from')->nullable()->after('days');
            $table->date('earned_to')->nullable()->after('earned_from');
        });
        Schema::table('attendance_marks', function (Blueprint $table) {
            // null = válido; pending = espera aprobación; rejected = rechazado (no cuenta)
            $table->string('approval', 10)->nullable()->after('void_reason');
            $table->foreignId('reviewed_by')->nullable()->after('approval')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_note', 500)->nullable()->after('reviewed_at');
            $table->index('approval');
        });

        // Solicitudes de vacaciones ya hechas: el año trabajado es el último cumplido a la fecha de inicio.
        $rows = DB::table('leave_requests')->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->where('leave_requests.type', 'vacaciones')->whereNotNull('employees.hire_date')
            ->get(['leave_requests.id', 'leave_requests.start_date', 'employees.hire_date']);
        foreach ($rows as $r) {
            $hire = \Illuminate\Support\Carbon::parse($r->hire_date)->startOfDay();
            $years = (int) $hire->diffInYears(\Illuminate\Support\Carbon::parse($r->start_date));
            if ($years >= 1) {
                DB::table('leave_requests')->where('id', $r->id)->update([
                    'earned_from' => $hire->copy()->addYears($years - 1)->toDateString(),
                    'earned_to' => $hire->copy()->addYears($years)->subDay()->toDateString(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('attendance_marks', function (Blueprint $table) {
            $table->dropIndex(['approval']);
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['approval', 'reviewed_at', 'review_note']);
        });
        Schema::table('leave_requests', fn (Blueprint $t) => $t->dropColumn(['earned_from', 'earned_to']));
    }
};
