<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditLogger;
use App\Domain\People\EmployeeService;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fase 2 · Migra las fichas de empleados del portal legado (conexión "legacy").
 *  - Solo la ficha operativa y personal: salario, banco y nómina se quedan
 *    fuera (son del SICF-RD).
 *  - Enlaza cada usuario ya migrado con su ficha (users.employee_id).
 *  - Idempotente: reconoce fichas ya migradas por legacy_employee_id o cédula.
 */
class ImportLegacyEmployeesCommand extends Command
{
    protected $signature = 'portalkn:import-legacy-employees {--dry-run : Solo muestra lo que haría}';

    protected $description = 'Importa las fichas de empleados del portal legado y las enlaza con sus usuarios';

    public function handle(AuditLogger $audit): int
    {
        if (! config('database.connections.legacy')) {
            $this->error('Configure LEGACY_DB_DATABASE en .env con la base legada importada.');

            return self::FAILURE;
        }
        $legacy = DB::connection('legacy');
        $legacyUserByEmployee = $legacy->table('users')->whereNotNull('employee_id')->pluck('id', 'employee_id');
        $dry = (bool) $this->option('dry-run');
        $rows = [];
        $created = $linked = 0;

        foreach ($legacy->table('employees')->orderBy('id')->get() as $old) {
            $document = Employee::normalizeDocument($old->document_number);
            $employee = Employee::where('legacy_employee_id', $old->id)
                ->when($document, fn ($q) => $q->orWhere('document_number', $document))->first();
            $result = $employee ? 'ya existe' : 'nueva';

            if (! $employee && ! $dry) {
                $employee = DB::transaction(function () use ($old, $document, $audit) {
                    $text = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
                    $employee = Employee::create([
                        'code' => $text($old->employee_code) ? Str::upper($text($old->employee_code)) : null,
                        'first_name' => EmployeeService::properCase((string) $old->first_name),
                        'last_name' => EmployeeService::properCase((string) $old->last_name),
                        'document_type' => $text($old->document_type) ?: 'cedula',
                        'document_number' => $document,
                        'phone' => $text($old->phone),
                        'email' => $text($old->email) ? Str::lower($text($old->email)) : null,
                        'address' => $text($old->physical_address),
                        'position_title' => $text($old->position_title) ? EmployeeService::properCase($old->position_title) : null,
                        'department' => $text($old->department) ? EmployeeService::properCase($old->department) : null,
                        'hire_date' => $old->hire_date,
                        'status' => array_key_exists((string) $old->employment_status, Employee::STATUSES) ? $old->employment_status : 'active',
                        'legacy_employee_id' => $old->id,
                    ]);
                    $audit->record('employees.imported_from_legacy', null, $employee, null,
                        ['legacy_employee_id' => $old->id, 'code' => $employee->code, 'status' => $employee->status]);

                    return $employee;
                });
                $created++;
            }

            // Enlace con el usuario migrado de la Fase 1
            $userLabel = '—';
            $legacyUserId = $legacyUserByEmployee[$old->id] ?? null;
            $user = $legacyUserId ? User::where('legacy_user_id', $legacyUserId)->first() : null;
            if ($user) {
                $userLabel = $user->username;
                if ($employee && $user->employee_id === null && ! Employee::find($employee->id)?->user && ! $dry) {
                    $user->forceFill(['employee_id' => $employee->id])->save();
                    $audit->record('employees.user_linked', null, $employee, ['user' => null], ['user' => $user->username], 'Importación del portal anterior');
                    $linked++;
                    $userLabel .= ' (enlazado)';
                }
            }
            $rows[] = [$old->id, $old->employee_code, EmployeeService::properCase($old->first_name.' '.$old->last_name),
                $old->position_title, $old->employment_status, $userLabel, $result];
        }

        $this->table(['ID legado', 'Código', 'Nombre', 'Puesto', 'Estado', 'Usuario', 'Resultado'], $rows);
        $this->info($dry ? 'Simulación: no se escribió nada.' : "Fichas nuevas: {$created}. Usuarios enlazados: {$linked}.");
        $this->line('No se importan salarios, cuentas bancarias ni datos de nómina: pertenecen al SICF-RD.');

        return self::SUCCESS;
    }
}
