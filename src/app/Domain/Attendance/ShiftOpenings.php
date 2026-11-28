<?php

namespace App\Domain\Attendance;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\AttendanceMark;
use App\Models\Employee;
use App\Models\ShiftAttendance;
use App\Models\ShiftOpening;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 2.22 · Apertura de turno: la secretaría abre el día, hala los ponches del ponchador y pasa lista
 * (presente con su hora de entrada, o ausente). El pase de lista crea la entrada de quien no ponchó;
 * si quien registra no puede aprobar asistencia, esa entrada queda por aprobar (regla de 2.15).
 */
class ShiftOpenings
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function forDate(Carbon $date): ?ShiftOpening
    {
        return ShiftOpening::whereDate('shift_date', $date)->first();
    }

    public function open(User $by): ShiftOpening
    {
        if (! $by->hasPermission('shift.open')) {
            throw new AccessControlException('No tiene permiso para abrir el turno.');
        }
        $shift = self::forDate(today());
        if ($shift) {
            return $shift;
        }
        $shift = ShiftOpening::create(['shift_date' => today()->toDateString(), 'opened_by' => $by->id, 'opened_at' => now()]);
        $this->audit->record('shift.opened', $by, $shift, null, ['shift_date' => today()->toDateString()]);

        return $shift;
    }

    /** Personal activo ese día, en orden alfabético. */
    public static function employees(Carbon $date): Collection
    {
        return Employee::where('status', 'active')
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $date))
            ->orderBy('first_name')->orderBy('last_name')->get();
    }

    /** Primer ponche propio del día (app, portal o ponchador) de cada empleado. */
    public static function punches(Carbon $date): Collection
    {
        return AttendanceMark::valid()->whereIn('source', LatePunches::SOURCES)
            ->whereBetween('marked_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->orderBy('marked_at')->orderBy('id')->get()->groupBy('employee_id')->map->first();
    }

    /**
     * @param  array<int|string, array{status?: ?string, time?: ?string}>  $rows
     * @return array{present: int, absent: int, errors: list<string>}
     */
    public function takeRoll(User $by, ShiftOpening $shift, array $rows): array
    {
        if (! $by->hasPermission('shift.open')) {
            throw new AccessControlException('No tiene permiso para pasar lista.');
        }
        if (! $shift->shift_date->isSameDay(today())) {
            throw new AccessControlException('Solo se pasa lista del turno de hoy.');
        }
        $result = ['present' => 0, 'absent' => 0, 'errors' => []];
        $date = $shift->shift_date->copy();
        $employees = self::employees($date)->keyBy('id');
        $done = $shift->attendance()->pluck('employee_id')->flip();
        $punches = self::punches($date);
        $pending = ! $by->hasPermission('attendance.approve');

        DB::transaction(function () use ($by, $shift, $rows, $date, $employees, $done, $punches, $pending, &$result) {
            foreach ($rows as $id => $row) {
                $status = (string) ($row['status'] ?? '');
                $employee = $employees[(int) $id] ?? null;
                if (! in_array($status, ['present', 'absent'], true) || ! $employee || isset($done[$employee->id])) {
                    continue;
                }
                if ($by->employee_id && $by->employee_id === $employee->id) {
                    $result['errors'][] = $employee->fullName().': su propia asistencia la registra otra persona.';

                    continue;
                }
                $markId = null;
                $entry = null;
                if ($status === 'present') {
                    $time = trim((string) ($row['time'] ?? ''));
                    if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                        $result['errors'][] = $employee->fullName().': escriba la hora de entrada.';

                        continue;
                    }
                    $entry = Carbon::parse($date->toDateString().' '.$time);
                    if ($entry->gt(now()->addMinute())) {
                        $result['errors'][] = $employee->fullName().': la hora de entrada no puede ser futura.';

                        continue;
                    }
                    $punch = $punches[$employee->id] ?? null;
                    $markId = $punch?->id ?? AttendanceMark::create([
                        'employee_id' => $employee->id, 'user_id' => $by->id, 'type' => 'in', 'marked_at' => $entry, 'source' => 'turno',
                        'note' => 'Pase de lista (apertura de turno)', 'approval' => $pending ? 'pending' : null,
                    ])->id;
                }
                ShiftAttendance::create(['shift_opening_id' => $shift->id, 'employee_id' => $employee->id, 'status' => $status,
                    'entry_at' => $entry, 'attendance_mark_id' => $markId, 'recorded_by' => $by->id, 'recorded_at' => now()]);
                $result[$status]++;
            }
            if ($result['present'] + $result['absent'] > 0) {
                $shift->forceFill(['roll_taken_at' => $shift->roll_taken_at ?? now(), 'roll_by' => $shift->roll_by ?? $by->id])->save();
                $this->audit->record('shift.roll', $by, $shift, null, ['present' => $result['present'], 'absent' => $result['absent'],
                    'approval' => $pending ? 'pending' : 'direct']);
            }
        });

        return $result;
    }
}
