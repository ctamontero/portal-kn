<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 2.13 · Privilegio reservado: aprobar gastos de flotilla que uno mismo registró.
 * Es exclusivo (lo tiene un solo superusuario a la vez) y solo se da desde la consola del servidor, no desde el portal.
 *   portalkn:self-approve imontero            → se lo da a imontero y se lo quita a cualquier otro
 *   portalkn:self-approve imontero --if-none  → solo si nadie lo tiene todavía (lo usa el instalador)
 *   portalkn:self-approve --off               → nadie lo tiene
 *   portalkn:self-approve                     → muestra quién lo tiene
 */
class SelfApproveCommand extends Command
{
    protected $signature = 'portalkn:self-approve {username?} {--off} {--if-none}';

    protected $description = 'Da (o quita) a un superusuario el privilegio de aprobar sus propios gastos (auditado)';

    public function handle(AuditLogger $audit): int
    {
        $holder = User::where('can_self_approve', true)->first();
        if ($this->option('off')) {
            User::where('can_self_approve', true)->get()->each(function (User $u) use ($audit) {
                $u->forceFill(['can_self_approve' => false])->save();
                $audit->record('identity.self_approve_revoked', null, $u, ['can_self_approve' => true], ['can_self_approve' => false], 'consola');
            });
            $this->info('Nadie tiene el privilegio de autoaprobación.');

            return self::SUCCESS;
        }
        $username = $this->argument('username');
        if (! $username) {
            $this->line($holder ? 'Lo tiene: '.$holder->username.' ('.$holder->label().')' : 'Nadie lo tiene.');

            return self::SUCCESS;
        }
        if ($this->option('if-none') && $holder) {
            $this->line('Ya lo tiene '.$holder->username.'; no se cambia.');

            return self::SUCCESS;
        }
        $user = User::where('username', $username)->first();
        if (! $user) {
            $this->error('Usuario no encontrado: '.$username);

            return self::FAILURE;
        }
        if (! $user->is_active || ! $user->isSuperuser()) {
            $this->error('Solo un superusuario activo puede tener este privilegio.');

            return self::FAILURE;
        }
        DB::transaction(function () use ($user, $audit) {
            User::where('can_self_approve', true)->whereKeyNot($user->id)->get()->each(function (User $u) use ($audit) {
                $u->forceFill(['can_self_approve' => false])->save();
                $audit->record('identity.self_approve_revoked', null, $u, ['can_self_approve' => true], ['can_self_approve' => false], 'consola: pasa a otro usuario');
            });
            if (! $user->can_self_approve) {
                $user->forceFill(['can_self_approve' => true])->save();
                $audit->record('identity.self_approve_granted', null, $user, ['can_self_approve' => false], ['can_self_approve' => true], 'consola');
            }
        });
        $this->info('Privilegio de autoaprobación: '.$user->username.' (solo él).');

        return self::SUCCESS;
    }
}
