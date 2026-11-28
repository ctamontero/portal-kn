<?php

namespace App\Http\Controllers\Fleet;

use App\Domain\Fleet\FleetService;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\FuelLoad;
use App\Models\MaintenanceRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Flotilla → Gastos: combustible y mantenimiento por aprobar, y lo ya aprobado (pasa al SICF). */
class FleetExpenseController extends Controller
{
    public function index(Request $request): View
    {
        $statuses = ['pending', 'approved', 'rejected'];
        if ($request->user()->isSuperuser()) {
            $statuses[] = 'deleted';   // 2.13 · solo el superusuario ve los eliminados
        }
        $status = in_array($request->query('estado'), $statuses, true) ? $request->query('estado') : 'pending';
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('mes')) ? Carbon::parse($request->query('mes').'-01') : null;
        $scope = fn ($q) => $status === 'deleted' ? $q->onlyTrashed()->with('deleter') : $q->where('status', $status);
        $fuel = FuelLoad::with(['vehicle', 'employee', 'user', 'reviewer'])->tap($scope)
            ->when($month, fn ($q) => $q->whereBetween('loaded_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()]))
            ->orderByDesc($status === 'deleted' ? 'deleted_at' : 'loaded_at')->limit(200)->get();
        $maintenance = MaintenanceRecord::with(['vehicle', 'user', 'reviewer'])->tap($scope)
            ->when($month, fn ($q) => $q->whereBetween('performed_at', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()]))
            ->orderByDesc($status === 'deleted' ? 'deleted_at' : 'performed_at')->limit(200)->get();

        return view('fleet.expenses', ['status' => $status, 'fuel' => $fuel, 'maintenance' => $maintenance, 'month' => $month,
            'total' => $fuel->sum('amount') + $maintenance->sum('amount')]);
    }

    /** 2.12 · Corregir los datos del comprobante antes de aprobar. */
    public function receipt(Request $request, FleetService $service, FuelLoad $load): RedirectResponse
    {
        FleetController::prepareReceipt($request);
        $data = $request->validate(\Illuminate\Support\Arr::except(FleetController::receiptRules(), ['ai_confidence']));
        try {
            $service->updateReceipt($request->user(), $load, $data);
        } catch (AccessControlException $e) {
            return back()->withErrors(['ncf' => $e->getMessage()]);
        }

        return back()->with('status', 'Datos del comprobante guardados.');
    }

    /** 2.12 · «Leer comprobante con IA» en las pantallas (oficina o el técnico con su vehículo). */
    public function read(Request $request, FleetService $service, \App\Domain\Fleet\FuelReceiptReader $reader): \Illuminate\Http\JsonResponse
    {
        if (! $request->user()->hasPermission('fleet.manage')) {
            try {
                $service->vehicleFor($request->user());
            } catch (AccessControlException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
            }
        }
        $request->validate(['receipt' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240']], [], ['receipt' => 'foto del comprobante']);
        [$status, $body] = $reader->read($request->file('receipt'));

        return response()->json($body, $status);
    }

    /** 2.13 · Eliminar un gasto erróneo (solo superusuario, con motivo y auditoría). */
    public function destroy(Request $request, FleetService $service, string $kind, int $id): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500'], 'confirm_sicf' => ['nullable', 'boolean']],
            [], ['reason' => 'motivo']);
        $expense = $kind === 'combustible' ? FuelLoad::findOrFail($id) : ($kind === 'mantenimiento' ? MaintenanceRecord::findOrFail($id) : abort(404));
        try {
            $service->deleteExpense($request->user(), $expense, $data['reason'], (bool) ($data['confirm_sicf'] ?? false));
        } catch (AccessControlException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        }

        return back()->with('status', 'Gasto eliminado. Queda en la lista «Eliminados» y en la auditoría.');
    }

    public function review(Request $request, FleetService $service, string $kind, int $id): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:500']]);
        $expense = $kind === 'combustible' ? FuelLoad::findOrFail($id) : ($kind === 'mantenimiento' ? MaintenanceRecord::findOrFail($id) : abort(404));
        try {
            $service->review($request->user(), $expense, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withErrors(['decision' => $e->getMessage()]);
        }

        return back()->with('status', 'Gasto '.mb_strtolower($expense->statusLabel()).'.');
    }
}
