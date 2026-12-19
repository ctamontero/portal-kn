<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.41 · Hilo (color) que alimenta cada NAP y cada splitter: se asigna solo al desplegar o se elige a mano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->unsignedSmallInteger('strand_no')->nullable()->after('feeder_no');
        });
    }

    public function down(): void
    {
        Schema::table('ftth_elements', function (Blueprint $table) {
            $table->dropColumn('strand_no');
        });
    }
};
