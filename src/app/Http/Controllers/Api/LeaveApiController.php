<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Permisos y vacaciones para la nómina del SICF-RD (API firmada, 2.6).
 * Por defecto solo las aprobadas; con updated_since el SICF se entera también de cambios.
 * Sin el motivo escrito por el empleado (puede ser personal).
 */
class LeaveApiController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(LeaveRequest::STATUSES))],
            'type' => ['nullable', Rule::in(array_keys(LeaveRequest::TYPES))],
            'updated_since' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $list = LeaveRequest::with('employee')
            ->where('status', $data['status'] ?? 'approved')
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($data['updated_since'] ?? null, fn ($q, $d) => $q->where('updated_at', '>=', $d))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('end_date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('start_date', '<=', $d))
            ->orderBy('id')->limit(1000)->get();

        return response()->json(['success' => true, 'count' => $list->count(), 'data' => $list->map(fn (LeaveRequest $l) => [
            'id' => $l->id, 'employee_id' => $l->employee_id, 'sicf_employee_id' => $l->employee?->sicf_employee_id,
            'document_number' => $l->employee?->document_number, 'type' => $l->type, 'type_label' => $l->typeLabel(),
            'start_date' => $l->start_date->toDateString(), 'end_date' => $l->end_date->toDateString(), 'days' => $l->days,
            // 2.15 · año trabajado al que corresponden las vacaciones
            'earned_from' => $l->earned_from?->toDateString(), 'earned_to' => $l->earned_to?->toDateString(),
            'status' => $l->status, 'decided_at' => $l->decided_at?->toIso8601String(), 'updated_at' => $l->updated_at?->toIso8601String(),
        ])]);
    }
}
