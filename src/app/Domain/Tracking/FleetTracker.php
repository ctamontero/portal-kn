<?php

namespace App\Domain\Tracking;

use App\Domain\Audit\AuditLogger;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 2.36 · Flota en uso: el teléfono de la empresa con el que el técnico entró a la app. El número de la flota es la etiqueta
 * del teléfono en Kamsys MDM (el MDM se la pasa a Kamsys Agents). Se avisa a la oficina y se muestra en «Brigadas del día».
 */
class FleetTracker
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function clean(?string $label): ?string
    {
        $label = trim(preg_replace('/\s+/u', ' ', (string) $label));

        return $label === '' || $label === 'null' ? null : mb_substr($label, 0, 60);
    }

    /** Lo llama la app al iniciar sesión y en cada uso (cabecera X-KN-Fleet). Avisa solo cuando cambia o es la primera vez del día. */
    public function seen(User $user, DeviceToken $device, ?string $label, string $via = 'app'): void
    {
        $label = self::clean($label);
        if (! $label) {
            return;
        }
        if ($device->fleet_label !== $label) {
            $device->forceFill(['fleet_label' => $label])->saveQuietly();
        }
        $employee = $user->employee;
        if (! $employee || ($employee->fleet_label === $label && $employee->fleet_at?->isToday())) {
            return;
        }
        // la flota la usa una sola persona a la vez
        Employee::where('fleet_label', $label)->whereKeyNot($employee->id)->update(['fleet_label' => null, 'fleet_at' => null]);
        $before = ['fleet' => $employee->fleet_label];
        $employee->forceFill(['fleet_label' => $label, 'fleet_at' => now()])->saveQuietly();
        $this->audit->record('fleet.in_use', $user, $employee, $before, ['fleet' => $label], "inició sesión en la app ({$via})");
        $this->notifyOffice($employee, $label);
    }

    /** Desde el middleware de la app: como mucho una revisión por teléfono y día (o si cambia la etiqueta). */
    public function fromRequest(User $user, DeviceToken $device, ?string $header): void
    {
        $label = self::clean($header);
        if (! $label) {
            return;
        }
        if ($device->fleet_label === $label && ! Cache::add('fleet-seen:'.$device->id.':'.today()->toDateString(), 1, now()->endOfDay())) {
            return;
        }
        $this->seen($user, $device, $label, 'uso');
    }

    private function notifyOffice(Employee $employee, string $label): void
    {
        try {
            $push = app(\App\Integration\Push\PushNotifier::class);
            if (! $push->enabled()) {
                return;
            }
            User::where('is_active', true)->get()->filter(fn (User $u) => $u->hasPermission('orders.manage') && $u->employee_id !== $employee->id)
                ->each(fn (User $u) => $push->toUser($u->id, '📱 Flota en uso', $employee->fullName().' está usando la flota '.$label.'.',
                    ['type' => 'fleet', 'employee_id' => (string) $employee->id], 'avisos'));
        } catch (\Throwable $e) {
            Log::warning('Portal KN flota: '.$e->getMessage());
        }
    }

    /** Flotas en uso hoy, para la oficina. */
    public static function today(): \Illuminate\Support\Collection
    {
        return Employee::whereNotNull('fleet_label')->where('fleet_at', '>=', today())->orderByDesc('fleet_at')->get(['id', 'first_name', 'last_name', 'fleet_label', 'fleet_at']);
    }
}
