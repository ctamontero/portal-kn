<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.18 · Cierre diario: combustible de la flotilla del día (suma y detalle) e incidentes de los técnicos, fijos al cerrar. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->decimal('fuel_expenses', 14, 2)->default(0)->after('petty_cash_expenses');
            $table->json('fuel_detail')->nullable()->after('fuel_expenses');
            $table->json('incidents_detail')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->dropColumn(['fuel_expenses', 'fuel_detail', 'incidents_detail']);
        });
    }
};
