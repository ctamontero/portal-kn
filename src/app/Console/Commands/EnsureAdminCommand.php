<?php

namespace App\Console\Commands;

use App\Domain\Identity\AccessControlService;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * 2.38 · Crea el usuario «admin» por defecto (rol Administrador: revisa los reportes FTTH de los técnicos) si no existe.
 * La contraseña se escribe en el servidor al instalar (--password-stdin), nunca va en el código.
 */
class EnsureAdminCommand extends Command
{
    protected $signature = 'portalkn:ensure-admin {--password-stdin : leer la contraseña de la entrada estándar}';

    protected $description = 'Crea el usuario admin (rol Administrador) si no existe';

    public function handle(AccessControlService $access): int
    {
        if (User::where('username', User::DEFAULT_ADMIN)->exists()) {
            $this->line('El usuario admin ya existe: no se cambia nada.');

            return self::SUCCESS;
        }
        $password = null;
        if ($this->option('password-stdin')) {
            $password = rtrim((string) stream_get_contents(STDIN), "\r\n");
            if (mb_strlen($password) < 8) {
                $this->error('La contraseña debe tener al menos 8 caracteres.');

                return self::FAILURE;
            }
        }
        [$user, $temporary] = $access->createUser(null, ['username' => User::DEFAULT_ADMIN, 'name' => 'Administrador',
            'password' => $password, 'must_change_password' => $password === null], ['administrador']);
        $this->info("Usuario admin creado (id {$user->id}) con el rol Administrador.");
        if ($password === null) {
            $this->line("Contraseña temporal: {$temporary} (se pedirá cambiarla en el primer acceso).");
        }

        return self::SUCCESS;
    }
}
