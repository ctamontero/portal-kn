<?php

namespace App\Http\Controllers\SelfService;

use App\Domain\Attendance\AttendanceService;
use App\Domain\Identity\AccessControlException;
use App\Domain\Tracking\LocationTracker;
use App\Http\Controllers\Controller;
use App\Models\AttendanceMark;
use App\Models\AttendanceSetting;
use App\Models\LatePunchWarning;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Mi cuenta → Mi asistencia: marcar entrada/salida en el portal (desde la oficina) y ver el mes. */
class MyAttendanceController extends Controller
{
    public function index(Request $request, AttendanceService $service): View
    {
        $employee = $request->user()->employee;
        $month = self::month($request);

        return view('attendance.mine', [
            'employee' => $employee, 'month' => $month,
            'next' => $employee ? $service->nextType($employee) : null,
            'today' => $employee ? AttendanceMark::valid()->where('employee_id', $employee->id)->whereDate('marked_at', today())->orderBy('marked_at')->get() : collect(),
            'summary' => $employee ? $service->summary($employee, $month->copy()->startOfMonth(), $month->copy()->endOfMonth()) : null,
            'officeIp' => AttendanceSetting::current()->isOfficeIp($request->ip()),
        ]);
    }

    public function store(Request $request, AttendanceService $service): RedirectResponse
    {
        try {
            $mark = $service->mark($request->user(), 'web', LocationTracker::fromRequest($request), $request->ip());
        } catch (AccessControlException $e) {
            return back()->withErrors(['mark' => $e->getMessage()]);
        }

        return back()->with('status', $mark->typeLabel().' registrada a las '.$mark->marked_at->format('h:i A').'.');
    }

    /** 2.22 · El técnico leyó el aviso de ponche tarde (se marcan leídos todos los que se le mostraron). */
    public function acknowledge(Request $request, LatePunchWarning $warning): RedirectResponse
    {
        abort_unless($warning->user_id === $request->user()->id, 404);
        LatePunchWarning::pendingFor($request->user())->where('id', '<=', $warning->id)->update(['acknowledged_at' => now()]);

        return back();
    }

    public static function month(Request $request): Carbon
    {
        $m = (string) $request->query('mes');

        return preg_match('/^\d{4}-\d{2}$/', $m) ? Carbon::createFromFormat('Y-m-d', $m.'-01')->startOfDay() : now()->startOfMonth();
    }
}
