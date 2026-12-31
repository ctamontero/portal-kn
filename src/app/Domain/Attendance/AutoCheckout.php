<?php

namespace App\Domain\Attendance;

use App\Domain\Audit\AuditLogger;
use App\Integration\Push\PushNotifier;
use App\Models\AttendanceMark;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 2.51 · Salida automática de los técnicos: de lunes a viernes a las 6:10 p. m. y los sábados a la 1:10 p. m. (configurable),
 * a quien entró y no ha marcado su salida se le registra en el ponchador a esa hora. Se le avisa y se cierra su sesión
 * en el portal y en la app (Kamsys MDM bloquea el teléfono al no haber sesión). Si sigue en una asignación, vuelve a
 * entrar y avisa a su supervisor; si vuelve a marcar entrada después de esa hora, ya no se le cierra de nuevo ese día.
 */
class AutoCheckout
{
    public const MESSAGE = 'Su salida ha sido registrada en el ponchador. Si está en medio de una asignación aún, vuelva a ingresar y notifique a su supervisor inmediato.';

    public function __construct(private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    /** Hora de corte del día (null si ese día no hay salida automática: domingo o desactivada). */
    public static function cutoff(Carbon $day): ?Carbon
    {
        $cfg = (array) config('portalkn.attendance.auto_checkout', []);
        if (! ($cfg['enabled'] ?? true)) {
            return null;
        }
        $at = match (true) {
            $day->isSaturday() => $cfg['saturday'] ?? '13:10',
            $day->isSunday() => null,
            default => $cfg['weekdays'] ?? '18:10',
        };
        if (! is_string($at) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at)) {
            return null;
        }

        return $day->copy()->setTimeFromTimeString($at.':00');
    }

    /** Corre cada minuto: después de la hora de corte, cierra a quien sigue sin salida. @return int cuántas salidas registró */
    public function run(?Carbon $now = null): int
    {
        $now ??= now();
        $cutoff = self::cutoff($now);
        if (! $cutoff || $now->lt($cutoff)) {
            return 0;
        }
        $done = 0;
        $employees = Employee::with('user')->where('status', 'active')->whereHas('user')->get()
            ->filter(fn (Employee $e) => $e->user->is_active && $e->user->hasPermission('orders.own'));
        foreach ($employees as $employee) {
            if ($this->closeIfOpen($employee, $cutoff)) {
                $done++;
            }
        }

        return $done;
    }

    /** ¿Entró antes del corte y no ha marcado salida? (Solo cuenta lo marcado antes de la hora de corte.) */
    public static function isOpen(Employee $employee, Carbon $cutoff): bool
    {
        $marks = AttendanceMark::valid()->where('employee_id', $employee->id)
            ->whereBetween('marked_at', [$cutoff->copy()->startOfDay(), $cutoff])->orderBy('marked_at')->orderBy('id')->get();
        if ($marks->isEmpty()) {
            return false;
        }
        // Ya se le registró la salida automática hoy
        if ($marks->contains(fn ($m) => $m->source === 'auto')) {
            return false;
        }
        $own = $marks->where('source', '!=', 'turno');
        $last = $own->last();
        if ($last && in_array($last->type, ['in', 'out'], true)) {
            return $last->type === 'in';
        }

        // Reloj biométrico o pase de lista: una sola marca en el día es solo la entrada
        return $marks->count() === 1;
    }

    private function closeIfOpen(Employee $employee, Carbon $cutoff): bool
    {
        $user = $employee->user;
        $mark = DB::transaction(function () use ($employee, $cutoff) {
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            if (! self::isOpen($employee, $cutoff)) {
                return null;
            }

            return AttendanceMark::create(['employee_id' => $employee->id, 'user_id' => null, 'type' => 'out', 'marked_at' => $cutoff,
                'source' => 'auto', 'note' => 'Salida automática a las '.$cutoff->format('g:i a').': no había marcado su salida.']);
        });
        if (! $mark) {
            return false;
        }
        $this->audit->record('attendance.auto_checkout', null, $mark, null, ['employee_id' => $employee->id, 'marked_at' => $cutoff->toDateTimeString()]);
        $this->logout($user, self::MESSAGE);

        return true;
    }

    /** Avisa en el teléfono y cierra las sesiones: la del portal al próximo clic, la de la app al instante. */
    public function logout(User $user, string $message): void
    {
        try {
            $this->push->toUser($user->id, 'Salida registrada', $message, ['type' => 'auto_checkout', 'body' => $message], 'avisos', 'auto-checkout');
        } catch (\Throwable) {
        }
        $user->forceFill(['logout_notice' => $message, 'logout_notice_at' => now()])->save();
        DeviceToken::where('user_id', $user->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoke_reason' => 'auto_checkout', 'fcm_token' => null, 'updated_at' => now()]);
    }
}
