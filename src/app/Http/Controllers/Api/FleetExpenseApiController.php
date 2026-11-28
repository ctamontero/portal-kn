<?php

namespace App\Http\Controllers\Api;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\FuelLoad;
use App\Models\MaintenanceRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Gastos de flotilla aprobados para el SICF-RD (API firmada, 2.9). El SICF los lee y, al contabilizarlos,
 * devuelve su referencia (PUT …/sicf) para que no se tomen dos veces.
 */
class FleetExpenseApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['updated_since' => ['nullable', 'date'], 'pending_only' => ['nullable', 'boolean']]);
        $pendingOnly = $request->boolean('pending_only', true);
        $fuel = FuelLoad::with(['vehicle', 'employee'])->where('status', 'approved')
            ->when($pendingOnly, fn ($q) => $q->whereNull('sicf_reference'))
            ->when($data['updated_since'] ?? null, fn ($q, $d) => $q->where('updated_at', '>=', $d))->orderBy('id')->limit(500)->get()
            ->map(fn (FuelLoad $f) => [
                'key' => 'combustible-'.$f->id, 'type' => 'combustible', 'id' => $f->id, 'date' => $f->loaded_at->toDateString(),
                'amount' => (string) $f->amount, 'currency' => 'DOP', 'payment' => $f->payment,
                'description' => 'Combustible '.$f->vehicle->plate.' · '.rtrim(rtrim((string) $f->gallons, '0'), '.').' gal · '.number_format($f->odometer_km).' km'.($f->station ? ' · '.$f->station : ''),
                'vehicle' => ['code' => $f->vehicle->code, 'plate' => $f->vehicle->plate],
                'employee' => $f->employee ? ['sicf_employee_id' => $f->employee->sicf_employee_id, 'document_number' => $f->employee->document_number, 'name' => $f->employee->fullName()] : null,
                'approved_at' => $f->reviewed_at?->toIso8601String(), 'sicf_reference' => $f->sicf_reference,
                // 2.12 · datos del comprobante (null si no se leyeron ni se escribieron)
                'ncf' => $f->ncf, 'supplier_rnc' => $f->supplier_rnc, 'receipt_date' => $f->receipt_date?->toDateString(),
                'itbis' => $f->itbis !== null ? (string) $f->itbis : null, 'price_per_gallon' => $f->price_per_gallon !== null ? (string) $f->price_per_gallon : null,
                'fuel_type' => $f->fuel_type,
            ]);
        $maint = MaintenanceRecord::with('vehicle')->where('status', 'approved')
            ->when($pendingOnly, fn ($q) => $q->whereNull('sicf_reference'))
            ->when($data['updated_since'] ?? null, fn ($q, $d) => $q->where('updated_at', '>=', $d))->orderBy('id')->limit(500)->get()
            ->map(fn (MaintenanceRecord $m) => [
                'key' => 'mantenimiento-'.$m->id, 'type' => 'mantenimiento', 'id' => $m->id, 'date' => $m->performed_at->toDateString(),
                'amount' => (string) $m->amount, 'currency' => 'DOP', 'payment' => $m->payment,
                'description' => $m->kindLabel().' '.$m->vehicle->plate.': '.$m->description.($m->workshop ? ' · '.$m->workshop : ''),
                'vehicle' => ['code' => $m->vehicle->code, 'plate' => $m->vehicle->plate], 'employee' => null,
                'approved_at' => $m->reviewed_at?->toIso8601String(), 'sicf_reference' => $m->sicf_reference,
            ]);
        $all = $fuel->concat($maint)->values();

        return response()->json(['success' => true, 'count' => $all->count(), 'data' => $all]);
    }

    public function markSynced(Request $request, AuditLogger $audit, string $type, int $id): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:60']]);
        $model = match ($type) {
            'combustible' => FuelLoad::find($id),
            'mantenimiento' => MaintenanceRecord::find($id),
            default => null,
        };
        if (! $model || $model->status !== 'approved') {
            return response()->json(['success' => false, 'message' => 'Gasto no encontrado o no aprobado.'], 404);
        }
        if ($model->sicf_reference && $model->sicf_reference !== $data['reference']) {
            return response()->json(['success' => false, 'message' => 'Ese gasto ya tiene otra referencia del SICF: '.$model->sicf_reference], 409);
        }
        $model->update(['sicf_reference' => $data['reference'], 'sicf_synced_at' => now()]);
        $audit->record('fleet.expense_sicf_linked', null, $model, null, ['sicf_reference' => $data['reference']]);

        return response()->json(['success' => true]);
    }
}
