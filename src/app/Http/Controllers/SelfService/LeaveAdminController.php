<?php

namespace App\Http\Controllers\SelfService;

use App\Domain\Identity\AccessControlException;
use App\Domain\SelfService\LeaveService;
use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Personal → Permisos y vacaciones: la oficina aprueba o rechaza (permiso leave.approve). */
class LeaveAdminController extends Controller
{
    public function index(Request $request, LeaveService $service): View
    {
        $tab = in_array($request->query('estado'), ['pending', 'approved', 'rejected', 'cancelled', 'todas'], true) ? $request->query('estado') : 'pending';
        $requests = LeaveRequest::with(['employee', 'user', 'decider'])
            ->when($tab !== 'todas', fn ($q) => $q->where('status', $tab))
            ->orderBy($tab === 'pending' ? 'start_date' : 'updated_at', $tab === 'pending' ? 'asc' : 'desc')
            ->paginate(30)->withQueryString();

        return view('people.leave.index', [
            'tab' => $tab, 'requests' => $requests,
            'counts' => LeaveRequest::selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status'),
            // 2.15 · el saldo de cada solicitud, a la fecha en que empiezan las vacaciones
            'balances' => $requests->getCollection()->where('type', 'vacaciones')->filter(fn ($r) => $r->employee)
                ->mapWithKeys(fn ($r) => [$r->id => $service->balance($r->employee, $r->start_date)]),
        ]);
    }

    /** 2.8 · La gerencia cambia las fechas (los días se recalculan). */
    public function reschedule(Request $request, LeaveService $service, LeaveRequest $leave): RedirectResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $service->reschedule($request->user(), $leave, $data['start_date'], $data['end_date'] ?? null, $data['note'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withErrors(['leave' => $e->getMessage()]);
        }

        return back()->with('status', 'Fechas cambiadas: '.$leave->start_date->format('d/m/Y').' al '.$leave->end_date->format('d/m/Y').' ('.$leave->days.' días).');
    }

    public function decide(Request $request, LeaveService $service, LeaveRequest $leave): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['nullable', 'string', 'max:500'],
            'days' => ['nullable', 'integer', 'min:1', 'max:400'],
        ]);
        try {
            $service->decide($request->user(), $leave, $data['decision'] === 'approve', $data['note'] ?? null, $data['days'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withErrors(['leave' => $e->getMessage()]);
        }

        return back()->with('status', 'Solicitud de '.$leave->employee->fullName().': '.mb_strtolower($leave->fresh()->statusLabel()).'.');
    }
}
