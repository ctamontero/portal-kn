<?php

namespace App\Domain\Orders;

use App\Models\Employee;
use App\Models\Holiday;
use App\Models\OrderSetting;
use App\Models\WorkOrder;
use App\Models\WorkSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 2.32 · Reloj de las órdenes: el SLA corre desde «En camino»; una orden asignada que pasa N horas laborables
 * sin salir genera alerta; las alertas (sin salir y vencidas) se repiten cada M minutos, solo en horario laboral
 * (horario del técnico o el de la empresa, sin días feriados).
 */
class OrderClock
{
    private OrderSetting $settings;

    /** @var array<int, WorkSchedule|null> */
    private array $schedules = [];

    /** @var array<string, bool>|null */
    private ?array $holidays = null;

    public function __construct()
    {
        $this->settings = OrderSetting::current();
    }

    public function settings(): OrderSetting
    {
        return $this->settings;
    }

    private function schedule(?Employee $employee): ?WorkSchedule
    {
        $key = (int) ($employee?->work_schedule_id ?? 0);
        if (! array_key_exists($key, $this->schedules)) {
            $this->schedules[$key] = ($key ? WorkSchedule::find($key) : null) ?? WorkSchedule::default();
        }

        return $this->schedules[$key];
    }

    private function isHoliday(Carbon $day): bool
    {
        $this->holidays ??= Holiday::where('date', '>=', now()->subDays(60)->toDateString())->pluck('date')
            ->mapWithKeys(fn ($d) => [Carbon::parse($d)->toDateString() => true])->all();

        return isset($this->holidays[$day->toDateString()]);
    }

    /** Minutos que cuentan entre dos momentos: laborables (si así está configurado) o corridos. */
    public function minutesBetween(Carbon $from, Carbon $to, ?Employee $employee = null): int
    {
        if ($to->lte($from)) {
            return 0;
        }
        $schedule = $this->settings->business_hours_only ? $this->schedule($employee) : null;
        if (! $schedule) {
            return (int) floor($from->diffInMinutes($to));
        }
        $total = 0;
        $day = $from->copy()->startOfDay();
        for ($i = 0; $i < 62 && $day->lte($to); $i++, $day->addDay()) {
            if ($this->isHoliday($day) || ! ($shift = $schedule->shiftOn($day->copy()))) {
                continue;
            }
            $start = $shift['start']->max($from);
            $end = $shift['end']->min($to);
            if ($end->gt($start)) {
                $total += (int) floor($start->diffInMinutes($end));
            }
        }

        return $total;
    }

    /** ¿Es horario laboral ahora para ese empleado? (siempre sí si se cuentan horas corridas o no hay horario). */
    public function isWorkingTime(?Employee $employee = null, ?Carbon $at = null): bool
    {
        $at ??= now();
        $schedule = $this->settings->business_hours_only ? $this->schedule($employee) : null;
        if (! $schedule) {
            return true;
        }
        if ($this->isHoliday($at)) {
            return false;
        }
        $shift = $schedule->shiftOn($at->copy()->startOfDay());

        return $shift !== null && $at->between($shift['start'], $shift['end']);
    }

    /** Asignada y sin marcar «En camino» por más de las horas configuradas. */
    public function isUnstarted(WorkOrder $order): bool
    {
        return $order->status === 'assigned' && $order->assigned_at
            && $this->minutesBetween($order->assigned_at, now(), $order->technician) >= $this->settings->unstarted_hours * 60;
    }

    /** Horas (laborables o corridas) que lleva asignada sin salir. */
    public function hoursWaiting(WorkOrder $order): float
    {
        return $order->assigned_at ? round($this->minutesBetween($order->assigned_at, now(), $order->technician) / 60, 1) : 0.0;
    }

    /**
     * Órdenes con alerta: sin salir y vencidas.
     *
     * @return array{unstarted: Collection<int, WorkOrder>, overdue: Collection<int, WorkOrder>}
     */
    public function alerts(?int $employeeId = null): array
    {
        $base = fn () => WorkOrder::with(['technician', 'type'])->when($employeeId, fn ($q) => $q->where('assigned_employee_id', $employeeId));
        $unstarted = $base()->where('status', 'assigned')->whereNotNull('assigned_at')
            ->where('assigned_at', '<=', now()->subHours(max(1, $this->settings->unstarted_hours)))   // filtro previo: horas corridas ≥ laborables
            ->orderBy('assigned_at')->get()->filter(fn (WorkOrder $o) => $this->isUnstarted($o))->values();
        $overdue = $base()->overdue()->orderBy('due_at')->get();

        return ['unstarted' => $unstarted, 'overdue' => $overdue];
    }

    /** Ids de las órdenes sin salir dentro de una lista (para marcarlas en las vistas sin consultar una por una). */
    public function unstartedIds(iterable $orders): array
    {
        $ids = [];
        foreach ($orders as $o) {
            if ($o->status === 'assigned' && $o->assigned_at && $o->assigned_at->lte(now()->subHours(max(1, $this->settings->unstarted_hours)))
                && $this->isUnstarted($o)) {
                $ids[] = $o->id;
            }
        }

        return $ids;
    }
}
