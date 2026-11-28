<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\AttendanceService;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SelfService\MyAttendanceController;
use App\Models\AttendanceMark;
use App\Models\Employee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Personal → Asistencia: hoy, el mes por empleado, el detalle y los marcajes manuales. */
class AttendanceController extends Controller
{
    public function today(AttendanceService $service): View
    {
        $rows = Employee::where('status', 'active')->orderBy('first_name')->orderBy('last_name')->get()
            ->map(fn (Employee $e) => ['employee' => $e, 'day' => $service->days($e, today(), today())->first()]);

        return view('attendance.today', ['rows' => $rows]);
    }

    public function month(Request $request, AttendanceService $service): View|StreamedResponse
    {
        $month = MyAttendanceController::month($request);
        $rows = Employee::where('status', 'active')->orderBy('first_name')->orderBy('last_name')->get()
            ->map(fn (Employee $e) => ['employee' => $e, 's' => $service->summary($e, $month->copy()->startOfMonth(), $month->copy()->endOfMonth())]);
        if ($request->query('formato') === 'csv') {
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['Código', 'Empleado', 'Días laborables', 'Presente', 'Tarde', 'Ausente', 'Sin salida', 'Permiso', 'Feriado',
                    'Minutos tarde', 'Minutos extra', 'Horas trabajadas', '% asistencia', '% puntualidad']);
                foreach ($rows as $r) {
                    $s = $r['s'];
                    fputcsv($out, [$r['employee']->code, $r['employee']->fullName(), $s['scheduled'], $s['present'], $s['late'], $s['absent'], $s['incomplete'],
                        $s['leave'], $s['holiday'], $s['late_minutes'], $s['overtime_minutes'], round($s['worked_minutes'] / 60, 1), $s['attendance_pct'], $s['punctuality_pct']]);
                }
                fclose($out);
            }, 'asistencia-'.$month->format('Y-m').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return view('attendance.month', ['rows' => $rows, 'month' => $month]);
    }

    public function employee(Request $request, AttendanceService $service, Employee $employee): View
    {
        $month = MyAttendanceController::month($request);

        return view('attendance.employee', [
            'employee' => $employee, 'month' => $month,
            'summary' => $service->summary($employee, $month->copy()->startOfMonth(), $month->copy()->endOfMonth()),
            'marks' => AttendanceMark::with(['user', 'voider'])->where('employee_id', $employee->id)
                ->whereBetween('marked_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])->orderBy('marked_at')->get(),
        ]);
    }

    public function manual(Request $request, AttendanceService $service, Employee $employee): RedirectResponse
    {
        $data = $request->validate([
            'marked_at' => ['required', 'date'],
            'type' => ['required', Rule::in(['in', 'out'])],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        try {
            $service->manual($request->user(), $employee, Carbon::parse($data['marked_at']), $data['type'], $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['marked_at' => $e->getMessage()]);
        }

        return back()->with('status', $request->user()->hasPermission('attendance.approve') ? 'Marcaje manual registrado.' : 'Marcaje registrado; queda por aprobar.');
    }

    /** 2.15 · Registrar la asistencia de un día para varios empleados. */
    public function registerForm(Request $request): View
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('fecha')) ? Carbon::parse($request->query('fecha')) : today();
        if ($date->isAfter(today())) {
            $date = today();
        }
        $me = $request->user();

        return view('attendance.register', ['date' => $date, 'pending' => ! $me->hasPermission('attendance.approve'),
            'employees' => Employee::where('status', 'active')->when($me->employee_id, fn ($q) => $q->whereKeyNot($me->employee_id))
                ->orderBy('first_name')->orderBy('last_name')->get(),
            'existing' => AttendanceMark::whereNull('voided_at')->where(fn ($q) => $q->whereNull('approval')->orWhere('approval', '<>', 'rejected'))
                ->whereDate('marked_at', $date->toDateString())->orderBy('marked_at')->get()->groupBy('employee_id')]);
    }

    public function register(Request $request, AttendanceService $service): RedirectResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'reason' => ['required', 'string', 'min:5', 'max:500'],
            'rows' => ['required', 'array'], 'rows.*.in' => ['nullable', 'string', 'max:5'], 'rows.*.out' => ['nullable', 'string', 'max:5']],
            [], ['reason' => 'motivo', 'date' => 'fecha']);
        $r = $service->registerDay($request->user(), Carbon::parse($data['date']), $data['rows'], $data['reason']);
        $msg = $r['created'] ? "{$r['created']} marcaje(s) registrado(s)".($request->user()->hasPermission('attendance.approve') ? '.' : '; quedan por aprobar por la gerencia, encargado/a o un superusuario.')
            : 'No se registró nada.';
        $redirect = redirect()->route('attendance.register', ['fecha' => $data['date']])->with('status', $msg);

        return $r['errors'] ? $redirect->withErrors(['rows' => implode(' ', array_slice($r['errors'], 0, 8))]) : $redirect;
    }

    /** 2.15 · Asistencia por aprobar. */
    public function pending(): View
    {
        return view('attendance.pending', ['marks' => AttendanceMark::pendingApproval()->with(['employee', 'user'])->orderBy('marked_at')->limit(500)->get()]);
    }

    public function review(Request $request, AttendanceService $service, AttendanceMark $mark): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $service->review($request->user(), $mark, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withErrors(['note' => $e->getMessage()]);
        }

        return back()->with('status', $data['decision'] === 'approve' ? 'Marcaje aprobado.' : 'Marcaje rechazado.');
    }

    public function approveAll(Request $request, AttendanceService $service): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']])['ids'];
        $ok = 0;
        $skipped = 0;
        foreach (AttendanceMark::pendingApproval()->whereIn('id', $ids)->get() as $mark) {
            try {
                $service->review($request->user(), $mark, true);
                $ok++;
            } catch (AccessControlException) {
                $skipped++;
            }
        }

        return back()->with('status', "{$ok} marcaje(s) aprobado(s)".($skipped ? ", {$skipped} omitido(s) (registrados por usted o de su propia asistencia)." : '.'));
    }

    public function void(Request $request, AttendanceService $service, AttendanceMark $mark): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        try {
            $service->void($request->user(), $mark, $data['reason']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        }

        return back()->with('status', 'Marcaje anulado.');
    }

    public function photo(AttendanceMark $mark): StreamedResponse
    {
        abort_unless($mark->photo_path && Storage::disk('local')->exists($mark->photo_path), 404);

        return Storage::disk('local')->response($mark->photo_path);
    }
}
