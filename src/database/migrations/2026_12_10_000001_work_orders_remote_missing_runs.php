<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.23 · Órdenes cerradas en DomISP que dejan de aparecer en su lista: se cuentan las sincronizaciones seguidas en
 * que no aparecen; a la segunda se cierran en el portal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->unsignedTinyInteger('remote_missing_runs')->default(0)->after('remote_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropColumn('remote_missing_runs');
        });
    }
};
