<?php

namespace App\Domain\Attendance;

use App\Domain\Audit\AuditLogger;
use App\Integration\Push\PushNotifier;
use App\Models\AttendanceMark;
use App\Models\AttendanceSetting;
use App\Models\Holiday;
use App\Models\LatePunchWarning;
use App\Models\ShiftAttendance;
use Illuminate\Support\Facades\Log;

/**
 * 2.22 · Compara el primer ponche del día de cada técnico con su hora de entrada y con el pase de lista de la
 * secretaría. Si ponchó tarde, o después de que la secretaría pasó lista, queda un aviso con bandera roja
 * (hora y ubicación del ponche) que el técnico ve en la app y en el portal hasta que lo lee.
 */
class LatePunches
{
    public const SOURCES = ['app', 'web', 'reloj'];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function check(AttendanceMark $mark): ?LatePunchWarning
    {
        if ($mark->voided_at || $mark->approval === 'pending' || ! in_array($mark->source, self::SOURCES, true)) {
            return null;
        }
        $day = $mark->marked_at->copy()->startOfDay();
        if (! $day->isSameDay(today())) {
            return null;   // marcas viejas haladas del ponchador no generan avisos
        }
        $employee = $mark->employee()->with('user')->first();
        $user = $employee?->user;
        if (! $user || ! $user->is_active || ! $user->isFieldTechnician() || $employee->punches === false) {   // 2.30 · quien no poncha no recibe avisos
            return null;
        }
        if (LatePunchWarning::where('employee_id', $employee->id)->whereDate('shift_date', $day)->exists()) {
            return null;
        }
        $first = AttendanceMark::valid()->where('employee_id', $employee->id)->whereIn('source', self::SOURCES)
            ->whereBetween('marked_at', [$day, $day->copy()->endOfDay()])->orderBy('marked_at')->orderBy('id')->first();
        if (! $first || $first->id !== $mark->id) {
            return null;   // solo cuenta el primer ponche del día
        }

        $settings = AttendanceSetting::current();
        $shift = Holiday::whereDate('date', $day)->exists() ? null : $employee->schedule()?->shiftOn($day->copy());
        $lateMinutes = 0;
        if ($shift && $mark->marked_at->gt($shift['start']->copy()->addMinutes($settings->tolerance_minutes))) {
            $lateMinutes = (int) $shift['start']->diffInMinutes($mark->marked_at);
        }
        $roll = ShiftAttendance::where('employee_id', $employee->id)
            ->whereHas('shift', fn ($q) => $q->whereDate('shift_date', $day))->first();
        $afterRoll = $roll && $roll->recorded_at->lt($mark->marked_at);
        if (! $lateMinutes && ! $afterRoll) {
            return null;
        }

        [$lat, $lng, $distance, $place] = $this->where($mark, $settings);
        $warning = LatePunchWarning::create([
            'employee_id' => $employee->id, 'user_id' => $user->id, 'attendance_mark_id' => $mark->id, 'shift_date' => $day->toDateString(),
            'punched_at' => $mark->marked_at, 'source' => $mark->source, 'late' => $lateMinutes > 0, 'late_minutes' => $lateMinutes,
            'after_roll' => $afterRoll, 'roll_at' => $roll?->recorded_at, 'roll_status' => $roll?->status,
            'latitude' => $lat, 'longitude' => $lng, 'distance_m' => $distance, 'place' => $place,
        ]);
        $this->audit->record('attendance.late_punch', null, $warning, null, [
            'employee_id' => $employee->id, 'punched_at' => $mark->marked_at->toDateTimeString(), 'source' => $mark->source,
            'late_minutes' => $lateMinutes, 'after_roll' => $afterRoll, 'place' => $place,
        ]);
        try {
            app(PushNotifier::class)->toUser($user->id, '🚩 Ponche tarde', LatePunchWarning::MESSAGE,
                ['type' => 'late_punch', 'id' => (string) $warning->id], 'ordenes');
        } catch (\Throwable $e) {
            Log::warning('Aviso de ponche tarde sin push: '.$e->getMessage());
        }

        return $warning;
    }

    /** @return array{0: ?float, 1: ?float, 2: ?int, 3: string} */
    private function where(AttendanceMark $mark, AttendanceSetting $s): array
    {
        if ($mark->source === 'reloj') {
            return [$s->latitude, $s->longitude, null, 'Ponchador de la oficina'];
        }
        if ($mark->latitude !== null) {
            $place = $mark->distance_m !== null ? "GPS a {$mark->distance_m} m de la oficina" : 'GPS';

            return [$mark->latitude, $mark->longitude, $mark->distance_m, $mark->source === 'app' ? 'App · '.$place : 'Portal · '.$place];
        }

        return [null, null, null, $mark->note ? 'Portal · '.$mark->note.($mark->ip ? ' ('.$mark->ip.')' : '') : 'Portal'];
    }
}
