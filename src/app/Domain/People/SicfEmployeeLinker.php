<?php

namespace App\Domain\People;

use App\Integration\Sicf\SicfClient;
use App\Models\Employee;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 2.11 · Enlaza las fichas del portal con las del SICF por la cédula, consultando la API del SICF
 * (GET api/portal/v1/employees). Con el enlace, el empleado ve sus volantes. Nunca cambia un
 * enlace ya hecho ni enlaza si la cédula aparece más de una vez en el SICF.
 */
class SicfEmployeeLinker
{
    /** @var array<string, list<int>> cédulas del SICF de la última consulta (para explicar por qué no se enlazó) */
    private array $lastDirectory = [];

    public function __construct(private readonly SicfClient $sicf, private readonly EmployeeService $employees)
    {
    }

    /**
     * @return array{status: string, linked: int, pending: int, message: string}
     */
    public function linkAll(?string $document = null): array
    {
        if (! $this->sicf->enabled()) {
            return ['status' => 'not_configured', 'linked' => 0, 'pending' => 0, 'message' => 'La conexión con el SICF no está configurada.'];
        }
        try {
            // La lista completa: el SICF puede guardar la cédula con guiones; aquí se comparan normalizadas
            $response = $this->sicf->get('api/portal/v1/employees');
        } catch (\Throwable $e) {
            Log::warning('Portal KN enlace SICF: '.$e->getMessage());

            return ['status' => 'error', 'linked' => 0, 'pending' => 0, 'message' => 'No se pudo consultar el SICF.'];
        }
        if (in_array($response->status(), [404, 405], true)) {
            return ['status' => 'unavailable', 'linked' => 0, 'pending' => 0, 'message' => 'El SICF todavía no publica la lista de empleados (falta integrar su rama feature/api-portal-empleados).'];
        }
        if (! $response->successful() || ! is_array($response->json('data'))) {
            return ['status' => 'error', 'linked' => 0, 'pending' => 0, 'message' => 'El SICF respondió HTTP '.$response->status().'.'];
        }

        $byDocument = [];
        foreach ($response->json('data') as $row) {
            $doc = Employee::normalizeDocument((string) ($row['document_number'] ?? ''));
            if ($doc && isset($row['id'])) {
                $byDocument[$doc][] = (int) $row['id'];
            }
        }
        $this->lastDirectory = $byDocument;
        $linked = 0;
        $query = Employee::query()->whereNull('sicf_employee_id')->whereNotNull('document_number');
        if ($document) {
            $query->where('document_number', Employee::normalizeDocument($document));
        }
        foreach ($query->get() as $employee) {
            $ids = array_values(array_unique($byDocument[$employee->document_number] ?? []));
            if (count($ids) !== 1 || Employee::where('sicf_employee_id', $ids[0])->exists()) {
                continue;
            }
            $this->employees->linkSicf($employee, $ids[0], 'enlace automático por cédula');
            $linked++;
        }
        $pending = Employee::where('status', 'active')->whereNull('sicf_employee_id')->count();

        return ['status' => 'ok', 'linked' => $linked, 'pending' => $pending,
            'message' => "Fichas enlazadas con el SICF: {$linked}. Activas sin enlazar: {$pending}."
                .($pending > 0 ? ' Las que siguen sin enlazar no tienen un empleado con su cédula en el SICF (o está repetido o ya enlazado): ábralas y toque «Enlazar ahora» para ver el motivo.' : '')];
    }

    /**
     * 2.28.2 · «Enlazar ahora» desde la ficha: consulta el SICF en el momento y, si no puede enlazar,
     * dice exactamente por qué (no existe en el SICF, cédula repetida, ya enlazado a otra ficha o
     * conexión). Sin la espera de 10 minutos del enlace al abrir los volantes.
     *
     * @return array{linked: bool, message: string}
     */
    public function linkNow(Employee $employee): array
    {
        if ($employee->sicf_employee_id) {
            return ['linked' => true, 'message' => "Ya estaba enlazada con el empleado n.º {$employee->sicf_employee_id} del SICF."];
        }
        if (! $employee->document_number) {
            return ['linked' => false, 'message' => 'La ficha no tiene cédula: agréguela y vuelva a tocar «Enlazar ahora».'];
        }

        $r = $this->linkAll($employee->document_number);
        if ($r['status'] !== 'ok') {
            return ['linked' => false, 'message' => $r['message']];
        }
        if ($employee->refresh()->sicf_employee_id) {
            return ['linked' => true, 'message' => "Ficha enlazada con el empleado n.º {$employee->sicf_employee_id} del SICF: ya puede ver sus volantes."];
        }

        $ids = array_values(array_unique($this->lastDirectory[$employee->document_number] ?? []));
        $cedula = $employee->formattedDocument() ?: $employee->document_number;
        if ($ids === []) {
            return ['linked' => false, 'message' => "El SICF no tiene ningún empleado con la cédula {$cedula}. Créelo primero en el SICF "
                .'(Nómina › Empleados › Nuevo empleado, con esa misma cédula, su salario y su fecha de ingreso) y vuelva a tocar «Enlazar ahora»: se enlaza al instante.'];
        }
        if (count($ids) > 1) {
            return ['linked' => false, 'message' => "La cédula {$cedula} aparece ".count($ids).' veces en el SICF (empleados n.º '.implode(', ', $ids).'). Deje una sola en el SICF y vuelva a intentarlo.'];
        }
        $other = Employee::where('sicf_employee_id', $ids[0])->first();

        return ['linked' => false, 'message' => "El empleado n.º {$ids[0]} del SICF ya está enlazado con la ficha de "
            .($other?->fullName() ?? 'otra persona').'. Revise cuál de las dos fichas es la correcta.'];
    }

    /** Intenta enlazar una ficha (como mucho una vez cada 10 minutos). */
    public function linkOne(Employee $employee): bool
    {
        if ($employee->sicf_employee_id || ! $employee->document_number
            || ! Cache::add('sicf-link-try:'.$employee->id, 1, now()->addMinutes(10))) {
            return (bool) $employee->sicf_employee_id;
        }
        $this->linkAll($employee->document_number);

        return (bool) $employee->refresh()->sicf_employee_id;
    }
}
