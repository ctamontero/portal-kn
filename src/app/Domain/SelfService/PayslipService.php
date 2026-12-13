<?php

namespace App\Domain\SelfService;

use App\Integration\Sicf\SicfClient;
use App\Models\Employee;
use Illuminate\Support\Facades\Log;

/**
 * Volantes de pago (2.6): la nómina es del SICF-RD; el portal los consulta en vivo por la API
 * firmada y no guarda copia. El empleado solo puede pedir los suyos: el id del SICF sale de su
 * propia ficha, nunca de lo que envía el navegador o la app. Contrato: INTEGRACION_SICF.md (v2).
 */
class PayslipService
{
    public function __construct(private readonly SicfClient $sicf)
    {
    }

    /** @return array{status: string, message: ?string, data: array} */
    public function list(?Employee $employee): array
    {
        if ($blocked = $this->blocked($employee)) {
            return $blocked;
        }

        return $this->call('api/portal/v1/payslips?employee_id='.$employee->sicf_employee_id, fn (array $json) => array_values(array_map(
            fn ($p) => self::header($p), array_filter((array) ($json['data'] ?? []), 'is_array'))));
    }

    /** @return array{status: string, message: ?string, data: array} */
    public function show(?Employee $employee, int $id): array
    {
        if ($blocked = $this->blocked($employee)) {
            return $blocked;
        }

        return $this->call('api/portal/v1/payslips/'.$id.'?employee_id='.$employee->sicf_employee_id, function (array $json) {
            $p = (array) ($json['data'] ?? []);

            return self::header($p) + [
                'earnings' => self::lines($p['earnings'] ?? []),
                'deductions_detail' => self::lines($p['deductions_detail'] ?? $p['deductions_lines'] ?? []),
                'notes' => isset($p['notes']) ? (string) $p['notes'] : null,
            ];
        });
    }

    private function blocked(?Employee $employee): ?array
    {
        // 2.11 · Si aún no está enlazada, se intenta enlazar por la cédula en ese momento
        if ($employee && ! $employee->sicf_employee_id && $this->sicf->enabled()) {
            app(\App\Domain\People\SicfEmployeeLinker::class)->linkOne($employee);
        }

        return match (true) {
            ! $employee => ['status' => 'not_linked', 'message' => 'Su usuario no está enlazado con una ficha de empleado.', 'data' => []],
            ! $this->sicf->enabled() => ['status' => 'not_configured', 'message' => 'La consulta de volantes con la nómina (SICF) aún no está conectada.', 'data' => []],
            ! $employee->sicf_employee_id => ['status' => 'not_linked', 'message' => 'Su ficha aún no está enlazada con la nómina: la cédula de su ficha no aparece en el SICF. Avise a la oficina.', 'data' => []],
            default => null,
        };
    }

    private function call(string $path, callable $map): array
    {
        try {
            $response = $this->sicf->get($path);
        } catch (\Throwable $e) {
            Log::warning('Portal KN volantes: '.$e->getMessage());

            return ['status' => 'error', 'message' => 'No se pudo consultar la nómina en este momento. Intente más tarde.', 'data' => []];
        }
        if (in_array($response->status(), [404, 405, 501], true) && ! $response->json('success')) {
            return $response->status() === 404 && $response->json('message')
                ? ['status' => 'not_found', 'message' => 'Volante no encontrado.', 'data' => []]
                : ['status' => 'unavailable', 'message' => 'La nómina todavía no publica volantes para el portal.', 'data' => []];
        }
        if (! $response->successful() || ! is_array($response->json())) {
            Log::warning('Portal KN volantes: SICF respondió HTTP '.$response->status());

            return ['status' => 'error', 'message' => 'No se pudo consultar la nómina en este momento. Intente más tarde.', 'data' => []];
        }

        return ['status' => 'ok', 'message' => null, 'data' => $map($response->json())];
    }

    private static function header(array $p): array
    {
        return [
            'id' => (int) ($p['id'] ?? 0),
            'period' => (string) ($p['period'] ?? ''),
            'kind' => isset($p['kind']) ? (string) $p['kind'] : null,   // 2.39 · QUINCENA, REGALIA o LIQUIDACION (contrato v2 del SICF)
            'period_start' => $p['period_start'] ?? null,
            'period_end' => $p['period_end'] ?? null,
            'pay_date' => $p['pay_date'] ?? null,
            'gross' => self::money($p['gross'] ?? null),
            'deductions' => self::money($p['deductions'] ?? null),
            'net' => self::money($p['net'] ?? null),
            'currency' => (string) ($p['currency'] ?? 'DOP'),
        ];
    }

    private static function lines(mixed $lines): array
    {
        return array_values(array_map(fn ($l) => ['concept' => (string) ($l['concept'] ?? ''), 'amount' => self::money($l['amount'] ?? null)],
            array_filter(is_array($lines) ? $lines : [], 'is_array')));
    }

    private static function money(mixed $v): ?string
    {
        return is_numeric($v) ? number_format((float) $v, 2, '.', '') : null;
    }
}
