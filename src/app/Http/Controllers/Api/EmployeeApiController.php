<?php

namespace App\Http\Controllers\Api;

use App\Domain\Identity\AccessControlException;
use App\Domain\People\EmployeeService;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Empleados para el SICF-RD (API firmada). Contrato en INTEGRACION_SICF.md.
 * Se comparte solo lo necesario para reconocer a la persona: sin teléfono,
 * correo, dirección ni notas.
 */
class EmployeeApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(Employee::STATUSES))],
            'updated_since' => ['nullable', 'date'],
        ]);
        $employees = Employee::query()
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['updated_since'] ?? null, fn ($q, $d) => $q->where('updated_at', '>=', $d))
            ->orderBy('id')->get();

        return response()->json(['success' => true, 'count' => $employees->count(), 'data' => $employees->map(fn ($e) => $this->present($e))]);
    }

    public function byDocument(string $document): JsonResponse
    {
        $employee = Employee::where('document_number', Employee::normalizeDocument($document))->first();

        return $employee
            ? response()->json(['success' => true, 'data' => $this->present($employee)])
            : response()->json(['success' => false, 'message' => 'No existe un empleado con ese documento.'], 404);
    }

    public function linkSicf(Request $request, Employee $employee, EmployeeService $service): JsonResponse
    {
        $data = $request->validate(['sicf_employee_id' => ['present', 'nullable', 'integer', 'min:1']]);
        try {
            $service->linkSicf($employee, $data['sicf_employee_id'], (string) $request->header('X-KN-Client'));
        } catch (AccessControlException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
        }

        return response()->json(['success' => true, 'data' => $this->present($employee->fresh())]);
    }

    private function present(Employee $e): array
    {
        return [
            'id' => $e->id,
            'code' => $e->code,
            'first_name' => $e->first_name,
            'last_name' => $e->last_name,
            'full_name' => $e->fullName(),
            'document_type' => $e->document_type,
            'document_number' => $e->document_number,
            'position_title' => $e->position_title,
            'department' => $e->department,
            'hire_date' => $e->hire_date?->toDateString(),
            'status' => $e->status,
            'termination_date' => $e->termination_date?->toDateString(),
            'sicf_employee_id' => $e->sicf_employee_id,
            'updated_at' => $e->updated_at?->toIso8601String(),
        ];
    }
}
