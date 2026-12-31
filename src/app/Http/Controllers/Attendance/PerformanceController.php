<?php

namespace App\Http\Controllers\Attendance;

use App\Domain\Attendance\PerformanceService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\SelfService\MyAttendanceController;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Personal → Desempeño: KPI del mes por empleado (sin montos). */
class PerformanceController extends Controller
{
    public function __invoke(Request $request, PerformanceService $service): View
    {
        $month = MyAttendanceController::month($request);
        $rows = Employee::with('user')->where('status', 'active')->orderBy('first_name')->get()
            ->map(fn (Employee $e) => ['employee' => $e, 'k' => $service->forEmployee($e, $month), 'field' => (bool) $e->user?->hasPermission('orders.own')]);

        return view('attendance.performance', ['rows' => $rows->sortByDesc('field')->values(), 'month' => $month]);
    }

    /** 2.50 · Las encuestas de satisfacción del mes de un empleado (las mismas que cuentan en su KPI). */
    public function surveys(Request $request, Employee $employee, PerformanceService $service): View
    {
        $month = MyAttendanceController::month($request);

        return view('attendance.surveys', ['employee' => $employee, 'month' => $month,
            'k' => $service->forEmployee($employee, $month), 'surveys' => $service->surveysFor($employee, $month)]);
    }
}
