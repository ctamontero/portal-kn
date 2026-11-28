<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.20 · Cierre diario: órdenes pendientes acumuladas (detalle fijo al cerrar) y devolución a quien hizo el cuadre para que
 * justifique. Mantenimiento programado: trabajos a realizar y control de las alertas enviadas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->json('pending_detail')->nullable()->after('incidents_detail');
            $table->foreignId('returned_by')->nullable()->after('approval_note')->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable()->after('returned_by');
            $table->text('return_reason')->nullable()->after('returned_at');
            $table->text('return_response')->nullable()->after('return_reason');
            $table->timestamp('responded_at')->nullable()->after('return_response');
            $table->timestamp('return_seen_at')->nullable()->after('responded_at');
        });
        Schema::table('maintenance_plans', function (Blueprint $table) {
            $table->text('tasks')->nullable()->after('name');
            $table->string('alerted_state', 10)->nullable()->after('active');
            $table->timestamp('alerted_at')->nullable()->after('alerted_state');
        });
    }

    public function down(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('returned_by');
            $table->dropColumn(['pending_detail', 'returned_at', 'return_reason', 'return_response', 'responded_at', 'return_seen_at']);
        });
        Schema::table('maintenance_plans', function (Blueprint $table) {
            $table->dropColumn(['tasks', 'alerted_state', 'alerted_at']);
        });
    }
};
