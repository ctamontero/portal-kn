<?php

namespace App\Domain\People;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reglas de la ficha de empleados. Todo cambio queda en la auditoría.
 * El enlace con el SICF solo lo escribe la API firmada (linkSicf).
 */
class EmployeeService
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function create(?User $actor, array $data): Employee
    {
        $this->assertCanManage($actor);

        return DB::transaction(function () use ($actor, $data) {
            // 2.32 · el código lo pone el SICF al enlazar la ficha; mientras tanto queda uno provisional «KN-0000»
            unset($data['code']);
            $employee = Employee::create($this->clean($data) + ['status' => 'active']);
            if (! $employee->code) {
                $employee->forceFill(['code' => 'KN-'.str_pad((string) $employee->id, 4, '0', STR_PAD_LEFT)])->save();
            }
            $this->audit->record('employees.created', $actor, $employee, null, $this->snapshot($employee));

            return $employee;
        });
    }

    public function update(User $actor, Employee $employee, array $data): Employee
    {
        $this->assertCanManage($actor);
        $before = $this->snapshot($employee);
        if ($employee->sicf_employee_id) {
            unset($data['code']);   // 2.32 · enlazada: el código es el del SICF
        }
        $employee->fill($this->clean($data))->save();
        $after = $this->snapshot($employee);
        if ($before !== $after) {
            $this->audit->record('employees.updated', $actor, $employee, ...$this->diff($before, $after));
        }

        return $employee;
    }

    /** Cambia el estado laboral. Al desvincular o inactivar se desactiva su usuario del portal. */
    public function changeStatus(User $actor, Employee $employee, string $status, string $reason, ?string $date = null): void
    {
        $this->assertCanManage($actor);
        if (! array_key_exists($status, Employee::STATUSES)) {
            throw new AccessControlException('Estado no válido.');
        }
        if ($status === $employee->status) {
            return;
        }
        $user = $employee->user;
        if ($user && $actor->is($user) && $status !== 'active') {
            throw new AccessControlException('No puede cambiar el estado de su propia ficha.');
        }
        if ($user && $user->isSuperuser() && ! $actor->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede cambiar la ficha de un superusuario.');
        }

        DB::transaction(function () use ($actor, $employee, $status, $reason, $date, $user) {
            $before = ['status' => $employee->status, 'termination_date' => $employee->termination_date?->toDateString()];
            $employee->forceFill([
                'status' => $status,
                'termination_date' => $status === 'terminated' ? ($date ?: now()->toDateString()) : null,
            ])->save();
            $this->audit->record('employees.status_changed', $actor, $employee, $before,
                ['status' => $status, 'termination_date' => $employee->termination_date?->toDateString()], $reason);

            if ($user && $user->is_active && in_array($status, ['inactive', 'terminated'], true)) {
                if ($user->isSuperuser() && $this->activeSuperuserCount() <= 1) {
                    throw new AccessControlException('Es el único superusuario activo: asigne otro antes de desvincularlo.');
                }
                $user->forceFill(['is_active' => false])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $this->audit->record('users.deactivated', $actor, $user, ['is_active' => true], ['is_active' => false],
                    'Automático: ficha de empleado '.Employee::STATUSES[$status].'. '.$reason);
            }
            // 2.49 · al terminar la relación laboral se borran las fotos y la huella facial (según el consentimiento)
            if ($user && $status === 'terminated' && ($fp = \App\Models\FaceProfile::where('user_id', $user->id)->first())) {
                app(\App\Domain\Identity\Face\FaceAuth::class)->remove($fp);
                $this->audit->record('face.removed', $actor, $user, null, null, 'Automático: empleado desvinculado.');
            }
        });
    }

    /** Enlaza (o desenlaza con null) el usuario del portal con la ficha. */
    public function linkUser(User $actor, Employee $employee, ?User $user): void
    {
        $this->assertCanManage($actor);
        if (! $actor->hasPermission('users.manage')) {
            throw new AccessControlException('Para enlazar usuarios también necesita administrar usuarios.');
        }
        $current = $employee->user;
        if ($user && $user->employee_id && $user->employee_id !== $employee->id) {
            throw new AccessControlException("El usuario {$user->username} ya está enlazado con otra ficha.");
        }
        foreach (array_filter([$current, $user]) as $touched) {
            if ($touched->isSuperuser() && ! $actor->isSuperuser()) {
                throw new AccessControlException('Solo un superusuario puede enlazar o desenlazar a un superusuario.');
            }
        }
        DB::transaction(function () use ($actor, $employee, $current, $user) {
            if ($current && (! $user || ! $current->is($user))) {
                $current->forceFill(['employee_id' => null])->save();
            }
            $user?->forceFill(['employee_id' => $employee->id])->save();
            $this->audit->record('employees.user_linked', $actor, $employee,
                ['user' => $current?->username], ['user' => $user?->username]);
        });
    }

    /** Lo llama el SICF por la API firmada cuando reconoce al empleado por su cédula. */
    public function linkSicf(Employee $employee, ?int $sicfEmployeeId, string $client): void
    {
        if ($sicfEmployeeId !== null) {
            $taken = Employee::where('sicf_employee_id', $sicfEmployeeId)->whereKeyNot($employee->id)->exists();
            if ($taken) {
                throw new AccessControlException('Ese empleado del SICF ya está enlazado con otra ficha.');
            }
        }
        $before = ['sicf_employee_id' => $employee->sicf_employee_id];
        $employee->forceFill([
            'sicf_employee_id' => $sicfEmployeeId,
            'sicf_linked_at' => $sicfEmployeeId ? now() : null,
        ])->save();
        $this->audit->record('employees.sicf_linked', null, $employee, $before,
            ['sicf_employee_id' => $sicfEmployeeId], "API {$client}");
    }

    /* ---------------- apoyo ---------------- */

    private function assertCanManage(?User $actor): void
    {
        if ($actor !== null && ! $actor->hasPermission('employees.manage')) {
            throw new AccessControlException('No tiene permiso para administrar empleados.');
        }
    }

    private function clean(array $data): array
    {
        $text = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
        $out = [];
        foreach (['first_name', 'last_name', 'position_title', 'department'] as $f) {
            if (array_key_exists($f, $data)) {
                $out[$f] = $text($data[$f]) === null ? null : self::properCase($text($data[$f]));
            }
        }
        foreach (['phone', 'address', 'notes'] as $f) {
            if (array_key_exists($f, $data)) {
                $out[$f] = $text($data[$f]);
            }
        }
        if (array_key_exists('code', $data)) {
            $out['code'] = $text($data['code']) === null ? null : Str::upper($text($data['code']));
        }
        if (array_key_exists('email', $data)) {
            $out['email'] = $text($data['email']) === null ? null : Str::lower($text($data['email']));
        }
        if (array_key_exists('document_type', $data)) {
            $out['document_type'] = $data['document_type'] ?: 'cedula';
        }
        if (array_key_exists('document_number', $data)) {
            $out['document_number'] = Employee::normalizeDocument($data['document_number']);
        }
        if (array_key_exists('hire_date', $data)) {
            $out['hire_date'] = $text($data['hire_date']);
        }

        return $out;
    }

    /** «JUAN DE LOS SANTOS» → «Juan de los Santos» */
    public static function properCase(string $value): string
    {
        $value = Str::title(Str::lower(preg_replace('/\s+/', ' ', trim($value))));

        return preg_replace_callback('/(?<=\s)(De|Del|La|Las|Los|Y|E)(?=\s)/u', fn ($m) => Str::lower($m[1]), $value);
    }

    private function snapshot(Employee $employee): array
    {
        $data = $employee->only(['code', 'first_name', 'last_name', 'document_type', 'document_number', 'phone',
            'email', 'address', 'position_title', 'department', 'status', 'notes']);
        $data['hire_date'] = $employee->hire_date?->toDateString();

        return $data;
    }

    /** @return array{0: array, 1: array} solo los campos que cambiaron */
    private function diff(array $before, array $after): array
    {
        $keys = array_keys(array_filter($after, fn ($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));

        return [array_intersect_key($before, array_flip($keys)), array_intersect_key($after, array_flip($keys))];
    }

    private function activeSuperuserCount(): int
    {
        return User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('slug', User::SUPERUSER_ROLE))->count();
    }
}
