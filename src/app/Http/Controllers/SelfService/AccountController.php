<?php

namespace App\Http\Controllers\SelfService;

use App\Domain\Identity\AccessControlException;
use App\Domain\SelfService\LeaveService;
use App\Domain\SelfService\LegacyPayslips;
use App\Domain\SelfService\PayslipService;
use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** «Mi cuenta» (2.6): volantes de pago y solicitudes de permisos/vacaciones de cada persona. */
class AccountController extends Controller
{
    public function payslips(Request $request, PayslipService $payslips): View
    {
        return view('self-service.payslips', ['result' => $payslips->list($request->user()->employee),
            'legacy' => app(LegacyPayslips::class)->list($request->user()->employee)]);
    }

    /** 2.17 · Volante del portal anterior en PDF (solo los propios). */
    public function legacyPayslip(Request $request, LegacyPayslips $legacy, int $entry): Response
    {
        $employee = $request->user()->employee;
        $p = $legacy->find($employee, $entry);
        abort_unless($p, 404);
        $doc = $legacy->pdf($employee, $p);

        return response($doc['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$doc['name'].'"',
            'Cache-Control' => 'private, no-store']);
    }

    public function payslip(Request $request, PayslipService $payslips, int $payslip): View
    {
        $result = $payslips->show($request->user()->employee, $payslip, $request->query('parte'));
        abort_if($result['status'] === 'not_found', 404);

        return view('self-service.payslip', ['result' => $result, 'employee' => $request->user()->employee]);
    }

    public function leave(Request $request, LeaveService $service): View
    {
        $employee = $request->user()->employee;

        return view('self-service.leave', [
            'employee' => $employee,
            'balance' => $employee ? $service->balance($employee) : null,
            'requests' => $employee ? LeaveRequest::with('decider')->where('employee_id', $employee->id)->latest('start_date')->limit(50)->get() : collect(),
            // 2.17 · la respuesta más reciente de la gerencia a sus vacaciones, visible arriba con su carta
            'answer' => $employee ? LeaveRequest::with(['employee', 'decider'])->where('employee_id', $employee->id)->where('type', 'vacaciones')
                ->whereIn('status', ['approved', 'rejected'])->whereNotNull('decided_at')->where('decided_at', '>=', now()->subDays(120))
                ->latest('decided_at')->latest('id')->first() : null,
        ]);
    }

    public function storeLeave(Request $request, LeaveService $service): RedirectResponse
    {
        $data = $request->validate(self::leaveRules());
        try {
            $leave = $service->request($request->user(), $data);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['start_date' => $e->getMessage()]);
        }

        return redirect()->route('account.leave')->with('status', 'Solicitud enviada: '.$leave->days.' día(s) laborable(s). Le avisaremos cuando se decida.');
    }

    public function cancelLeave(Request $request, LeaveService $service, LeaveRequest $leave): RedirectResponse
    {
        try {
            $service->cancel($request->user(), $leave);
        } catch (AccessControlException $e) {
            return back()->withErrors(['leave' => $e->getMessage()]);
        }

        return back()->with('status', 'Solicitud cancelada.');
    }

    public static function leaveRules(): array
    {
        return [
            'type' => ['required', Rule::in(array_keys(LeaveRequest::TYPES))],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
