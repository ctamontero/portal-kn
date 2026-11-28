<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.14 · Usuario eliminado por el superusuario. Si no tiene historial se borra de la base; si lo tiene, queda «eliminado»:
 * sin acceso, oculto y con el nombre de usuario liberado, pero sus registros pasados siguen mostrando quién fue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable()->after('can_self_approve');
            $table->string('deleted_username', 80)->nullable()->after('deleted_at');
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['deleted_at', 'deleted_username']);
        });
    }
};
