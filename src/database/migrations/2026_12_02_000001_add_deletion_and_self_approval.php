<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.13 · El superusuario elimina gastos erróneos (combustible y facturas de mantenimiento): no se borran de la base,
 * quedan marcados como eliminados con quién, cuándo y por qué, además de la auditoría.
 * Y el privilegio, reservado a un solo superusuario, de aprobar gastos que él mismo registró.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['fuel_loads', 'maintenance_records'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->softDeletes();
                $table->foreignId('deleted_by')->nullable()->after('deleted_at')->constrained('users')->nullOnDelete();
                $table->string('delete_reason', 500)->nullable()->after('deleted_by');
            });
        }
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_self_approve')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('can_self_approve'));
        foreach (['fuel_loads', 'maintenance_records'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->dropConstrainedForeignId('deleted_by');
                $table->dropColumn(['deleted_at', 'delete_reason']);
            });
        }
    }
};
