<?php

namespace App\Http\Controllers\Cash;

use App\Domain\Attendance\AttendanceService;
use App\Domain\Attendance\ShiftOpenings;
use App\Domain\Identity\AccessControlException;
use App\Domain\Tracking\LocationTracker;
use App\Http\Controllers\Controller;
use App\Models\AttendanceImport;
use App\Models\AttendanceSetting;
use App\Models\LatePunchWarning;
use App\Models\ShiftOpening;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Caja → Abrir turno.
 * 2.22: ponches del ponchador, pase de lista y avisos de ponche tarde.
 * 2.30: todo deshabilitado hasta «Abrir turno»; ponche propio con un botón; efectivo de apertura (caja chica y caja general);
 *       «Confirmar apertura de turno» guarda todo y lo deja fijo; «Cancelar y salir» no guarda; el superusuario reabre (mes en curso).
 */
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
        $user = $request->user();

        return view('cash.shift', [
            'date' => $date, 'isToday' => $date->isSameDay(today()), 'shift' => $shift,
            'editable' => $shift !== null && $shift->isEditable() && ($date->isSameDay(today()) || $shift->reopened_at !== null),
            'employees' => ShiftOpenings::employees($date, $user),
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

        return redirect()->route('cash.shift')->with('status', 'Turno abierto a las '.$shift->opened_at->format('h:i A').'. Ponche su entrada, pase lista y anote el efectivo de apertura.');
    }

    public function pull(Request $request, AttendanceService $service, ShiftOpenings $shifts): RedirectResponse
    {
        try {
            $shift = $shifts->editableToday($request->user());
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
            $shift = $shifts->editableToday($request->user());
            $i = $service->import($request->user(), $request->file('file'));
        } catch (AccessControlException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }
        $msg = self::summary($i);
        $shift->forceFill(['clock_pulled_at' => now(), 'clock_result' => mb_substr('Archivo: '.$msg, 0, 500)])->save();

        return back()->with('status', 'Archivo del ponchador: '.$msg);
    }

    /** 2.30 · Quien abre el turno poncha su propia entrada (hora del servidor). */
    public function punch(Request $request, AttendanceService $service, ShiftOpenings $shifts): RedirectResponse
    {
        try {
            $shifts->editableToday($request->user());
            $mark = $service->mark($request->user(), 'web', LocationTracker::fromRequest($request), $request->ip());
        } catch (AccessControlException $e) {
            return back()->withErrors(['punch' => $e->getMessage()]);
        }

        return back()->with('status', 'Su '.mb_strtolower($mark->typeLabel()).' quedó ponchada a las '.$mark->marked_at->format('h:i A').'.');
    }

    public function confirm(Request $request, ShiftOpening $shift, ShiftOpenings $shifts): RedirectResponse
    {
        $data = $request->validate([
            'rows' => ['nullable', 'array'], 'rows.*.status' => ['nullable', 'in:present,absent'], 'rows.*.time' => ['nullable', 'string', 'max:5'],
            'petty_cash_open' => ['nullable', 'string', 'max:30'], 'general_cash_open' => ['nullable', 'string', 'max:30'],
        ]);
        try {
            $r = $shifts->confirm($request->user(), $shift, $data['rows'] ?? [], $data['petty_cash_open'] ?? null, $data['general_cash_open'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['confirm' => $e->getMessage()]);
        }
        if ($r['errors']) {
            return back()->withInput()->withErrors(['confirm' => implode(' ', $r['errors'])]);
        }
        $msg = "Apertura de turno confirmada: {$r['present']} presente(s), {$r['absent']} ausente(s).";
        if ($r['present'] && ! $request->user()->hasPermission('attendance.approve')) {
            $msg .= ' Las entradas sin ponche quedan por aprobar.';
        }

        return redirect()->route('cash.shift', ['fecha' => $shift->shift_date->toDateString()])->with('status', $msg)->with('shift_saved', $shift->id);
    }

    public function cancel(Request $request, ShiftOpening $shift, ShiftOpenings $shifts): RedirectResponse
    {
        try {
            $shifts->cancel($request->user(), $shift);
        } catch (AccessControlException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }

        return redirect()->route('dashboard')->with('status', 'Salió de la apertura de turno sin guardar cambios.')->with('shift_saved', $shift->id);
    }

    public function reopen(Request $request, ShiftOpening $shift, ShiftOpenings $shifts): RedirectResponse
    {
        try {
            $shifts->reopen($request->user(), $shift);
        } catch (AccessControlException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }

        return redirect()->route('cash.shift', ['fecha' => $shift->shift_date->toDateString()])
            ->with('status', 'Apertura del '.$shift->shift_date->format('d/m/Y').' reabierta. Haga los cambios y confirme de nuevo (o «Cancelar y salir» para dejarla como estaba).');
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
