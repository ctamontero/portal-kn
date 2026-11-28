<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Portal KN 2.0 · Fase 1
 * Extiende la tabla nativa users de Laravel: acceso por usuario o correo,
 * estado activo, cambio obligatorio de contraseña y vínculo con el portal legado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 80)->nullable()->after('id');
            $table->string('display_name', 190)->nullable()->after('name');
            $table->boolean('is_active')->default(true)->after('password');
            $table->boolean('must_change_password')->default(false)->after('is_active');
            $table->timestamp('password_changed_at')->nullable()->after('must_change_password');
            $table->timestamp('last_login_at')->nullable()->after('password_changed_at');
            $table->unsignedBigInteger('legacy_user_id')->nullable()->after('last_login_at');
            $table->unsignedBigInteger('sicf_employee_id')->nullable()->after('legacy_user_id');
            $table->unique('username');
            $table->unique('legacy_user_id');
            $table->index('is_active');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropUnique(['legacy_user_id']);
            $table->dropIndex(['is_active']);
            $table->dropColumn(['username', 'display_name', 'is_active', 'must_change_password',
                'password_changed_at', 'last_login_at', 'legacy_user_id', 'sicf_employee_id']);
        });
    }
};
