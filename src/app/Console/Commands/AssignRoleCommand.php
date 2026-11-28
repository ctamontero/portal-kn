<?php

namespace App\Console\Commands;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Asigna un rol desde consola. Exige --granted-by (usuario que autoriza),
 * salvo --bootstrap cuando aún no existe ningún superusuario.
 */
class AssignRoleCommand extends Command
{
    protected $signature = 'portalkn:assign-role {username} {role} {--granted-by=} {--bootstrap}';

    protected $description = 'Asigna un rol a un usuario (auditado)';

    public function handle(AccessControlService $access): int
    {
        $user = User::where('username', $this->argument('username'))->first();
        if (! $user) {
            $this->error('Usuario no encontrado.');

            return self::FAILURE;
        }
        $actor = null;
        if ($this->option('bootstrap')) {
            if (User::whereHas('roles', fn ($q) => $q->where('slug', User::SUPERUSER_ROLE))->exists()) {
                $this->error('Ya existe un superusuario: use --granted-by.');

                return self::FAILURE;
            }
        } else {
            $actor = User::where('username', (string) $this->option('granted-by'))->first();
            if (! $actor) {
                $this->error('Indique --granted-by=<usuario que autoriza>.');

                return self::FAILURE;
            }
        }
        $roles = $user->roles()->pluck('slug')->push($this->argument('role'))->unique()->values()->all();
        try {
            $access->syncRoles($actor, $user, $roles);
        } catch (AccessControlException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Rol {$this->argument('role')} asignado a {$user->username}.");

        return self::SUCCESS;
    }
}
