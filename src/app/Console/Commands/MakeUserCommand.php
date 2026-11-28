<?php

namespace App\Console\Commands;

use App\Domain\Identity\AccessControlService;
use App\Models\Role;
use Illuminate\Console\Command;

/** Alta de usuario desde consola (arranque inicial). Queda auditado con actor "consola". */
class MakeUserCommand extends Command
{
    protected $signature = 'portalkn:make-user {username} {name} {--email=} {--role=*}';

    protected $description = 'Crea un usuario con contraseña temporal (debe cambiarla al entrar)';

    public function handle(AccessControlService $access): int
    {
        $roles = $this->option('role') ?: [];
        $unknown = array_diff($roles, Role::pluck('slug')->all());
        if ($unknown) {
            $this->error('Roles inexistentes: '.implode(', ', $unknown));

            return self::FAILURE;
        }
        [$user, $temporary] = $access->createUser(null, [
            'username' => $this->argument('username'),
            'name' => $this->argument('name'),
            'email' => $this->option('email'),
        ], $roles);

        $this->info("Usuario {$user->username} creado (id {$user->id}).");
        $this->line("Contraseña temporal: {$temporary}");
        $this->line('Se pedirá cambiarla en el primer acceso.');

        return self::SUCCESS;
    }
}
