<?php

use App\Domain\Audit\AuditLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Corrección 2.2.1: el Gerente debe tener orders.own para poder asignar y retirar
 * el rol Técnico (nadie da un rol con permisos que no tiene). En servidores donde
 * la versión 2.2.0 ya sembró los permisos de órdenes, el sembrador no lo agrega
 * por sí solo (ya no es un permiso nuevo); esta migración lo hace una vez.
 * En una instalación nueva no hace nada: el sembrador ya lo incluye.
 */
return new class extends Migration
{
    public function up(): void
    {
        $role = DB::table('roles')->where('slug', 'gerente')->value('id');
        $permission = DB::table('permissions')->where('slug', 'orders.own')->value('id');
        if (! $role || ! $permission) {
            return;
        }
        $exists = DB::table('permission_role')->where(['role_id' => $role, 'permission_id' => $permission])->exists();
        if ($exists) {
            return;
        }
        DB::table('permission_role')->insert(['role_id' => $role, 'permission_id' => $permission, 'granted_at' => now()]);
        app(AuditLogger::class)->record('roles.permissions_added_by_update', null, 'Role', null,
            ['role' => 'gerente', 'permissions' => ['orders.own']], 'Corrección 2.2.1: el Gerente puede asignar el rol Técnico');
    }

    public function down(): void
    {
        // Sin reversa: quitar el permiso se hace desde la pantalla de roles, con motivo.
    }
};
