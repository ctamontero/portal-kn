<?php

namespace App\Domain\People;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Integration\Sicf\SicfClient;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 2.56 · Consulta los empleados del SICF (GET api/portal/v1/employees, solo lectura) y permite importarlos al portal:
 * crea la ficha ya enlazada (con el código del SICF) y, si se pide, su usuario con contraseña temporal y roles.
 * El SICF no cambia en nada: el portal solo lee.
 */
class SicfEmployeeImporter
{
    public function __construct(
        private readonly SicfClient $sicf,
        private readonly EmployeeService $employees,
        private readonly AccessControlService $access,
    ) {
    }

    /**
     * Empleados del SICF con su estado frente al portal.
     *
     * @return array{status: string, message: string, rows: list<array<string, mixed>>}
     */
    public function directory(): array
    {
        if (! $this->sicf->enabled()) {
            return ['status' => 'not_configured', 'message' => 'La conexión con el SICF no está configurada.', 'rows' => []];
        }
        try {
            $response = $this->sicf->get('api/portal/v1/employees');
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => 'No se pudo consultar el SICF.', 'rows' => []];
        }
        if (! $response->successful() || ! is_array($response->json('data'))) {
            return ['status' => 'error', 'message' => 'El SICF respondió HTTP '.$response->status().'.', 'rows' => []];
        }
        $linked = Employee::whereNotNull('sicf_employee_id')->pluck('id', 'sicf_employee_id')->all();
        $byDoc = Employee::whereNotNull('document_number')->get(['id', 'document_number', 'sicf_employee_id'])->keyBy('document_number');
        $docCount = [];
        foreach ($response->json('data') as $r) {
            $d = Employee::normalizeDocument((string) ($r['document_number'] ?? ''));
            if ($d) {
                $docCount[$d] = ($docCount[$d] ?? 0) + 1;
            }
        }
        $rows = [];
        foreach ($response->json('data') as $r) {
            if (! isset($r['id'])) {
                continue;
            }
            $id = (int) $r['id'];
            $doc = Employee::normalizeDocument((string) ($r['document_number'] ?? ''));
            $state = 'new';
            $portalId = null;
            if (isset($linked[$id])) {
                [$state, $portalId] = ['linked', $linked[$id]];
            } elseif ($doc && isset($byDoc[$doc])) {
                [$state, $portalId] = ['same_document', $byDoc[$doc]->id];   // hay ficha con esa cédula: se enlaza, no se duplica
            } elseif ($doc && ($docCount[$doc] ?? 0) > 1) {
                $state = 'duplicated';
            } elseif (! $doc) {
                $state = 'no_document';
            }
            $rows[] = [
                'id' => $id,
                'code' => $r['code'] ?? null,
                'first_name' => trim((string) ($r['first_name'] ?? '')),
                'last_name' => trim((string) ($r['last_name'] ?? '')),
                'document_type' => $r['document_type'] ?? null,
                'document_number' => $doc,
                'is_active' => (bool) ($r['is_active'] ?? true),
                'position' => $r['position'] ?? null,
                'department' => $r['department'] ?? null,
                'hire_date' => $r['hire_date'] ?? null,
                'phone' => $r['phone'] ?? null,
                'email' => $r['email'] ?? null,
                'state' => $state,
                'portal_employee_id' => $portalId,
                'suggested_username' => $this->suggestUsername((string) ($r['first_name'] ?? ''), (string) ($r['last_name'] ?? '')),
            ];
        }
        usort($rows, fn ($a, $b) => [$a['state'] !== 'new', ! $a['is_active'], $a['last_name']] <=> [$b['state'] !== 'new', ! $b['is_active'], $b['last_name']]);

