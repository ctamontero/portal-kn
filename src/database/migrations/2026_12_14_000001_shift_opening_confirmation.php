<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2.30 · Apertura de turno en un solo paso: se abre, se pasa lista, se anota el efectivo de apertura (caja chica y caja general)
 * y se confirma; confirmado ya no se modifica (solo un superusuario lo reabre, dentro del mes en curso).
 * Configuración (Administración → Configuraciones → Apertura de turno): quién poncha, a quién ve la secretaría y reglas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_openings', function (Blueprint $table) {
            $table->decimal('petty_cash_open', 12, 2)->nullable()->after('clock_result');
            $table->decimal('general_cash_open', 12, 2)->nullable()->after('petty_cash_open');
            $table->timestamp('confirmed_at')->nullable()->after('general_cash_open');
            $table->foreignId('confirmed_by')->nullable()->after('confirmed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable()->after('confirmed_by');
            $table->foreignId('reopened_by')->nullable()->after('reopened_at')->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('reopen_count')->default(0)->after('reopened_by');
        });
        // los turnos de antes ya tenían su pase de lista: quedan como confirmados
        DB::table('shift_openings')->whereNull('confirmed_at')->whereNotNull('roll_taken_at')
            ->update(['confirmed_at' => DB::raw('roll_taken_at'), 'confirmed_by' => DB::raw('roll_by')]);

        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('punches')->default(true)->after('attendance_code');        // poncha (asistencia y avisos de ponche tarde)
            $table->boolean('shift_visible')->default(true)->after('punches');          // aparece en el pase de lista de la secretaría
        });

        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->unsignedInteger('radius_m')->default(300)->change();
            $table->boolean('shift_require_all')->default(true);
            $table->boolean('shift_require_cash')->default(true);
            $table->decimal('shift_petty_default', 12, 2)->nullable();
            $table->decimal('shift_general_default', 12, 2)->nullable();
        });
        // 2.30 · la app marca dentro de 300 m de la oficina
        DB::table('attendance_settings')->where('radius_m', '<', 300)->update(['radius_m' => 300]);
    }

    public function down(): void
    {
        Schema::table('attendance_settings', function (Blueprint $table) {
            $table->dropColumn(['shift_require_all', 'shift_require_cash', 'shift_petty_default', 'shift_general_default']);
        });
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['punches', 'shift_visible']);
        });
        Schema::table('shift_openings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reopened_by');
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropColumn(['petty_cash_open', 'general_cash_open', 'confirmed_at', 'reopened_at', 'reopen_count']);
        });
    }
};
