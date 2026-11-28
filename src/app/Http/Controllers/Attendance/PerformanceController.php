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
}