        return ['status' => 'ok', 'message' => count($rows).' empleado(s) en el SICF.', 'rows' => $rows];
    }

    /**
     * Importa los empleados elegidos. $choices: sicf_id => ['user' => bool, 'username' => ?string, 'roles' => list<string>]
     *
     * @return array{employees: int, linked: int, users: list<array{name:string, username:string, password:string}>, errors: list<string>}
     */
    public function import(User $actor, array $choices): array
    {
        if (! $actor->hasPermission('employees.manage')) {
            throw new AccessControlException('No tiene permiso para administrar empleados.');
        }
        $dir = $this->directory();
        if ($dir['status'] !== 'ok') {
            throw new AccessControlException($dir['message']);
        }
        $rows = collect($dir['rows'])->keyBy('id');
        $out = ['employees' => 0, 'linked' => 0, 'users' => [], 'errors' => []];
        $allowedRoles = Role::pluck('slug')->all();
        foreach ($choices as $sicfId => $choice) {
            $row = $rows[(int) $sicfId] ?? null;
            $label = $row ? trim($row['first_name'].' '.$row['last_name']) : "SICF #{$sicfId}";
            if (! $row) {
                $out['errors'][] = "{$label}: ya no aparece en el SICF.";
                continue;
            }
            try {
                DB::transaction(function () use ($actor, $row, $choice, $allowedRoles, &$out) {
                    if ($row['state'] === 'linked') {
                        $employee = Employee::findOrFail($row['portal_employee_id']);
                    } elseif ($row['state'] === 'same_document') {
                        $employee = Employee::findOrFail($row['portal_employee_id']);
                        if ($employee->sicf_employee_id && $employee->sicf_employee_id !== $row['id']) {
                            throw new AccessControlException('la ficha con esa cédula ya está enlazada con otro empleado del SICF.');
                        }
                        $this->employees->linkSicf($employee, $row['id'], 'importación desde el SICF');
                        $out['linked']++;
                    } elseif ($row['state'] === 'new') {
                        if ($row['first_name'] === '' || $row['last_name'] === '') {
                            throw new AccessControlException('el SICF no tiene nombre y apellido.');
                        }
                        $employee = $this->employees->create($actor, array_filter([
                            'first_name' => $row['first_name'],
                            'last_name' => $row['last_name'],
                            'document_type' => array_key_exists((string) $row['document_type'], Employee::DOCUMENT_TYPES) ? $row['document_type'] : 'cedula',
                            'document_number' => $row['document_number'],
                            'position_title' => $row['position'],
                            'department' => $row['department'],
                            'hire_date' => $row['hire_date'],
                            'phone' => $row['phone'],
                            'email' => $row['email'],
                        ], fn ($v) => $v !== null && $v !== ''));
                        $this->employees->linkSicf($employee, $row['id'], 'importación desde el SICF');
                        if (filled($row['code'])) {
                            $employee->forceFill(['code' => mb_strtoupper(trim((string) $row['code']))])->save();
                        }
                        if (! $row['is_active']) {
                            $employee->forceFill(['status' => 'inactive'])->save();
                        }
                        $out['employees']++;
                    } else {
                        throw new AccessControlException($row['state'] === 'duplicated' ? 'la cédula está repetida en el SICF.' : 'no tiene cédula en el SICF.');
                    }

                    if (! empty($choice['user'])) {
                        if (! $actor->hasPermission('users.manage')) {
                            throw new AccessControlException('para crear usuarios necesita administrar usuarios.');
                        }
                        if ($employee->user) {
                            throw new AccessControlException("ya tiene el usuario {$employee->user->username}.");
                        }
                        $username = Str::lower(trim((string) ($choice['username'] ?? ''))) ?: $row['suggested_username'];
                        if (! preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
                            throw new AccessControlException("el usuario «{$username}» no es válido (letras, números, punto, guion).");
                        }
                        if (User::where('username', $username)->exists()) {
                            throw new AccessControlException("el usuario «{$username}» ya existe.");
                        }
                        $roles = array_values(array_intersect((array) ($choice['roles'] ?? []), $allowedRoles));
                        if (in_array(User::SUPERUSER_ROLE, $roles, true) && ! $actor->isSuperuser()) {
                            throw new AccessControlException('solo un superusuario puede dar el rol de superusuario.');
                        }
                        [$user, $password] = $this->access->createUser($actor, [
                            'username' => $username,
                            'name' => trim($employee->first_name.' '.$employee->last_name),
                            'email' => $employee->email && ! User::where('email', Str::lower($employee->email))->exists() ? $employee->email : null,
                        ], $roles);
                        $user->forceFill(['employee_id' => $employee->id])->save();
                        $out['users'][] = ['name' => $user->name, 'username' => $user->username, 'password' => $password];
                    }
                });
            } catch (AccessControlException $e) {
                $out['errors'][] = "{$label}: {$e->getMessage()}";
            }
        }

        return $out;
    }

    public function suggestUsername(string $first, string $last): string
    {
        $f = Str::of(Str::ascii($first))->lower()->replaceMatches('/[^a-z ]/', '')->trim()->explode(' ')->first() ?: 'usuario';
        $l = Str::of(Str::ascii($last))->lower()->replaceMatches('/[^a-z ]/', '')->trim()->explode(' ')->first() ?: '';
        $base = trim($f.($l !== '' ? '.'.$l : ''), '.');
        $name = $base;
        for ($i = 2; User::where('username', $name)->exists(); $i++) {
            $name = $base.$i;
        }

        return $name;
    }
}
