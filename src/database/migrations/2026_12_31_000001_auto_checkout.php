<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.51 · Salida automática: aviso pendiente al cerrar la sesión (portal y app) y motivo de la revocación del teléfono. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('logout_notice', 300)->nullable();
            $table->timestamp('logout_notice_at')->nullable();
        });
        Schema::table('device_tokens', function (Blueprint $table) {
            $table->string('revoke_reason', 30)->nullable()->after('revoked_by');
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', fn (Blueprint $table) => $table->dropColumn('revoke_reason'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['logout_notice', 'logout_notice_at']));
    }
};
