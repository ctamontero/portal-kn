<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\AttendanceService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\AttendanceImport;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\WorkSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\IpUtils;

/** Personal → Asistencia → Configuración: oficina, horarios, feriados, códigos del reloj e importación. */
class AttendanceSettingsController extends Controller
{
    public function edit(): View
    {
        return view('attendance.settings', [
            'settings' => AttendanceSetting::current(),
            'schedules' => WorkSchedule::orderByDesc('is_default')->orderBy('name')->get(),
            'holidays' => Holiday::whereYear('date', '>=', now()->year)->orderBy('date')->get(),
            'employees' => Employee::where('status', 'active')->orderBy('first_name')->get(),
            'imports' => AttendanceImport::with('user')->latest('id')->limit(10)->get(),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'office_name' => ['required', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'radius_m' => ['required', 'integer', 'min:20', 'max:2000'],
            'max_accuracy_m' => ['required', 'integer', 'min:10', 'max:500'],
            'tolerance_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'office_networks' => ['nullable', 'string', 'max:1000'],
        ]);
        foreach (array_filter(preg_split('/[\s,;]+/', (string) ($data['office_networks'] ?? '')) ?: []) as $net) {
            if (! self::validCidr($net)) {
                return back()->withInput()->withErrors(['office_networks' => "«{$net}» no es una red válida (ej.: 192.168.1.0/24)."]);
            }
        }
        $s = AttendanceSetting::current();
        $before = $s->only(array_keys($data));
        $s->update($data + ['updated_by' => $request->user()->id]);
        $audit->record('attendance.settings_updated', $request->user(), $s, $before, $s->only(array_keys($data)));

        return back()->with('status', 'Configuración de asistencia guardada.');
    }

    public function schedule(Request $request, AuditLogger $audit, ?WorkSchedule $schedule = null): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('work_schedules', 'name')->ignore($schedule?->id)],
            'days' => ['array'],
            'days.*.start' => ['nullable', 'date_format:H:i'],
            'days.*.end' => ['nullable', 'date_format:H:i'],
            'is_default' => ['nullable', 'boolean'],
        ]);
        $days = [];
        foreach (WorkSchedule::DAY_NAMES as $k => $n) {
            $d = $data['days'][$k] ?? [];
            if (! empty($d['start']) && ! empty($d['end'])) {
                if ($d['end'] <= $d['start']) {
                    return back()->withInput()->withErrors(['days' => "{$n}: la salida debe ser después de la entrada."]);
                }
                $days[(string) $k] = ['start' => $d['start'], 'end' => $d['end']];
            }
        }
        DB::transaction(function () use ($request, $audit, $schedule, $data, $days) {
            $default = (bool) ($data['is_default'] ?? false);
            if ($default) {
                WorkSchedule::where('is_default', true)->update(['is_default' => false]);
            }
            $schedule ??= new WorkSchedule;
            $before = $schedule->exists ? $schedule->only(['name', 'days', 'is_default']) : null;
            $schedule->fill(['name' => $data['name'], 'days' => $days, 'is_default' => $default || ($schedule->is_default && ! WorkSchedule::where('is_default', true)->whereKeyNot($schedule->id ?? 0)->exists())])->save();
            $audit->record('attendance.schedule_saved', $request->user(), $schedule, $before, $schedule->only(['name', 'days', 'is_default']));
        });

        return back()->with('status', 'Horario «'.$data['name'].'» guardado.');
    }

    public function holiday(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date', 'unique:holidays,date'], 'name' => ['required', 'string', 'max:120']]);
        $h = Holiday::create($data + ['created_by' => $request->user()->id]);
        $audit->record('attendance.holiday_added', $request->user(), $h, null, $data);

        return back()->with('status', 'Feriado agregado.');
    }

    public function deleteHoliday(Request $request, AuditLogger $audit, Holiday $holiday): RedirectResponse
    {
        $audit->record('attendance.holiday_removed', $request->user(), $holiday, ['date' => $holiday->date->toDateString(), 'name' => $holiday->name], null);
        $holiday->delete();

        return back()->with('status', 'Feriado quitado.');
    }

    /** Código del reloj y horario de cada empleado. */
    public function employees(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'employees' => ['array'],
            'employees.*.attendance_code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'employees.*.work_schedule_id' => ['nullable', 'integer', 'exists:work_schedules,id'],
        ]);
        $codes = collect($data['employees'] ?? [])->pluck('attendance_code')->filter()->map(fn ($c) => mb_strtolower($c));
        if ($codes->count() !== $codes->unique()->count()) {
            return back()->withErrors(['employees' => 'Hay códigos del reloj repetidos.']);
        }
        DB::transaction(function () use ($request, $audit, $data) {
            foreach ($data['employees'] ?? [] as $id => $row) {
                $e = Employee::find($id);
                if (! $e) {
                    continue;
                }
                $new = ['attendance_code' => ($row['attendance_code'] ?? null) ?: null, 'work_schedule_id' => ($row['work_schedule_id'] ?? null) ?: null];
                $before = $e->only(array_keys($new));
                if ($before != $new) {
                    Employee::where('attendance_code', $new['attendance_code'])->whereKeyNot($e->id)->whereNotNull('attendance_code')->update(['attendance_code' => null]);
                    $e->forceFill($new)->save();
                    $audit->record('attendance.employee_settings', $request->user(), $e, $before, $new);
                }
            }
        });

        return back()->with('status', 'Códigos y horarios guardados.');
    }

    public function import(Request $request, AttendanceService $service): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'extensions:txt,csv,dat,log,tsv']]);
        try {
            $i = $service->import($request->user(), $request->file('file'));
        } catch (AccessControlException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }
        $msg = "Importadas {$i->imported} marcas de {$i->lines} líneas; repetidas {$i->duplicates}; no válidas {$i->invalid}.";
        if ($i->unknown_codes) {
            $msg .= ' Códigos sin empleado: '.implode(', ', array_keys($i->unknown_codes)).'.';
        }

        return back()->with('status', $msg);
    }

    /** 2.22 · Ponchador ZKTeco en la red (para halar los ponches desde «Abrir turno»). */
    public function clock(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'clock_ip' => ['nullable', 'ip'],
            'clock_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'clock_protocol' => ['required', 'in:udp,tcp'],
            'clock_comm_key' => ['nullable', 'integer', 'min:0', 'max:999999'],
        ]);
        $s = AttendanceSetting::current();
        $before = $s->only(['clock_ip', 'clock_port', 'clock_protocol']);
        $s->update($data + ['updated_by' => $request->user()->id]);
        $audit->record('attendance.clock_updated', $request->user(), $s, $before, $s->only(['clock_ip', 'clock_port', 'clock_protocol']));

        return back()->with('status', $data['clock_ip'] ? 'Ponchador guardado. Ya se puede halar desde «Abrir turno».' : 'Ponchador quitado: se usará el archivo.');
    }

    private static function validCidr(string $net): bool
    {
        [$ip, $bits] = array_pad(explode('/', $net, 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return $bits === null || (ctype_digit($bits) && (int) $bits <= $max) ? IpUtils::checkIp($ip, $net) : false;
    }
}
