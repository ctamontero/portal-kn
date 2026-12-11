<?php

namespace App\Domain\Tracking;

use App\Models\EmployeeLocation;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Horario y registro de ubicaciones de técnicos.
 * Horario por defecto: lunes a sábado, 8:00 a 20:00 (hora de la empresa), cada 5 minutos.
 */
class LocationTracker
{
    /** Datos GPS enviados por el teléfono junto con un paso (o null si no hay o no son válidos). */
    public static function fromRequest(Request $request): ?array
    {
        $lat = $request->input('gps_lat');
        $lng = $request->input('gps_lng');
        if (! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }
        $acc = $request->input('gps_acc');

        return ['lat' => round($lat, 7), 'lng' => round($lng, 7), 'acc' => is_numeric($acc) ? (int) min(100000, max(0, $acc)) : null];
    }

    public function inWindow(?Carbon $at = null): bool
    {
        $at ??= now();
        $cfg = config('portalkn.locations');
        if (! in_array((int) $at->dayOfWeekIso, $cfg['days'], true)) {
            return false;
        }
        $minutes = $at->hour * 60 + $at->minute;

        return $minutes >= self::toMinutes($cfg['from']) && $minutes < self::toMinutes($cfg['to']);
    }

    /**
     * Guarda la ubicación periódica. $at es la hora en que el teléfono la tomó (la app las guarda
     * sin señal y las envía después). Devuelve false si cae fuera de horario o muy cerca de otra.
     */
    public function periodic(User $user, array $gps, ?Carbon $at = null): bool
    {
        $at ??= now();
        $employee = $user->employee;
        if (! $employee || ! $this->inWindow($at) || $at->gt(now()->addMinutes(2))
            || $at->lt(now()->subHours((int) config('portalkn.mobile.location_backlog_hours', 48)))) {
            return false;
        }
        // 2.34 · con una orden en camino o en trabajo, la app manda la ubicación cada minuto (para el tablero en vivo)
        $active = WorkOrder::forEmployee($employee->id)->whereIn('status', ['en_route', 'in_progress'])->exists();
        $gap = $active ? max(30, (int) config('portalkn.locations.active_interval_minutes', 1) * 60 - 15) : max(60, ((int) config('portalkn.locations.interval_minutes') - 1) * 60);
        $near = EmployeeLocation::where('employee_id', $employee->id)->where('source', 'periodic')
            ->whereBetween('recorded_at', [$at->copy()->subSeconds($gap)->addSecond(), $at->copy()->addSeconds($gap)->subSecond()])->exists();
        if ($near) {
            return false; // otra pestaña o un reenvío ya la registró
        }
        EmployeeLocation::create([
            'employee_id' => $employee->id, 'user_id' => $user->id, 'source' => 'periodic',
            'latitude' => $gps['lat'], 'longitude' => $gps['lng'], 'accuracy' => $gps['acc'], 'recorded_at' => $at,
        ]);

        return true;
    }

    /** Ubicación al marcar un paso de una orden (sin restricción de horario). */
    public function step(User $user, WorkOrder $order, string $step, array $gps): void
    {
        if (! $user->employee_id) {
            return;
        }
        EmployeeLocation::create([
            'employee_id' => $user->employee_id, 'user_id' => $user->id, 'source' => 'step', 'work_order_id' => $order->id,
            'step' => $step, 'latitude' => $gps['lat'], 'longitude' => $gps['lng'], 'accuracy' => $gps['acc'], 'recorded_at' => now(),
        ]);
    }

    /**
     * 2.35 · ¿Puede ver la ubicación de ese empleado? Hace falta el permiso de ver ubicaciones, y la de un superusuario
     * solo la ve otro superusuario.
     */
    public static function canSee(?User $viewer, ?\App\Models\Employee $employee): bool
    {
        if (! $viewer || ! $viewer->hasPermission('locations.view')) {
            return false;
        }

        return $viewer->isSuperuser() || ! ($employee?->user?->isSuperuser() ?? false);
    }

    /** Para el navegador: días, horas y frecuencia. */
    public function schedule(): array
    {
        $cfg = config('portalkn.locations');

        return ['days' => $cfg['days'], 'from' => self::toMinutes($cfg['from']), 'to' => self::toMinutes($cfg['to']),
            'interval' => (int) $cfg['interval_minutes'], 'active_interval' => (int) ($cfg['active_interval_minutes'] ?? 1)];
    }

    private static function toMinutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm) + [1 => 0]);

        return $h * 60 + $m;
    }
}
