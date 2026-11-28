<?php

namespace App\Http\Controllers\Api;

use App\Domain\Cash\DailyClosingService;
use App\Http\Controllers\Controller;
use App\Models\DailyClosing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 2.19 · Solo los cierres APROBADOS (revisados por gerente, encargado o superusuario) salen al SICF, con todo su detalle:
 * montos, justificaciones, combustible por carga (con la clave del gasto de flotilla), incidentes, órdenes y firmas.
 *
 * 2.14 · Cierres diarios cerrados para el SICF-RD (API firmada). El SICF los guarda para control y conciliación, sin asiento,
 * y devuelve su referencia con la versión que tomó (un turno reabierto y vuelto a cerrar sube de versión y se vuelve a ofrecer).
 */
class DailyClosingApiController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = DailyClosing::with(['closer.employee', 'approver.employee'])->where('status', 'approved')->where(fn ($q) => $q->whereNull('legacy_id')->orWhere('version', '>', 1))->where('report_date', '>=', today()->subDays(120)->toDateString())
            ->orderBy('report_date')->get()->map(fn (DailyClosing $c) => [
                'date' => $c->report_date->toDateString(), 'version' => $c->version,
                'cash_income' => (string) $c->cash_income, 'transfer_income' => (string) $c->transfer_income, 'gross_income' => (string) $c->gross_income,
                'office_expenses' => (string) $c->office_expenses, 'petty_cash_expenses' => (string) $c->petty_cash_expenses, 'fuel_expenses' => (string) $c->fuel_expenses,
                'total_expenses' => (string) $c->total_expenses, 'balance' => (string) $c->balance,
                'office_expenses_note' => $c->office_expenses_note, 'petty_cash_note' => $c->petty_cash_note,
                'tickets_opened' => $c->tickets_opened, 'tickets_closed' => $c->tickets_closed, 'tickets_pending' => $c->tickets_pending, 'tickets_total' => $c->tickets_total,
                'notes' => $c->fullNotes() ?: null, 'own_notes' => $c->notes,
                'fuel_detail' => $c->fuel_detail ?? [], 'incidents_detail' => $c->incidents_detail ?? [],
                'status' => $c->status,
                'closed_at' => $c->closed_at?->toIso8601String(), 'closed_by' => DailyClosing::fullName($c->closer),
                'approved_at' => $c->approved_at?->toIso8601String(), 'approved_by' => DailyClosing::fullName($c->approver), 'approval_note' => $c->approval_note,
                'sicf_reference' => $c->sicf_version === $c->version ? $c->sicf_reference : null,
            ]);

        return response()->json(['success' => true, 'count' => $rows->count(), 'data' => $rows]);
    }

    public function markSynced(Request $request, DailyClosingService $service, string $date): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:60'], 'version' => ['required', 'integer', 'min:1']]);
        $closing = DailyClosing::where('report_date', $date)->where('status', 'approved')->first();
        if (! $closing || (int) $data['version'] !== $closing->version) {
            return response()->json(['success' => false, 'message' => 'Cierre no encontrado, reabierto o con otra versión.'], 404);
        }
        $service->markSynced($closing, $data['reference'], (int) $data['version']);

        return response()->json(['success' => true]);
    }
}
