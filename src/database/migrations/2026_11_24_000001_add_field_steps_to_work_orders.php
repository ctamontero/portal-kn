<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Portal KN 2.3 · Secuencia de campo del técnico (22/11/2026):
 * En camino → En trabajo → Evidencias → Qué se hizo → Completar, un paso a la vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->timestamp('evidence_confirmed_at')->nullable()->after('started_at');
            $table->timestamp('resolution_saved_at')->nullable()->after('evidence_confirmed_at');
            $table->timestamp('step_at')->nullable()->after('resolution_saved_at');
            $table->string('status_before_postpone', 20)->nullable()->after('postpone_reason');
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropColumn(['evidence_confirmed_at', 'resolution_saved_at', 'step_at', 'status_before_postpone']);
        });
    }
};
