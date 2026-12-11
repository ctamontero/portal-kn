<?php

namespace App\Domain\Attendance;

use App\Models\Employee;
use App\Models\WorkOrder;
use Illuminate\Support\Carbon;

/**
 * KPI de desempeño (2.7), por empleado y mes. Solo porcentajes, cantidades y tiempos: nunca montos.
 * Serán la base de «Métricas y Bonificaciones» (el cálculo del pago queda para el desarrollo futuro).
 *
 *  - Cumplimiento SLA: órdenes completadas a tiempo (antes de su vencimiento) / completadas.
 *  - Tiempo de respuesta: de asignada a «En trabajo» (promedio, horas).
 *  - Tiempo de resolución: de «En trabajo» a completada (promedio, horas).
 *  - Asistencia y puntualidad: del módulo de asistencia.
 */
class PerformanceService
{
    public function __construct(private readonly AttendanceService $attendance)
    {
    }

    public function forEmployee(Employee $employee, Carbon $month): array
    {
        $from = $month->copy()->startOfMonth();
        $to = $month->copy()->endOfMonth();
        $done = WorkOrder::forEmployee($employee->id)->where('status', 'completed')   // 2.33 · también como compañero de brigada
           
            ->whereBetween('completed_at', [$from, $to])->get(['id', 'assigned_at', 'started_at', 'completed_at', 'due_at']);
        $onTime = $done->filter(fn ($o) => ! $o->due_at || $o->completed_at->lte($o->due_at))->count();
        $avg = function ($pairs) {
            $h = $pairs->filter(fn ($p) => $p[0] && $p[1] && $p[1]->gte($p[0]))->map(fn ($p) => $p[0]->diffInMinutes($p[1]) / 60);

            return $h->isEmpty() ? null : round($h->avg(), 1);
        };
        $overdueOpen = WorkOrder::forEmployee($employee->id)->overdue()->count();
        $att = $this->attendance->summary($employee, $from, $to);

        return [
            'month' => $from->format('Y-m'),
            'orders_completed' => $done->count(),
            'sla_pct' => $done->count() ? round($onTime * 100 / $done->count(), 1) : null,
            'response_hours' => $avg($done->map(fn ($o) => [$o->assigned_at, $o->started_at])),
            'resolution_hours' => $avg($done->map(fn ($o) => [$o->started_at, $o->completed_at])),
            'overdue_open' => $overdueOpen,
            'attendance_pct' => $att['attendance_pct'],
            'punctuality_pct' => $att['punctuality_pct'],
            'absent' => $att['absent'],
            'late' => $att['late'],
        ];
    }

    /** Lo que ve el propio empleado en «Métricas y Bonificaciones»: solo porcentajes. */
    public function selfItems(Employee $employee, Carbon $month): array
    {
        $k = $this->forEmployee($employee, $month);
        $items = [];
        if ($employee->user?->hasPermission('orders.own')) {
            $items[] = ['key' => 'sla', 'label' => 'Órdenes a tiempo (SLA)', 'value' => $k['sla_pct'], 'detail' => $k['orders_completed'].' completada(s)'];
        }
        $items[] = ['key' => 'attendance', 'label' => 'Asistencia', 'value' => $k['attendance_pct'], 'detail' => null];
        $items[] = ['key' => 'punctuality', 'label' => 'Puntualidad', 'value' => $k['punctuality_pct'], 'detail' => null];

        return $items;
    }
}
