<?php

namespace App\Domain\Identity;

use App\Domain\Audit\AuditLogger;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Único punto para cambiar accesos. Reglas de delegación (el CEO irá
 * delegando funciones):
 *  - Nadie concede lo que no tiene: un rol o permiso solo lo asigna quien ya
 *    posee todos los permisos que implica (evita que un delegado se escale).
 *  - Solo un superusuario modifica a otro superusuario o asigna ese rol.
 *  - Nadie se desactiva ni se quita a sí mismo la administración de usuarios.
 *  - El sistema siempre conserva al menos un superusuario activo.
 * Cada cambio queda en la auditoría inalterable.
 * $actor = null solo se admite desde comandos de consola (arranque inicial).
 */
class AccessControlService
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function createUser(?User $actor, array $data, array $roleSlugs = []): array
    {
        $this->assertCanManageUsers($actor);
        $temporary = $data['password'] ?? $this->temporaryPassword();

        return DB::transaction(function () use ($actor, $data, $roleSlugs, $temporary) {
            $user = User::create([
                'username' => Str::lower(trim($data['username'])),
                'name' => trim($data['name']),
                'display_name' => $data['display_name'] ?? null,
                'email' => isset($data['email']) && $data['email'] !== '' ? Str::lower(trim($data['email'])) : null,
                'password' => $temporary,
                'is_active' => true,
                'must_change_password' => $data['must_change_password'] ?? true,
                'password_changed_at' => now(),
            ]);
            $this->audit->record('users.created', $actor, $user, null, $this->snapshot($user));
            if ($roleSlugs) {
                $this->syncRoles($actor, $user, $roleSlugs);
            }

            return [$user->fresh(), $temporary];
        });
    }

    public function updateProfile(User $actor, User $user, array $data): User
    {
        $this->assertCanManageUsers($actor);
        $this->assertCanTouch($actor, $user);
        $this->assertNotDeleted($user);
        $before = $this->snapshot($user);
        $user->fill([
            'name' => trim($data['name']),
            'display_name' => $data['display_name'] ?? null,
            'email' => isset($data['email']) && $data['email'] !== '' ? Str::lower(trim($data['email'])) : null,
        ])->save();
        $this->audit->record('users.updated', $actor, $user, $before, $this->snapshot($user));

        return $user;
    }

    public function setActive(User $actor, User $user, bool $active, string $reason): void
    {
        $this->assertCanManageUsers($actor);
        $this->assertCanTouch($actor, $user);
        $this->assertNotDeleted($user);
        if (! $active && $actor->is($user)) {
            throw new AccessControlException('No puede desactivar su propio usuario.');
        }
        if (! $active && $user->isSuperuser() && $this->activeSuperuserCount() <= 1) {
            throw new AccessControlException('Debe quedar al menos un superusuario activo.');
        }
        $before = $this->snapshot($user);
        $user->forceFill(['is_active' => $active])->save();
        if (! $active) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $this->revokeDevices($user);
        }
        $this->audit->record($active ? 'users.activated' : 'users.deactivated', $actor, $user, $before, $this->snapshot($user), $reason);
    }

    /** Restablece la contraseña con una temporal que se debe cambiar al entrar. */
    public function resetPassword(User $actor, User $user, string $reason): string
    {
        if (! $actor->hasPermission('users.reset_password')) {
            throw new AccessControlException('No tiene permiso para restablecer contraseñas.');
        }
        $this->assertCanTouch($actor, $user);
        $this->assertNotDeleted($user);
        $temporary = $this->temporaryPassword();
        $user->forceFill([
            'password' => $temporary,
            'must_change_password' => true,
            'password_changed_at' => now(),
        ])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $this->revokeDevices($user);
        $this->audit->record('users.password_reset', $actor, $user, null, null, $reason);

        return $temporary;
    }

    public function changeOwnPassword(User $user, string $current, string $new): void
    {
        if (! Hash::check($current, $user->password)) {
            throw new AccessControlException('La contraseña actual no es correcta.');
        }
        if (Hash::check($new, $user->password)) {
            throw new AccessControlException('La nueva contraseña debe ser distinta de la actual.');
        }
        $user->forceFill([
            'password' => $new,
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();
        $this->audit->record('profile.password_changed', $user, $user);
    }

    /**
     * 2.14 · El superusuario cambia cualquier aspecto de la cuenta: nombre de usuario, nombres, correo, cambio de contraseña
     * obligatorio y ficha de empleado enlazada.
     */
    public function updateAccount(User $actor, User $user, array $data): User
    {
        $this->assertSuperuser($actor);
        $this->assertNotDeleted($user);
        $username = Str::lower(trim((string) $data['username']));
        if (User::where('username', $username)->whereKeyNot($user->id)->exists()) {
            throw new AccessControlException("El nombre de usuario «{$username}» ya existe.");
        }
        $employeeId = $data['employee_id'] ?? null;
        if ($employeeId && User::where('employee_id', $employeeId)->whereKeyNot($user->id)->exists()) {
            throw new AccessControlException('Esa ficha de empleado ya está enlazada con otro usuario.');
        }
        $before = $this->snapshot($user) + ['employee_id' => $user->employee_id];
        DB::transaction(function () use ($user, $data, $username, $employeeId) {
            $user->forceFill([
                'username' => $username, 'name' => trim($data['name']), 'display_name' => $data['display_name'] ?? null,
                'email' => isset($data['email']) && $data['email'] !== '' ? Str::lower(trim($data['email'])) : null,
                'must_change_password' => (bool) ($data['must_change_password'] ?? false),
                'employee_id' => $employeeId ?: null,
            ])->save();
        });
        $this->audit->record('users.account_updated', $actor, $user, $before, $this->snapshot($user) + ['employee_id' => $user->employee_id]);

        return $user;
    }

    /** 2.14 · El superusuario pone una contraseña concreta (la ve solo él al escribirla; no queda en la auditoría). */
    public function setPassword(User $actor, User $user, string $password, bool $mustChange, string $reason): void
    {
        $this->assertSuperuser($actor);
        $this->assertNotDeleted($user);
        $user->forceFill(['password' => $password, 'must_change_password' => $mustChange, 'password_changed_at' => now()])->save();
        if (! $actor->is($user)) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $this->revokeDevices($user);
        }
        $this->audit->record('users.password_set', $actor, $user, null, ['must_change_password' => $mustChange], $reason);
    }

    /**
     * 2.14 · Eliminar un usuario (solo superusuario). Sin historial se borra de la base. Con historial (cualquier registro
     * que lo nombre: auditoría, órdenes, gastos, cierres, accesos…) queda «eliminado»: inactivo, sin roles, sin teléfonos,
     * sin ficha, oculto y con el nombre de usuario libre; los registros pasados siguen mostrando su nombre.
     *
     * @return string 'deleted' | 'retired'
     */
    public function deleteUser(User $actor, User $user, string $reason): string
    {
        $this->assertSuperuser($actor);
        $this->assertNotDeleted($user);
        if ($actor->is($user)) {
            throw new AccessControlException('No puede eliminar su propio usuario.');
        }
        if ($user->is_active && $user->isSuperuser() && $this->activeSuperuserCount() <= 1) {
            throw new AccessControlException('Debe quedar al menos un superusuario activo.');
        }
        $before = $this->snapshot($user) + ['roles' => $user->roles()->pluck('slug')->all(), 'employee_id' => $user->employee_id];
        $history = $this->historyCount($user);

        return DB::transaction(function () use ($actor, $user, $reason, $before, $history) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
            if ($history === 0) {
                DB::table('role_user')->where('user_id', $user->id)->delete();
                DB::table('user_permission_overrides')->where('user_id', $user->id)->delete();
                if (\Illuminate\Support\Facades\Schema::hasTable('device_tokens')) {
                    DB::table('device_tokens')->where('user_id', $user->id)->delete();
                }
                $this->audit->record('users.deleted', $actor, 'User', $before + ['id' => $user->id], null, $reason);
                $user->delete();

                return 'deleted';
            }
            $this->revokeDevices($user);
            if ($fp = \App\Models\FaceProfile::where('user_id', $user->id)->first()) {
                app(\App\Domain\Identity\Face\FaceAuth::class)->remove($fp);   // 2.49
            }
            $user->roles()->detach();
            $user->permissionOverrides()->delete();
            $user->forceFill(['is_active' => false, 'deleted_at' => now(), 'deleted_username' => $user->username,
                'username' => mb_substr($user->username, 0, 60).'~eliminado-'.$user->id, 'email' => null, 'employee_id' => null,
                'can_self_approve' => false])->save();
            $this->audit->record('users.retired', $actor, $user, $before, $this->snapshot($user) + ['history_rows' => $history], $reason);

            return 'retired';
        });
    }

    /** Filas que nombran al usuario en cualquier tabla (claves foráneas hacia users), salvo su propio acceso (roles, sesiones…). */
    public function historyCount(User $user): int
    {
        $skip = ['role_user', 'user_permission_overrides', 'sessions', 'device_tokens', 'password_reset_tokens', 'access_logs'];
        $refs = DB::select("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'users' AND REFERENCED_COLUMN_NAME = 'id'");
        $total = (int) DB::table('role_user')->where('granted_by', $user->id)->count();   // roles que concedió a otros
        foreach ($refs as $r) {
            if (in_array($r->t, $skip, true)) {
                continue;
            }
            $total += DB::table($r->t)->where($r->c, $user->id)->count();
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('access_logs')) {
            $total += DB::table('access_logs')->where('user_id', $user->id)->whereIn('event', ['login', 'logout'])->count();
        }

        return $total + ($user->last_login_at ? 1 : 0);
    }

    private function assertSuperuser(User $actor): void
    {
        if (! $actor->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede hacer esto.');
        }
    }

    private function assertNotDeleted(User $user): void
    {
        if ($user->isDeleted()) {
            throw new AccessControlException('Ese usuario fue eliminado.');
        }
    }

    /** Reemplaza los roles del usuario. */
    public function syncRoles(?User $actor, User $user, array $roleSlugs): void
    {
        $this->assertCanManageAccess($actor);
        if ($actor) {
            $this->assertCanTouch($actor, $user);
        }
        $this->assertNotDeleted($user);
        $roles = Role::with('permissions')->whereIn('slug', $roleSlugs)->get();
        if ($roles->count() !== count(array_unique($roleSlugs))) {
            throw new AccessControlException('Uno o más roles no existen.');
        }

        $current = $user->roles()->pluck('slug')->all();
        $added = array_values(array_diff($roles->pluck('slug')->all(), $current));
        $removed = array_values(array_diff($current, $roles->pluck('slug')->all()));

        $removedRoles = Role::with('permissions')->whereIn('slug', $removed)->get();
        foreach ($roles->whereIn('slug', $added)->concat($removedRoles) as $role) {
            $this->assertCanGrantRole($actor, $role);
        }
        if (in_array(User::SUPERUSER_ROLE, $removed, true) && $user->is_active && $this->activeSuperuserCount() <= 1) {
            throw new AccessControlException('Debe quedar al menos un superusuario activo.');
        }
        if ($actor && $actor->is($user) && in_array('users.manage', $this->permissionsOf($removed)->all(), true)
            && ! $this->rolesGrant($roles, 'users.manage')) {
            throw new AccessControlException('No puede quitarse a sí mismo la administración de usuarios.');
        }

        DB::transaction(function () use ($actor, $user, $roles, $current, $added, $removed) {
            foreach ($roles->whereIn('slug', $added) as $role) {
                $user->roles()->attach($role->id, ['granted_by' => $actor?->id, 'granted_at' => now()]);
            }
            if ($removed) {
                $user->roles()->detach(Role::whereIn('slug', $removed)->pluck('id')->all());
            }
            $this->audit->record('users.roles_changed', $actor, $user, ['roles' => $current], ['roles' => $roles->pluck('slug')->values()->all(), 'added' => $added, 'removed' => $removed]);
        });
        $user->flushPermissionCache();
    }

    /** Concede (allow), niega (deny) o retira (null) una excepción individual. */
    public function setOverride(User $actor, User $user, string $permissionSlug, ?string $effect, string $reason): void
    {
        $this->assertCanManageAccess($actor);
        $this->assertCanTouch($actor, $user);
        $permission = Permission::where('slug', $permissionSlug)->first();
        if (! $permission) {
            throw new AccessControlException('El permiso no existe.');
        }
        if (! $actor->hasPermission($permission->slug)) {
            throw new AccessControlException('Solo puede conceder o negar permisos que usted mismo tiene.');
        }
        if ($effect === 'deny' && $actor->is($user) && $permission->slug === 'users.manage') {
            throw new AccessControlException('No puede quitarse a sí mismo la administración de usuarios.');
        }
        if ($effect !== null && ! in_array($effect, ['allow', 'deny'], true)) {
            throw new AccessControlException('Efecto no válido.');
        }

        $where = ['user_id' => $user->id, 'permission_id' => $permission->id];
        $before = DB::table('user_permission_overrides')->where($where)->value('effect');
        DB::transaction(function () use ($where, $effect, $reason, $actor, $user, $permission, $before) {
            if ($effect === null) {
                DB::table('user_permission_overrides')->where($where)->delete();
            } else {
                DB::table('user_permission_overrides')->updateOrInsert($where, [
                    'effect' => $effect, 'reason' => $reason, 'granted_by' => $actor->id, 'granted_at' => now(),
                ]);
            }
            $this->audit->record('users.permission_override', $actor, $user,
                ['permission' => $permission->slug, 'effect' => $before],
                ['permission' => $permission->slug, 'effect' => $effect], $reason);
        });
        $user->flushPermissionCache();
    }

    /** Cambia los permisos de un rol de puesto. */
    public function syncRolePermissions(User $actor, Role $role, array $permissionSlugs, string $reason): void
    {
        if (! $actor->hasPermission('roles.manage')) {
            throw new AccessControlException('No tiene permiso para modificar roles.');
        }
        if ($role->slug === User::SUPERUSER_ROLE) {
            throw new AccessControlException('El rol superusuario siempre tiene todos los permisos.');
        }
        $permissions = Permission::whereIn('slug', $permissionSlugs)->get();
        $current = $role->permissions()->pluck('slug');
        $changed = $permissions->pluck('slug')->diff($current)->merge($current->diff($permissions->pluck('slug')));
        $missing = $changed->reject(fn ($slug) => $actor->hasPermission($slug));
        if ($missing->isNotEmpty()) {
            throw new AccessControlException('Solo puede conceder o retirar permisos que usted mismo tiene: '.$missing->implode(', '));
        }
        DB::transaction(function () use ($actor, $role, $permissions, $current, $reason) {
            $role->permissions()->sync($permissions->mapWithKeys(fn ($p) => [$p->id => ['granted_by' => $actor->id, 'granted_at' => now()]])->all());
            $this->audit->record('roles.permissions_changed', $actor, $role,
                ['permissions' => $current->values()->all()],
                ['permissions' => $permissions->pluck('slug')->values()->all()], $reason);
        });
    }

    /* ---------------- reglas ---------------- */

    private function assertCanManageUsers(?User $actor): void
    {
        if ($actor !== null && ! $actor->hasPermission('users.manage')) {
            throw new AccessControlException('No tiene permiso para administrar usuarios.');
        }
    }

    private function assertCanManageAccess(?User $actor): void
    {
        if ($actor !== null && ! $actor->hasPermission('users.access')) {
            throw new AccessControlException('No tiene permiso para cambiar accesos.');
        }
    }

    private function assertCanTouch(User $actor, User $user): void
    {
        if ($user->isSuperuser() && ! $actor->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede modificar a otro superusuario.');
        }
        if ($user->isDefaultAdmin() && ! $actor->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede modificar el usuario admin y sus permisos.');
        }
    }

    private function assertCanGrantRole(?User $actor, Role $role): void
    {
        if ($actor === null) {
            return; // arranque desde consola, auditado con actor nulo
        }
        if ($role->slug === User::SUPERUSER_ROLE && ! $actor->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede asignar o retirar el rol superusuario.');
        }
        $missing = $role->permissions->pluck('slug')->reject(fn ($slug) => $actor->hasPermission($slug));
        if ($missing->isNotEmpty()) {
            throw new AccessControlException("No puede asignar o retirar el rol «{$role->name}»: incluye permisos que usted no tiene.");
        }
    }

    private function permissionsOf(array $roleSlugs): Collection
    {
        return Role::with('permissions')->whereIn('slug', $roleSlugs)->get()->flatMap(fn ($r) => $r->permissions->pluck('slug'))->unique();
    }

    private function rolesGrant(Collection $roles, string $permission): bool
    {
        return $roles->contains(fn (Role $r) => $r->permissions->contains('slug', $permission));
    }

    /** Desconecta los teléfonos con la app (Fase 4). */
    private function revokeDevices(User $user): void
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('device_tokens')) {
            DB::table('device_tokens')->where('user_id', $user->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'fcm_token' => null, 'updated_at' => now()]);
        }
    }

    private function activeSuperuserCount(): int
    {
        return User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('slug', User::SUPERUSER_ROLE))->count();
    }

    private function snapshot(User $user): array
    {
        return $user->only(['username', 'name', 'display_name', 'email', 'is_active', 'must_change_password']);
    }

    public function temporaryPassword(): string
    {
        // 12 caracteres: mayúscula, minúscula, dígito garantizados; sin caracteres ambiguos.
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnpqrstuvwxyz';
        $digits = '23456789';
        $all = $upper.$lower.$digits;
        $chars = [$upper[random_int(0, 23)], $lower[random_int(0, 23)], $digits[random_int(0, 7)]];
        for ($i = 0; $i < 9; $i++) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) { // Fisher-Yates con random_int
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
