<?php

namespace App\Http\Controllers\Cash;

use App\Domain\Attendance\AttendanceService;
use App\Domain\Attendance\ShiftOpenings;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\AttendanceImport;
use App\Models\AttendanceSetting;
use App\Models\LatePunchWarning;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** 2.22 · Caja → Abrir turno: ponches del ponchador, pase de lista y avisos de ponche tarde. */
class ShiftOpeningController extends Controller
{
    public function index(Request $request): View
    {
        $f = (string) $request->query('fecha');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) ? Carbon::parse($f)->startOfDay() : today();
        if ($date->gt(today())) {
            $date = today();
        }
        $shift = ShiftOpenings::forDate($date);

        return view('cash.shift', [
            'date' => $date, 'isToday' => $date->isSameDay(today()), 'shift' => $shift,
            'employees' => ShiftOpenings::employees($date),
            'punches' => ShiftOpenings::punches($date),
            'roll' => $shift ? $shift->attendance()->with('recorder')->get()->keyBy('employee_id') : collect(),
            'warnings' => LatePunchWarning::whereDate('shift_date', $date)->get()->keyBy('employee_id'),
            'settings' => AttendanceSetting::current(),
            'imports' => AttendanceImport::latest('id')->limit(3)->get(),
        ]);
    }

    public function open(Request $request, ShiftOpenings $shifts): RedirectResponse
    {
        try {
            $shift = $shifts->open($request->user());
        } catch (AccessControlException $e) {
            return back()->withErrors(['shift' => $e->getMessage()]);
        }

        return redirect()->route('cash.shift')->with('status', 'Turno abierto a las '.$shift->opened_at->format('h:i A').'. Hale los ponches y pase lista.');
    }

    public function pull(Request $request, AttendanceService $service, ShiftOpenings $shifts): RedirectResponse
    {
        try {
            $shift = $shifts->open($request->user());
            $i = $service->pullFromClock($request->user());
        } catch (AccessControlException $e) {
            return back()->withErrors(['clock' => $e->getMessage()]);
        }
        $msg = self::summary($i);
        $shift->forceFill(['clock_pulled_at' => now(), 'clock_result' => mb_substr($msg, 0, 500)])->save();

        return back()->with('status', 'Ponchador: '.$msg);
    }

    public function import(Request $request, AttendanceService $service, ShiftOpenings $shifts): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'extensions:txt,csv,dat,log,tsv']]);
        try {
            $shift = $shifts->open($request->user());
            $i = $service->import($request->user(), $request->file('file'));
        } catch (AccessControlException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }
        $msg = self::summary($i);
        $shift->forceFill(['clock_pulled_at' => now(), 'clock_result' => mb_substr('Archivo: '.$msg, 0, 500)])->save();

        return back()->with('status', 'Archivo del ponchador: '.$msg);
    }

    public function roll(Request $request, ShiftOpenings $shifts): RedirectResponse
    {
        $data = $request->validate(['rows' => ['required', 'array'], 'rows.*.status' => ['nullable', 'in:present,absent'], 'rows.*.time' => ['nullable', 'string', 'max:5']]);
        try {
            $shift = $shifts->open($request->user());
            $r = $shifts->takeRoll($request->user(), $shift, $data['rows']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['roll' => $e->getMessage()]);
        }
        $redirect = redirect()->route('cash.shift');
        if ($r['present'] + $r['absent'] === 0 && ! $r['errors']) {
            return $redirect->withErrors(['roll' => 'Marque al menos un empleado como presente o ausente.']);
        }
        $msg = "Asistencia guardada: {$r['present']} presente(s), {$r['absent']} ausente(s).";
        if ($r['present'] && ! $request->user()->hasPermission('attendance.approve')) {
            $msg .= ' Las entradas sin ponche quedan por aprobar.';
        }
        $redirect->with('status', $msg);

        return $r['errors'] ? $redirect->withErrors(['roll' => implode(' ', $r['errors'])]) : $redirect;
    }

    private static function summary(AttendanceImport $i): string
    {
        $msg = "{$i->imported} marca(s) nueva(s) de {$i->lines}; ya estaban {$i->duplicates}";
        if ($i->invalid) {
            $msg .= "; no válidas {$i->invalid}";
        }
        if ($i->unknown_codes) {
            $msg .= '; códigos sin empleado: '.implode(', ', array_keys($i->unknown_codes));
        }

        return $msg.'.';
    }
}
