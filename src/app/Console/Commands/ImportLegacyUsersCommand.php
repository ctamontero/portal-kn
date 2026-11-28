<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditLogger;
use App\Domain\People\EmployeeService;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Migra los usuarios del portal legado de HostGator (conexión "legacy").
 *  - Conserva sus contraseñas (Argon2/bcrypt): se convierten al formato nuevo
 *    la primera vez que cada persona entra, sin pedirle cambiarla.
 *  - Los roles de puesto se mapean por su slug; los roles individuales
 *    ("ACCESO <persona>") NO se copian: se listan para que el administrador
 *    otorgue esos permisos como excepciones a medida que existan los módulos.
 *  - Idempotente: un usuario ya migrado (legacy_user_id) no se duplica.
 */
class ImportLegacyUsersCommand extends Command
{
    protected $signature = 'portalkn:import-legacy-users {--dry-run : Solo muestra lo que haría}';

    protected $description = 'Importa usuarios y roles de puesto desde la base del portal legado';

    public function handle(AuditLogger $audit): int
    {
        if (! config('database.connections.legacy')) {
            $this->error('Configure LEGACY_DB_DATABASE en .env con la base legada importada.');

            return self::FAILURE;
        }
        $legacy = DB::connection('legacy');
        $roleMap = Role::pluck('id', 'slug');
        $legacyRoles = $legacy->table('roles')->pluck('slug', 'id');
        $assignments = $legacy->table('user_roles')->get()->groupBy('user_id');
        $employees = $legacy->table('employees')->get()->keyBy('id');

        $rows = [];
        $created = 0;
        $skipped = 0;
        foreach ($legacy->table('users')->orderBy('id')->get() as $old) {
            $username = Str::lower(trim($old->username));
            $roleSlugs = collect($assignments->get($old->id, []))->map(fn ($a) => $legacyRoles[$a->role_id] ?? null)->filter();
            $mapped = $roleSlugs->filter(fn ($s) => isset($roleMap[$s]))->values();
            $individual = $roleSlugs->reject(fn ($s) => isset($roleMap[$s]))->values();
            $employee = $old->employee_id ? $employees->get($old->employee_id) : null;
            $name = $employee ? EmployeeService::properCase($employee->first_name.' '.$employee->last_name) : $username;

            $exists = User::where('legacy_user_id', $old->id)->orWhere('username', $username)->first();
            $rows[] = [$old->id, $username, $old->status, $mapped->implode(', ') ?: '—', $individual->implode(', ') ?: '—', $exists ? 'ya existe' : 'nuevo'];
            if ($exists || $this->option('dry-run')) {
                $skipped += $exists ? 1 : 0;
                continue;
            }

            DB::transaction(function () use ($old, $username, $name, $mapped, $individual, $roleMap, $audit) {
                $id = DB::table('users')->insertGetId([
                    'username' => $username,
                    'name' => $name,
                    'email' => $old->email ? Str::lower(trim($old->email)) : null,
                    // Hash legado tal cual (sin el cast "hashed", que lo rechazaría por ser Argon2).
                    'password' => $old->password_hash,
                    'is_active' => $old->status === 'active',
                    'must_change_password' => (bool) $old->must_change_password,
                    'password_changed_at' => $old->password_changed_at,
                    'last_login_at' => $old->last_login_at,
                    'legacy_user_id' => $old->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                foreach ($mapped as $slug) {
                    DB::table('role_user')->insert(['user_id' => $id, 'role_id' => $roleMap[$slug], 'granted_by' => null, 'granted_at' => now()]);
                }
                $user = User::find($id);
                $audit->record('users.imported_from_legacy', null, $user, null, [
                    'legacy_user_id' => $old->id, 'username' => $username, 'status' => $old->status,
                    'roles' => $mapped->all(), 'individual_roles_not_copied' => $individual->all(),
                ]);
            });
            $created++;
        }

        $this->table(['ID legado', 'Usuario', 'Estado', 'Roles de puesto', 'Roles individuales (no copiados)', 'Resultado'], $rows);
        $this->info($this->option('dry-run') ? 'Simulación: no se escribió nada.' : "Importados: {$created}. Ya existentes: {$skipped}.");
        if (! User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('slug', User::SUPERUSER_ROLE))->exists()) {
            $this->warn('No hay superusuario activo: asigne uno con  php artisan portalkn:assign-role <usuario> superusuario --bootstrap');
        }

        return self::SUCCESS;
    }
}
