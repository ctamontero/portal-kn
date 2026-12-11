<?php

namespace App\Domain\Attendance;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\AttendanceImport;
use App\Models\AttendanceMark;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Asistencia (2.7). Todos marcan solo en la oficina:
 *  - App: GPS real (no simulado), con precisión suficiente y dentro del radio de la oficina.
 *  - Portal web: desde una red de la oficina, o con GPS dentro del radio.
 *  - Reloj biométrico: archivo importado (ZKTeco attlog o CSV), por el código de reloj de cada ficha.
 *  - Manual: la oficina, con motivo (queda auditado).
 * La hora es siempre la del servidor. Nada se descuenta: se registra y se reporta.
 */
class AttendanceService
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** Siguiente marcaje que le toca hoy al empleado: entrada o salida. */
    public function nextType(Employee $employee, ?Carbon $at = null): string
    {
        $at ??= now();
        $last = AttendanceMark::valid()->where('employee_id', $employee->id)->where('source', '!=', 'turno')
            ->whereBetween('marked_at', [$at->copy()->startOfDay(), $at])->orderByDesc('marked_at')->orderByDesc('id')->first();

        return $last && $last->type === 'in' ? 'out' : 'in';
    }

    /**
     * Marcaje propio desde la app o el portal.
     *
     * @param  array{lat: float, lng: float, acc: ?int, mock?: bool}|null  $gps
     */
    public function mark(User $user, string $source, ?array $gps, ?string $ip, ?UploadedFile $photo = null): AttendanceMark
    {
        $employee = $user->employee;
        if (! $employee || ! $employee->isActive()) {
            throw new AccessControlException('Su usuario no está enlazado con una ficha activa.');
        }
        $settings = AttendanceSetting::current();
        $place = $this->checkPlace($settings, $source, $gps, $ip, $user);

        $mark = DB::transaction(function () use ($user, $employee, $source, $gps, $ip, $photo, $place) {
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            $now = now();
            $recent = AttendanceMark::valid()->where('employee_id', $employee->id)->where('marked_at', '>', $now->copy()->subMinute())->exists();
            if ($recent) {
                throw new AccessControlException('Ya marcó hace menos de un minuto.');
            }
            $path = $photo ? $photo->store('attendance/'.$now->format('Y-m'), 'local') : null;
            $mark = AttendanceMark::create([
                'employee_id' => $employee->id, 'user_id' => $user->id, 'type' => $this->nextType($employee, $now),
                'marked_at' => $now, 'source' => $source, 'ip' => $ip, 'photo_path' => $path ?: null,
                'latitude' => $gps['lat'] ?? null, 'longitude' => $gps['lng'] ?? null, 'accuracy_m' => $gps['acc'] ?? null,
                'distance_m' => $place['distance'], 'note' => $place['note'],
            ]);
            $mark->setRelation('employee', $employee);

            return $mark;
        });
        // 2.22 · ponche tarde o después del pase de lista: aviso con bandera roja
        $mark->setRelation('lateWarning', app(LatePunches::class)->check($mark));

        return $mark;
    }

    /**
     * 2.33 · Ponche del compañero: quien no anda con su teléfono poncha en el de un compañero, con su PIN personal y una foto.
     * Mismas reglas de lugar (GPS del teléfono, dentro del radio de la oficina). 5 PIN fallidos bloquean 15 minutos.
     */
    public function markPartner(User $phoneOwner, Employee $employee, string $pin, ?array $gps, ?string $ip, UploadedFile $photo): AttendanceMark
    {
        $owner = $phoneOwner->employee;
        if (! $owner || ! $owner->isActive()) {
            throw new AccessControlException('Su usuario no está enlazado con una ficha activa.');
        }
        if ($employee->id === $owner->id) {
            throw new AccessControlException('Para su propio ponche use «Marcar entrada».');
        }
        if (! $employee->isActive() || $employee->punches === false) {
            throw new AccessControlException($employee->fullName().' no poncha o no está activo.');
        }
        if (! $employee->hasPunchPin()) {
            throw new AccessControlException($employee->fullName().' todavía no tiene PIN de ponche: debe crearlo en su app (Asistencia → Mi PIN de ponche) o pedirlo a la oficina.');
        }
        if ($employee->punch_pin_locked_until && $employee->punch_pin_locked_until->isFuture()) {
            throw new AccessControlException('PIN bloqueado por intentos fallidos. Intente después de las '.$employee->punch_pin_locked_until->format('h:i A').'.');
        }
        if (! \Illuminate\Support\Facades\Hash::check($pin, $employee->punch_pin)) {
            $fails = $employee->punch_pin_failures + 1;
            $employee->forceFill(['punch_pin_failures' => $fails >= 5 ? 0 : $fails, 'punch_pin_locked_until' => $fails >= 5 ? now()->addMinutes(15) : null])->save();
            $this->audit->record('attendance.partner_pin_failed', $phoneOwner, $employee, null, ['attempt' => $fails]);
            throw new AccessControlException($fails >= 5 ? 'PIN incorrecto. Se bloqueó por 15 minutos.' : 'PIN incorrecto ('.(5 - $fails).' intento(s) más antes de bloquearse).');
        }
        $employee->forceFill(['punch_pin_failures' => 0, 'punch_pin_locked_until' => null])->save();
        $settings = AttendanceSetting::current();
        $place = $this->checkPlace($settings, 'app', $gps, $ip);   // sin excepciones de GPS: el lugar lo da el teléfono del compañero

        $mark = DB::transaction(function () use ($phoneOwner, $owner, $employee, $gps, $ip, $photo, $place) {
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            $now = now();
            if (AttendanceMark::valid()->where('employee_id', $employee->id)->where('marked_at', '>', $now->copy()->subMinute())->exists()) {
                throw new AccessControlException($employee->fullName().' ya marcó hace menos de un minuto.');
            }
            $mark = AttendanceMark::create([
                'employee_id' => $employee->id, 'user_id' => $phoneOwner->id, 'partner_employee_id' => $owner->id,
                'type' => $this->nextType($employee, $now), 'marked_at' => $now, 'source' => 'app', 'ip' => $ip,
                'photo_path' => $photo->store('attendance/'.$now->format('Y-m'), 'local'),
                'latitude' => $gps['lat'] ?? null, 'longitude' => $gps['lng'] ?? null, 'accuracy_m' => $gps['acc'] ?? null,
                'distance_m' => $place['distance'], 'note' => 'Con el teléfono de '.$owner->fullName().' (PIN y foto)',
            ]);
            $mark->setRelation('employee', $employee);

            return $mark;
        });
        $this->audit->record('attendance.partner_mark', $phoneOwner, $employee, null, ['type' => $mark->type, 'at' => $mark->marked_at->format('Y-m-d H:i')]);
        $mark->setRelation('lateWarning', app(LatePunches::class)->check($mark));

        return $mark;
    }

    /** 2.33 · El empleado crea o cambia su PIN de ponche (4 dígitos) confirmando la contraseña de su usuario. */
    public function setPin(User $user, string $password, string $pin): void
    {
        $employee = $user->employee;
        if (! $employee) {
            throw new AccessControlException('Su usuario no está enlazado con una ficha.');
        }
        if (! \Illuminate\Support\Facades\Hash::check($password, (string) $user->password)) {
            throw new AccessControlException('La contraseña no es correcta.');
        }
        if (! preg_match('/^\d{4}$/', $pin) || in_array($pin, ['0000', '1111', '1234', '4321', '2222', '9999'], true)) {
            throw new AccessControlException('El PIN debe tener 4 números y no ser tan fácil (como 1234 o 0000).');
        }
        $employee->forceFill(['punch_pin' => \Illuminate\Support\Facades\Hash::make($pin), 'punch_pin_failures' => 0, 'punch_pin_locked_until' => null])->save();
        $this->audit->record('attendance.pin_set', $user, $employee);
    }

    /** 2.33 · La oficina borra el PIN (olvidado): el empleado crea uno nuevo en su app. */
    public function clearPin(User $by, Employee $employee): void
    {
        $employee->forceFill(['punch_pin' => null, 'punch_pin_failures' => 0, 'punch_pin_locked_until' => null])->save();
        $this->audit->record('attendance.pin_cleared', $by, $employee);
    }

    /** @return array{distance: ?int, note: ?string} */
    private function checkPlace(AttendanceSetting $s, string $source, ?array $gps, ?string $ip, ?User $user = null): array
    {
        if ($source === 'web' && $s->isOfficeIp($ip)) {
            return ['distance' => $gps && $s->hasLocation() ? $s->distanceTo($gps['lat'], $gps['lng']) : null, 'note' => 'Red de la oficina'];
        }
        // 2.23 · La secretaría (permiso attendance.self_nogps) marca aunque el GPS no funcione o la señal sea débil.
        // Queda anotado; una ubicación simulada o un GPS bueno lejos de la oficina siguen sin aceptarse.
        $noGps = ! $gps || ($gps['acc'] ?? 9999) > $s->max_accuracy_m;
        if ($noGps && empty($gps['mock']) && $user?->hasPermission('attendance.self_nogps')) {
            return ['distance' => null, 'note' => 'Sin GPS (permitido a secretaría)'.(! $gps ? '' : ' · señal ±'.($gps['acc'] ?? '?').' m')];
        }
        if (! $s->hasLocation()) {
            throw new AccessControlException('La ubicación de la oficina aún no está configurada. Avise a la oficina.');
        }
        if (! $gps) {
            throw new AccessControlException($source === 'web'
                ? 'Para marcar desde aquí permita la ubicación en el navegador, o marque desde una computadora de la oficina.'
                : 'No se pudo obtener la ubicación GPS. Active la ubicación e intente de nuevo.');
        }
        if (! empty($gps['mock'])) {
            throw new AccessControlException('El teléfono está usando una ubicación simulada. Desactívela para marcar.');
        }
        if (($gps['acc'] ?? 9999) > $s->max_accuracy_m) {
            throw new AccessControlException('La señal GPS es débil (±'.($gps['acc'] ?? '?').' m). Salga a un lugar abierto e intente de nuevo.');
        }
        $distance = $s->distanceTo($gps['lat'], $gps['lng']);
        if ($distance > $s->radius_m) {
            throw new AccessControlException("Está a {$distance} m de la oficina. Solo se puede marcar en la oficina (radio de {$s->radius_m} m).");
        }

        return ['distance' => $distance, 'note' => null];
    }

    /**
     * Marcaje manual de la oficina (olvido, falla del reloj…), con motivo. 2.15: quien tiene attendance.approve
     * (gerencia, encargado/a, superusuario) lo deja válido; la secretaría (attendance.register) lo deja pendiente
     * de aprobación y no cuenta hasta que se apruebe.
     */
    public function manual(User $by, Employee $employee, Carbon $at, string $type, string $reason): AttendanceMark
    {
        if (! $by->hasPermission('attendance.manage') && ! $by->hasPermission('attendance.register')) {
            throw new AccessControlException('No tiene permiso para registrar marcajes.');
        }
        if ($by->employee_id === $employee->id) {
            throw new AccessControlException('Su propio marcaje manual lo debe registrar otra persona.');
        }
        if ($at->gt(now())) {
            throw new AccessControlException('No se registran marcajes en el futuro.');
        }
        if ($at->lt(now()->subDays(45))) {
            throw new AccessControlException('No se registran marcajes de hace más de 45 días.');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new AccessControlException('Escriba el motivo del marcaje manual.');
        }
        $pending = ! $by->hasPermission('attendance.approve');
        $mark = AttendanceMark::create(['employee_id' => $employee->id, 'user_id' => $by->id, 'type' => $type, 'marked_at' => $at,
            'source' => 'manual', 'note' => mb_substr(trim($reason), 0, 500), 'approval' => $pending ? 'pending' : null]);
        $this->audit->record($pending ? 'attendance.mark_registered' : 'attendance.manual_mark', $by, $mark, null,
            ['employee_id' => $employee->id, 'type' => $type, 'marked_at' => $at->toDateTimeString(), 'approval' => $pending ? 'pending' : 'direct'], $reason);

        return $mark;
    }

    /**
     * 2.15 · Registro de un día para varios empleados (entrada y salida). Devuelve cuántos marcajes se crearon.
     *
     * @param  array<int, array{in?: ?string, out?: ?string}>  $rows  empleado => horas HH:MM
     * @return array{created: int, errors: list<string>}
     */
    public function registerDay(User $by, Carbon $date, array $rows, string $reason): array
    {
        $created = 0;
        $errors = [];
        $employees = Employee::whereIn('id', array_keys($rows))->get()->keyBy('id');
        DB::transaction(function () use ($by, $date, $rows, $reason, $employees, &$created, &$errors) {
            foreach ($rows as $id => $times) {
                $employee = $employees[$id] ?? null;
                if (! $employee) {
                    continue;
                }
                foreach (['in', 'out'] as $type) {
                    $time = trim((string) ($times[$type] ?? ''));
                    if ($time === '') {
                        continue;
                    }
                    if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                        $errors[] = $employee->fullName().': hora inválida «'.$time.'».';

                        continue;
                    }
                    try {
                        $this->manual($by, $employee, Carbon::parse($date->toDateString().' '.$time), $type, $reason);
                        $created++;
                    } catch (AccessControlException $e) {
                        $errors[] = $employee->fullName().': '.$e->getMessage();
                    }
                }
            }
        });

        return ['created' => $created, 'errors' => $errors];
    }

    /** 2.15 · Aprobar o rechazar lo registrado por la secretaría (no quien lo registró). */
    public function review(User $by, AttendanceMark $mark, bool $approve, ?string $note = null): void
    {
        if (! $by->hasPermission('attendance.approve')) {
            throw new AccessControlException('No tiene permiso para aprobar la asistencia.');
        }
        if ($mark->approval !== 'pending' || $mark->voided_at) {
            throw new AccessControlException('Ese marcaje ya no está pendiente.');
        }
        if ($mark->user_id === $by->id) {
            throw new AccessControlException('Lo que usted registró lo aprueba otra persona.');
        }
        if ($by->employee_id && $by->employee_id === $mark->employee_id) {
            throw new AccessControlException('No puede aprobar su propia asistencia.');
        }
        if (! $approve && mb_strlen(trim((string) $note)) < 3) {
            throw new AccessControlException('Escriba el motivo del rechazo.');
        }
        $mark->update(['approval' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $by->id, 'reviewed_at' => now(),
            'review_note' => $note ? mb_substr(trim($note), 0, 500) : null]);
        $this->audit->record($approve ? 'attendance.mark_approved' : 'attendance.mark_rejected', $by, $mark, ['approval' => 'pending'],
            ['approval' => $mark->approval], $note);
    }

    public function void(User $by, AttendanceMark $mark, string $reason): void
    {
        if (! $by->hasPermission('attendance.manage')) {
            throw new AccessControlException('No tiene permiso para anular marcajes.');
        }
        if ($mark->voided_at) {
            throw new AccessControlException('Ese marcaje ya está anulado.');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new AccessControlException('Escriba el motivo de la anulación.');
        }
        $mark->update(['voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => mb_substr(trim($reason), 0, 500)]);
        $this->audit->record('attendance.mark_voided', $by, $mark, null, ['marked_at' => $mark->marked_at->toDateTimeString()], $reason);
    }

    /* ------------------------------------------------------------ reloj biométrico */

    /**
     * Importa un archivo del reloj. Acepta el attlog de ZKTeco (código, fecha y hora separados por espacios/tabulador)
     * y CSV/TXT con «código; fecha hora» (fecha AAAA-MM-DD o DD/MM/AAAA, hora HH:MM[:SS] [AM/PM]).
     */
    public function import(User $by, UploadedFile $file): AttendanceImport
    {
        self::assertCanLoadClock($by);
        $content = (string) file_get_contents($file->getRealPath());
        $sha = hash('sha256', $content);
        if (AttendanceImport::where('sha256', $sha)->exists()) {
            throw new AccessControlException('Ese mismo archivo ya fue importado.');
        }
        $records = [];
        $invalid = 0;
        $lines = 0;
        foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $lines++;
            $parsed = self::parseClockLine($line);
            if ($parsed) {
                $records[] = $parsed;
            } else {
                $invalid++;
            }
        }

        return $this->ingest($by, mb_substr($file->getClientOriginalName(), 0, 190), $sha, $records, ['lines' => $lines, 'invalid' => $invalid]);
    }

    /**
     * 2.22 · Hala las marcas directamente del ponchador ZKTeco por la red (solo lectura). Se cargan las de los
     * últimos 45 días; las que ya estaban se cuentan como repetidas.
     */
    public function pullFromClock(User $by): AttendanceImport
    {
        self::assertCanLoadClock($by);
        $s = AttendanceSetting::current();
        if (! $s->hasClock()) {
            throw new AccessControlException('Falta la IP del ponchador en Asistencia → Configuración y reloj.');
        }
        try {
            $raw = app(ZktecoClock::class)->attendance($s->clock_ip, (int) ($s->clock_port ?: 4370), $s->clock_protocol === 'tcp' ? 'tcp' : 'udp', $s->clock_comm_key);
        } catch (\RuntimeException $e) {
            throw new AccessControlException($e->getMessage());
        }
        $since = now()->subDays(45)->startOfDay();
        $records = [];
        $old = 0;
        foreach ($raw as [$code, $at]) {
            $when = Carbon::parse($at, config('app.timezone'));
            if ($when->lt($since)) {
                $old++;
            } else {
                $records[] = [(string) $code, $when];
            }
        }
        $sha = hash('sha256', json_encode($raw).'|'.now()->toIso8601String());

        return $this->ingest($by, 'Ponchador '.$s->clock_ip, $sha, $records, ['lines' => count($raw), 'invalid' => 0], $old);
    }

    public static function assertCanLoadClock(User $by): void
    {
        if (! $by->hasPermission('attendance.manage') && ! $by->hasPermission('shift.open')) {
            throw new AccessControlException('No tiene permiso para cargar las marcas del ponchador.');
        }
    }

    /**
     * @param  list<array{0: string, 1: Carbon}>  $records
     * @param  array{lines: int, invalid: int}  $base
     */
    private function ingest(User $by, string $name, string $sha, array $records, array $base, int $old = 0): AttendanceImport
    {
        $codes = Employee::whereNotNull('attendance_code')->pluck('id', 'attendance_code')->mapWithKeys(fn ($id, $c) => [mb_strtolower(trim($c)) => $id]);
        $stats = $base + ['imported' => 0, 'duplicates' => $old];
        $unknown = [];
        $created = [];

        $import = DB::transaction(function () use ($by, $name, $sha, $records, $codes, &$stats, &$unknown, &$created) {
            $import = AttendanceImport::create(['user_id' => $by->id, 'file_name' => $name, 'sha256' => $sha]);
            foreach ($records as [$code, $at]) {
                $employeeId = $codes[mb_strtolower(trim($code))] ?? null;
                if (! $employeeId) {
                    $unknown[$code] = ($unknown[$code] ?? 0) + 1;

                    continue;
                }
                if ($at->gt(now()->addMinutes(5)) || AttendanceMark::where('employee_id', $employeeId)->where('marked_at', $at)->exists()) {
                    $stats['duplicates']++;

                    continue;
                }
                $created[] = AttendanceMark::create(['employee_id' => $employeeId, 'user_id' => $by->id, 'type' => 'punch', 'marked_at' => $at,
                    'source' => 'reloj', 'import_id' => $import->id]);
                $stats['imported']++;
            }
            $import->forceFill($stats + ['unknown_codes' => $unknown ?: null])->save();
            $this->audit->record('attendance.imported', $by, $import, null, $stats + ['unknown' => array_sum($unknown)]);

            return $import;
        });
        foreach ($created as $mark) {
            app(LatePunches::class)->check($mark);
        }

        return $import;
    }

    /** @return array{0: string, 1: Carbon}|null */
    public static function parseClockLine(string $line): ?array
    {
        $line = trim(str_replace('"', '', $line));
        if (! preg_match('/^([A-Za-z0-9_-]{1,20})[\s,;]+(.*)$/u', $line, $m)) {
            return null;
        }
        $rest = $m[2];
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})[ T,;\t]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM|am|pm)?/', $rest, $d)) {
            [$y, $mo, $da] = [(int) $d[1], (int) $d[2], (int) $d[3]];
        } elseif (preg_match('#(\d{1,2})/(\d{1,2})/(\d{4})[ T,;\t]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM|am|pm)?#', $rest, $d)) {
            [$da, $mo, $y] = [(int) $d[1], (int) $d[2], (int) $d[3]];
        } else {
            return null;
        }
        $h = (int) $d[4];
        $ampm = strtoupper($d[7] ?? '');
        if ($ampm === 'PM' && $h < 12) {
            $h += 12;
        } elseif ($ampm === 'AM' && $h === 12) {
            $h = 0;
        }
        if (! checkdate($mo, $da, $y) || $h > 23 || (int) $d[5] > 59) {
            return null;
        }

        return [$m[1], Carbon::create($y, $mo, $da, $h, (int) $d[5], (int) ($d[6] ?? 0), config('app.timezone'))];
    }

    /* ------------------------------------------------------------ cálculo diario y mensual */

    /**
     * Resultado de cada día del rango para un empleado.
     *
     * @return Collection<int, array> status: presente | tarde | ausente | permiso | feriado | libre | incompleto | pendiente
     */
    public function days(Employee $employee, Carbon $from, Carbon $to): Collection
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();
        $schedule = $employee->schedule();
        $tolerance = AttendanceSetting::current()->tolerance_minutes;
        $marks = AttendanceMark::valid()->where('employee_id', $employee->id)->whereBetween('marked_at', [$from, $to])->orderBy('marked_at')->get()
            ->groupBy(fn ($m) => $m->marked_at->toDateString());
        $holidays = Holiday::whereBetween('date', [$from->toDateString(), $to->toDateString()])->pluck('name', 'date')
            ->mapWithKeys(fn ($n, $d) => [Carbon::parse($d)->toDateString() => $n]);
        $leaves = LeaveRequest::where('employee_id', $employee->id)->where('status', 'approved')
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get();
        $hire = $employee->hire_date?->copy()->startOfDay();
        $end = $employee->termination_date?->copy()->endOfDay();
        $today = now()->startOfDay();

        $out = collect();
        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            if (($hire && $day->lt($hire)) || ($end && $day->gt($end)) || $day->gt($today)) {
                continue;
            }
            $key = $day->toDateString();
            $dayMarks = $marks[$key] ?? collect();
            $shift = $schedule?->shiftOn($day->copy());
            $leave = $leaves->first(fn ($l) => $l->start_date->lte($day) && $l->end_date->gte($day));
            $first = $dayMarks->first();
            $last = $dayMarks->count() > 1 ? $dayMarks->last() : null;
            $row = [
                'date' => $key, 'weekday' => $day->dayOfWeekIso, 'shift' => $shift ? $shift['start']->format('H:i').'–'.$shift['end']->format('H:i') : null,
                'in' => $first?->marked_at, 'out' => $last?->marked_at, 'marks' => $dayMarks->count(),
                'late_minutes' => 0, 'early_minutes' => 0, 'worked_minutes' => 0, 'overtime_minutes' => 0, 'note' => null,
            ];
            if ($first && $last) {
                $row['worked_minutes'] = (int) $first->marked_at->diffInMinutes($last->marked_at);
            }
            if (isset($holidays[$key])) {
                $row += ['status' => $first ? 'presente' : 'feriado'];
                $row['note'] = $holidays[$key];
            } elseif ($leave) {
                $row += ['status' => 'permiso'];
                $row['note'] = $leave->typeLabel();
            } elseif (! $shift) {
                $row += ['status' => $first ? 'presente' : 'libre'];
            } elseif (! $first) {
                $row += ['status' => $day->isSameDay($today) && now()->lt($shift['end']) ? 'pendiente' : 'ausente'];
            } else {
                $late = $first->marked_at->gt($shift['start']->copy()->addMinutes($tolerance))
                    ? (int) $shift['start']->diffInMinutes($first->marked_at) : 0;
                $row['late_minutes'] = $late;
                if ($last) {
                    $row['early_minutes'] = $last->marked_at->lt($shift['end']) ? (int) $last->marked_at->diffInMinutes($shift['end']) : 0;
                    $row['overtime_minutes'] = $last->marked_at->gt($shift['end']) ? (int) $shift['end']->diffInMinutes($last->marked_at) : 0;
                }
                $incomplete = ! $last && ! ($day->isSameDay($today) && now()->lt($shift['end']->copy()->addHours(2)));
                $row += ['status' => $incomplete ? 'incompleto' : ($late ? 'tarde' : 'presente')];
            }
            $out->push($row);
        }

        return $out;
    }

    /** Resumen del período con porcentajes (asistencia y puntualidad). */
    public function summary(Employee $employee, Carbon $from, Carbon $to): array
    {
        $days = $this->days($employee, $from, $to);
        $count = fn (string ...$s) => $days->whereIn('status', $s)->count();
        $scheduled = $days->filter(fn ($d) => $d['shift'] && ! in_array($d['status'], ['feriado', 'permiso', 'pendiente'], true))->count();
        $attended = $days->filter(fn ($d) => $d['shift'] && in_array($d['status'], ['presente', 'tarde', 'incompleto'], true))->count();
        $onTime = $days->filter(fn ($d) => $d['shift'] && $d['status'] === 'presente')->count();

        return [
            'scheduled' => $scheduled, 'present' => $count('presente'), 'late' => $count('tarde'), 'absent' => $count('ausente'),
            'incomplete' => $count('incompleto'), 'leave' => $count('permiso'), 'holiday' => $count('feriado'),
            'late_minutes' => $days->sum('late_minutes'), 'overtime_minutes' => $days->sum('overtime_minutes'),
            'worked_minutes' => $days->sum('worked_minutes'),
            'attendance_pct' => $scheduled ? round($attended * 100 / $scheduled, 1) : null,
            'punctuality_pct' => $attended ? round($onTime * 100 / $attended, 1) : null,
            'days' => $days,
        ];
    }

    public static function statusLabel(string $s): string
    {
        return [
            'presente' => 'Presente', 'tarde' => 'Tarde', 'ausente' => 'Ausente', 'permiso' => 'Permiso', 'feriado' => 'Feriado',
            'libre' => 'Libre', 'incompleto' => 'Sin salida', 'pendiente' => 'Pendiente',
        ][$s] ?? $s;
    }

    public static function statusBadge(string $s): string
    {
        return ['presente' => 'ok', 'tarde' => 'warn', 'ausente' => 'bad', 'incompleto' => 'warn', 'libre' => 'off', 'feriado' => 'off', 'pendiente' => 'off'][$s] ?? '';
    }

    public static function minutes(int $m): string
    {
        return $m ? intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m' : '—';
    }
}
