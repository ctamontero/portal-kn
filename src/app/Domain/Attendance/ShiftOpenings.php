<?php

namespace App\Domain\Attendance;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\AttendanceMark;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\ShiftAttendance;
use App\Models\ShiftOpening;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Apertura de turno.
 *  2.22 · La secretaría abre el día, hala los ponches del ponchador y pasa lista (presente con su hora, o ausente). El pase de
 *         lista crea la entrada de quien no ponchó; si quien registra no puede aprobar asistencia, esa entrada queda por aprobar.
 *  2.30 · Todo en un solo paso: «Abrir turno» habilita la pantalla; quien abre poncha su propia entrada con un botón; se pasa
 *         lista y se anota el efectivo de apertura (caja chica y caja general); «Confirmar apertura de turno» guarda todo de una
 *         vez y ya no se modifica. «Cancelar y salir» no guarda nada. Solo un superusuario reabre un turno, y solo del mes en curso.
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

    /** El turno de hoy, abierto y sin confirmar (para halar el ponchador, subir el archivo o ponchar). */
    public function editableToday(User $by): ShiftOpening
    {
        if (! $by->hasPermission('shift.open')) {
            throw new AccessControlException('No tiene permiso para abrir el turno.');
        }
        $shift = self::forDate(today());
        if (! $shift) {
            throw new AccessControlException('Primero presione «Abrir turno».');
        }
        if (! $shift->isEditable()) {
            throw new AccessControlException('La apertura de hoy ya está confirmada y no se modifica.');
        }

        return $shift;
    }

    /**
     * Personal del pase de lista: activo ese día, que poncha y que la secretaría ve (Configuraciones → Apertura de turno).
     * Quien abre el turno ve siempre su propia fila si poncha.
     */
    public static function employees(Carbon $date, ?User $viewer = null): Collection
    {
        $own = $viewer?->employee_id;

        return Employee::where('status', 'active')
            ->where(fn ($q) => $q->whereNull('hire_date')->orWhereDate('hire_date', '<=', $date))
            ->where('punches', true)
            ->where(fn ($q) => $q->where('shift_visible', true)->when($own, fn ($w) => $w->orWhere('id', $own)))
            ->orderBy('first_name')->orderBy('last_name')->get();
    }

    /** Primer ponche propio del día (app, portal o ponchador) de cada empleado. */
    public static function punches(Carbon $date): Collection
    {
        return AttendanceMark::valid()->whereIn('source', LatePunches::SOURCES)
            ->whereBetween('marked_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->orderBy('marked_at')->orderBy('id')->get()->groupBy('employee_id')->map->first();
    }

    /** ¿La fila de este empleado es la de quien está llenando (y la llena con su propio ponche)? */
    public static function isOwnRow(?User $by, ShiftOpening $shift, int $employeeId): bool
    {
        return $by?->employee_id === $employeeId && $shift->shift_date->isSameDay(today());
    }

    /**
     * Guarda el pase de lista y el efectivo de apertura, y confirma (todo o nada).
     *
     * @param  array<int|string, array{status?: ?string, time?: ?string}>  $rows
     * @return array{present: int, absent: int, errors: list<string>}
     */
    public function confirm(User $by, ShiftOpening $shift, array $rows, mixed $petty, mixed $general): array
    {
        if (! $by->hasPermission('shift.open')) {
            throw new AccessControlException('No tiene permiso para abrir el turno.');
        }
        if (! $shift->isEditable()) {
            throw new AccessControlException('Esta apertura ya está confirmada. Solo un superusuario la puede reabrir.');
        }
        if ($shift->reopened_at === null && ! $shift->shift_date->isSameDay(today())) {
            throw new AccessControlException('Solo se confirma la apertura de hoy.');
        }
        $settings = AttendanceSetting::current();
        $date = $shift->shift_date->copy();
        $employees = self::employees($date, $by);
        $roll = $shift->attendance()->get()->keyBy('employee_id');
        $punches = self::punches($date);
        $pending = ! $by->hasPermission('attendance.approve');
        $errors = [];
        $plan = [];

        foreach ($employees as $e) {
            $row = $rows[$e->id] ?? [];
            if (self::isOwnRow($by, $shift, $e->id)) {
                $punch = $punches[$e->id] ?? null;
                if ($punch) {
                    $plan[$e->id] = ['present', $punch->marked_at->copy()->second(0)];
                } elseif ($settings->shift_require_all) {
                    $errors[] = $e->fullName().': ponche su entrada con el botón «Ponchar».';
                }

                continue;
            }
            $status = (string) ($row['status'] ?? '');
            if (! in_array($status, ['present', 'absent'], true)) {
                if ($settings->shift_require_all) {
                    $errors[] = $e->fullName().': marque presente o ausente.';
                }

                continue;
            }
            if ($status === 'absent') {
                $plan[$e->id] = ['absent', null];

                continue;
            }
            $time = trim((string) ($row['time'] ?? ''));
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                $errors[] = $e->fullName().': escriba la hora de entrada.';

                continue;
            }
            $entry = Carbon::parse($date->toDateString().' '.$time);
            if ($entry->gt(now()->addMinute())) {
                $errors[] = $e->fullName().': la hora de entrada no puede ser futura.';

                continue;
            }
            $plan[$e->id] = ['present', $entry];
        }
        $cash = [];
        foreach (['petty_cash_open' => [$petty, 'efectivo en caja chica'], 'general_cash_open' => [$general, 'efectivo en caja general']] as $field => [$raw, $label]) {
            $v = Money::normalize($raw);
            if ($v === null || $v === '') {
                if ($settings->shift_require_cash) {
                    $errors[] = 'Escriba el '.$label.' (monto de apertura).';
                }
                $cash[$field] = null;
            } elseif (! is_numeric($v) || (float) $v < 0 || (float) $v > 99999999) {
                $errors[] = 'El '.$label.' no es un monto válido.';
            } else {
                $cash[$field] = round((float) $v, 2);
            }
        }
        $result = ['present' => 0, 'absent' => 0, 'errors' => $errors];
        if ($errors) {
            return $result;   // no se guarda nada
        }

        DB::transaction(function () use ($by, $shift, $plan, $roll, $punches, $pending, $cash, &$result) {
            $reopened = $shift->reopened_at !== null;
            foreach ($plan as $employeeId => [$status, $entry]) {
                $old = $roll[$employeeId] ?? null;
                $oldMark = $old?->attendance_mark_id ? AttendanceMark::find($old->attendance_mark_id) : null;
                $markId = null;
                if ($status === 'present') {
                    $punch = $punches[$employeeId] ?? null;
                    if ($punch) {
                        $markId = $punch->id;
                    } elseif ($oldMark && $oldMark->source === 'turno' && ! $oldMark->voided_at) {
                        if (! $oldMark->marked_at->equalTo($entry)) {
                            $oldMark->update(['marked_at' => $entry, 'approval' => $pending ? 'pending' : $oldMark->approval]);
                        }
                        $markId = $oldMark->id;
                    } else {
                        $markId = AttendanceMark::create([
                            'employee_id' => $employeeId, 'user_id' => $by->id, 'type' => 'in', 'marked_at' => $entry, 'source' => 'turno',
                            'note' => 'Pase de lista (apertura de turno)', 'approval' => $pending ? 'pending' : null,
                        ])->id;
                    }
                } elseif ($oldMark && $oldMark->source === 'turno' && ! $oldMark->voided_at) {
                    $oldMark->update(['voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => 'Cambió a ausente al reabrir la apertura de turno']);
                }
                $same = $old && $old->status === $status && (($old->entry_at?->format('H:i')) === $entry?->format('H:i'));
                ShiftAttendance::updateOrCreate(['shift_opening_id' => $shift->id, 'employee_id' => $employeeId], [
                    'status' => $status, 'entry_at' => $entry, 'attendance_mark_id' => $markId,
                    'recorded_by' => $same ? $old->recorded_by : $by->id, 'recorded_at' => $same ? $old->recorded_at : now(),
                ]);
                $result[$status]++;
            }
            $shift->forceFill($cash + [
                'roll_taken_at' => $shift->roll_taken_at ?? now(), 'roll_by' => $shift->roll_by ?? $by->id,
                'confirmed_at' => now(), 'confirmed_by' => $by->id, 'reopened_at' => null, 'reopened_by' => null,
            ])->save();
            $this->audit->record($reopened ? 'shift.reconfirmed' : 'shift.confirmed', $by, $shift, null, [
                'present' => $result['present'], 'absent' => $result['absent'], 'approval' => $pending ? 'pending' : 'direct',
                'petty_cash_open' => $cash['petty_cash_open'] ?? null, 'general_cash_open' => $cash['general_cash_open'] ?? null,
            ]);
        });

        return $result;
    }

    /** «Cancelar y salir»: un turno recién abierto se descarta; uno reabierto vuelve a quedar como estaba. */
    public function cancel(User $by, ShiftOpening $shift): void
    {
        if (! $by->hasPermission('shift.open') && ! $by->isSuperuser()) {
            throw new AccessControlException('No tiene permiso para abrir el turno.');
        }
        if ($shift->reopened_at !== null) {
            $shift->forceFill(['reopened_at' => null, 'reopened_by' => null])->save();
            $this->audit->record('shift.reopen_cancelled', $by, $shift);
        } elseif ($shift->confirmed_at === null) {
            $this->audit->record('shift.cancelled', $by, $shift, ['shift_date' => $shift->shift_date->toDateString()], null);
            $shift->delete();
        }
    }

    public function reopen(User $by, ShiftOpening $shift): void
    {
        if (! $by->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede reabrir un turno.');
        }
        if (! $shift->canReopen($by)) {
            throw new AccessControlException('Solo se reabren turnos confirmados del mes en curso.');
        }
        $shift->forceFill(['reopened_at' => now(), 'reopened_by' => $by->id, 'reopen_count' => $shift->reopen_count + 1])->save();
        $this->audit->record('shift.reopened', $by, $shift, null, ['shift_date' => $shift->shift_date->toDateString()]);
    }
}
