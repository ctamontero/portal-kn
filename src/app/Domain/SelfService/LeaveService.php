<?php

namespace App\Domain\SelfService;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Integration\Push\PushNotifier;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Permisos y vacaciones (2.6). Un nivel de aprobación: encargado, gerente o superusuario
 * (permiso leave.approve). Nadie decide su propia solicitud.
 * Saldo de vacaciones: lo calcula el portal por la fecha de ingreso (Código de Trabajo, art. 177);
 * las aprobadas se ofrecen al SICF por la API firmada para la nómina.
 */
class LeaveService
{
    public function __construct(private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    public function request(User $user, array $data): LeaveRequest
    {
        $employee = $this->ownEmployee($user);
        $start = Carbon::parse($data['start_date'])->startOfDay();
        if ($data['type'] === 'vacaciones') {
            // 2.8 · Vacaciones: solo la fecha inicial; los días salen del saldo según el tiempo en la empresa.
            if (! self::isWorkday($employee, $start)) {
                throw new AccessControlException('La fecha inicial debe ser un día laborable.');
            }
            $balance = $this->balance($employee, $start);
            if (! $balance['eligible']) {
                throw new AccessControlException($balance['message']);
            }
            $n = $balance['available'] - $balance['pending'];
            if ($n < 1) {
                throw new AccessControlException('Ya usó o pidió todos los días de vacaciones de su último año trabajado.');
            }
            $end = self::endAfterWorkdays($employee, $start, $n);
        } else {
            $end = Carbon::parse($data['end_date'] ?? $data['start_date'])->startOfDay();
        }
        if ($end->lt($start)) {
            throw new AccessControlException('La fecha final no puede ser antes de la inicial.');
        }
        if ($start->lt(now()->startOfDay()->subDays(30))) {
            throw new AccessControlException('No se pueden pedir permisos de hace más de 30 días.');
        }
        if ($end->gt(now()->addDays((int) config('portalkn.leave.max_days_ahead', 365)))) {
            throw new AccessControlException('La fecha está demasiado lejos.');
        }
        $days = self::workdaysBetween($start, $end, $employee);
        if ($days < 1) {
            throw new AccessControlException('Las fechas elegidas no tienen días laborables.');
        }
        $overlap = $this->overlaps($employee->id, $start, $end);
        if ($overlap) {
            throw new AccessControlException('Ya tiene una solicitud pendiente o aprobada en esas fechas.');
        }

        $earned = $data['type'] === 'vacaciones' ? ['earned_from' => $balance['earned_from'], 'earned_to' => $balance['earned_to']] : [];

        return DB::transaction(function () use ($user, $employee, $data, $start, $end, $days, $earned) {
            $leave = LeaveRequest::create($earned + [
                'employee_id' => $employee->id, 'user_id' => $user->id, 'type' => $data['type'],
                'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'days' => $days,
                'requested_start_date' => $start->toDateString(), 'requested_end_date' => $end->toDateString(), 'requested_days' => $days,
                'reason' => trim($data['reason']), 'status' => 'pending',
            ]);
            $this->audit->record('leave.requested', $user, $leave, null, $leave->only(['type', 'start_date', 'end_date', 'days', 'earned_from', 'earned_to']));

            return $leave;
        });
    }

    public function cancel(User $user, LeaveRequest $leave): void
    {
        if ($leave->user_id !== $user->id) {
            throw new AccessControlException('Solo quien la pidió puede cancelarla.');
        }
        if (! $leave->isPending()) {
            throw new AccessControlException('Solo se cancelan solicitudes pendientes.');
        }
        $leave->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        $this->audit->record('leave.cancelled', $user, $leave);
    }

    /**
     * 2.8 · La gerencia (permiso leave.edit) cambia las fechas de una solicitud pendiente o aprobada que aún no termina.
     * Los días se recalculan con el horario del empleado y los feriados.
     */
    public function reschedule(User $by, LeaveRequest $leave, string $startDate, ?string $endDate, ?string $note = null): void
    {
        if (! $by->hasPermission('leave.edit')) {
            throw new AccessControlException('Solo la gerencia puede cambiar las fechas.');
        }
        if ($leave->user_id === $by->id || ($by->employee_id && $leave->employee_id === $by->employee_id)) {
            throw new AccessControlException('No puede cambiar las fechas de su propia solicitud.');
        }
        if (! in_array($leave->status, ['pending', 'approved'], true) || $leave->end_date->lt(today())) {
            throw new AccessControlException('Solo se cambian solicitudes pendientes o aprobadas que no han terminado.');
        }
        $employee = $leave->employee;
        $start = Carbon::parse($startDate)->startOfDay();
        $end = $endDate ? Carbon::parse($endDate)->startOfDay()
            : ($leave->type === 'vacaciones' ? self::endAfterWorkdays($employee, $start, max(1, $leave->days)) : $start->copy());
        if ($end->lt($start)) {
            throw new AccessControlException('La fecha final no puede ser antes de la inicial.');
        }
        $days = self::workdaysBetween($start, $end, $employee);
        if ($days < 1) {
            throw new AccessControlException('Las fechas elegidas no tienen días laborables.');
        }
        if ($this->overlaps($employee->id, $start, $end, $leave->id)) {
            throw new AccessControlException('Esas fechas chocan con otra solicitud del empleado.');
        }
        $before = ['start_date' => $leave->start_date->toDateString(), 'end_date' => $leave->end_date->toDateString(), 'days' => $leave->days];
        $leave->update(['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'days' => $days]);
        $after = ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'days' => $days];
        $this->audit->record('leave.rescheduled', $by, $leave, $before, $after, $note);
        try {
            $this->push->toUser($leave->user_id, 'Cambiaron las fechas de su solicitud',
                $leave->typeLabel().': del '.$start->format('d/m').' al '.$end->format('d/m').' ('.$days.' días)',
                ['type' => 'leave_decided', 'leave_id' => (string) $leave->id], 'avisos');
        } catch (\Throwable) {
            // sin aviso no se deshace el cambio
        }
    }

    public function decide(User $approver, LeaveRequest $leave, bool $approve, ?string $note = null, ?int $days = null): void
    {
        if (! $approver->hasPermission('leave.approve')) {
            throw new AccessControlException('No tiene permiso para aprobar solicitudes.');
        }
        if ($leave->user_id === $approver->id || ($approver->employee_id && $leave->employee_id === $approver->employee_id)) {
            throw new AccessControlException('No puede decidir su propia solicitud; debe hacerlo otra persona.');
        }
        DB::transaction(function () use ($approver, $leave, $approve, $note, $days) {
            $locked = LeaveRequest::lockForUpdate()->findOrFail($leave->id);
            if (! $locked->isPending()) {
                throw new AccessControlException('Esta solicitud ya fue '.mb_strtolower($locked->statusLabel()).'.');
            }
            if (! $approve && mb_strlen(trim((string) $note)) < 5) {
                throw new AccessControlException('Escriba el motivo del rechazo.');
            }
            $before = $locked->only(['status', 'days']);
            $locked->update([
                'status' => $approve ? 'approved' : 'rejected',
                'days' => $approve && $days ? max(1, min($days, $locked->days)) : $locked->days,
                'decided_by' => $approver->id, 'decided_at' => now(),
                'decision_note' => $note ? mb_substr(trim($note), 0, 500) : null,
            ]);
            $this->audit->record($approve ? 'leave.approved' : 'leave.rejected', $approver, $locked, $before,
                $locked->only(['status', 'days']), $locked->decision_note);
            $leave->setRawAttributes($locked->getAttributes(), true);
        });
        try {
            $this->push->toUser($leave->user_id, 'Solicitud '.mb_strtolower($leave->statusLabel()),
                $leave->typeLabel().' del '.$leave->start_date->format('d/m').($leave->days > 1 ? ' al '.$leave->end_date->format('d/m') : ''),
                ['type' => 'leave_decided', 'leave_id' => (string) $leave->id], 'avisos');
        } catch (\Throwable) {
            // un aviso fallido no deshace la decisión
        }
    }

    /**
     * 2.15 · Saldo de vacaciones. Se ganan con cada año de servicio CUMPLIDO (art. 177 CT: 14 días laborables desde 1 año,
     * 18 desde 5 años) y se disfrutan durante el año siguiente. Ejemplo: ingreso 01/10/2025 → el 1.er año trabajado va del
     * 01/10/2025 al 30/09/2026 y esos 14 días se toman entre el 01/10/2026 y el 30/09/2027.
     * Menos de 1 año: aún sin derecho. Los días no usados de años anteriores al portal no se arrastran aquí.
     */
    public function balance(Employee $employee, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();
        if (! $employee->hire_date) {
            return ['eligible' => false, 'message' => 'Su ficha no tiene fecha de ingreso; pídale a la oficina que la complete.'];
        }
        $hire = $employee->hire_date->copy()->startOfDay();
        $years = (int) $hire->diffInYears($asOf);
        if ($years < 1) {
            return ['eligible' => false, 'from' => $hire->copy()->addYear()->toDateString(),
                'message' => 'Aún no cumple su primer año de servicio: tendrá derecho a vacaciones desde el '.$hire->copy()->addYear()->format('d/m/Y').'.'];
        }
        $earnedFrom = $hire->copy()->addYears($years - 1);
        $earnedTo = $hire->copy()->addYears($years)->subDay();
        $periodStart = $earnedTo->copy()->addDay();           // desde aquí se disfrutan
        $periodEnd = $periodStart->copy()->addYear()->subDay();
        $entitled = $years >= (int) config('portalkn.leave.senior_years', 5)
            ? (int) config('portalkn.leave.vacation_days_senior', 18) : (int) config('portalkn.leave.vacation_days', 14);
        $base = LeaveRequest::where('employee_id', $employee->id)->where('type', 'vacaciones')
            ->where(fn ($q) => $q->whereDate('earned_from', $earnedFrom->toDateString())
                ->orWhere(fn ($w) => $w->whereNull('earned_from')->whereDate('start_date', '>=', $periodStart)->whereDate('start_date', '<=', $periodEnd)));
        $used = (int) (clone $base)->where('status', 'approved')->sum('days');
        $pending = (int) (clone $base)->where('status', 'pending')->sum('days');
        $available = max(0, $entitled - $used);

        return [
            'eligible' => true, 'years' => $years, 'earned_from' => $earnedFrom->toDateString(), 'earned_to' => $earnedTo->toDateString(),
            'period_start' => $periodStart->toDateString(), 'period_end' => $periodEnd->toDateString(),
            'entitled' => $entitled, 'used' => $used, 'pending' => $pending, 'available' => $available,
            'message' => "Por el {$years}.º año trabajado (del {$earnedFrom->format('d/m/Y')} al {$earnedTo->format('d/m/Y')}): {$entitled} días, "
                ."usados {$used}, disponibles {$available}. Se disfrutan del {$periodStart->format('d/m/Y')} al {$periodEnd->format('d/m/Y')}.",
        ];
    }

    /**
     * Días laborables entre dos fechas, ambas incluidas: los días con horario del empleado (o lunes a sábado
     * si no hay empleado) que no son feriados.
     */
    public static function workdaysBetween(Carbon $start, Carbon $end, ?Employee $employee = null): int
    {
        $days = 0;
        for ($d = $start->copy(); $d->lte($end) && $d->diffInDays($start, true) < 400; $d->addDay()) {
            $days += self::isWorkday($employee, $d) ? 1 : 0;
        }

        return $days;
    }

    public static function isWorkday(?Employee $employee, Carbon $day): bool
    {
        $schedule = $employee?->schedule();
        $works = $schedule ? (bool) $schedule->shiftOn($day->copy()->startOfDay())
            : in_array($day->dayOfWeekIso, config('portalkn.leave.workdays', [1, 2, 3, 4, 5, 6]), true);

        return $works && ! Holiday::whereDate('date', $day->toDateString())->exists();
    }

    /** Fecha en que se cumplen $n días laborables desde $start (incluido). */
    public static function endAfterWorkdays(Employee $employee, Carbon $start, int $n): Carbon
    {
        $d = $start->copy()->startOfDay();
        $count = 0;
        for ($i = 0; $i < 400; $i++) {
            if (self::isWorkday($employee, $d)) {
                $count++;
                if ($count >= $n) {
                    return $d;
                }
            }
            $d->addDay();
        }

        return $d;
    }

    private function overlaps(int $employeeId, Carbon $start, Carbon $end, ?int $except = null): bool
    {
        return LeaveRequest::where('employee_id', $employeeId)->whereIn('status', ['pending', 'approved'])
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)->exists();
    }

    private function ownEmployee(User $user): Employee
    {
        $employee = $user->employee;
        if (! $employee) {
            throw new AccessControlException('Su usuario no está enlazado con una ficha de empleado.');
        }
        if (! $employee->isActive()) {
            throw new AccessControlException('Su ficha no está activa.');
        }

        return $employee;
    }
}
