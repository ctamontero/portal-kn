<?php

namespace App\Domain\Fleet;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Integration\Push\PushNotifier;
use App\Models\Employee;
use App\Models\FleetDocument;
use App\Models\FuelLoad;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehicleInspection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Flotilla (2.9). La oficina (fleet.manage) administra vehículos, asignaciones, planes, documentos y
 * mantenimientos; el chofer asignado registra sus cargas de combustible y la inspección diaria.
 * Los gastos (combustible y mantenimiento) quedan «por aprobar»; la gerencia (fleet.approve) los aprueba
 * y entonces el SICF-RD los puede tomar por la API firmada para contabilizarlos.
 */
class FleetService
{
    /** Salto máximo de kilometraje aceptado en un registro del chofer (evita errores de digitación). */
    public const MAX_JUMP_KM = 3000;

    public function __construct(private readonly AuditLogger $audit, private readonly PushNotifier $push)
    {
    }

    public function saveVehicle(User $by, array $data, ?Vehicle $vehicle = null): Vehicle
    {
        $this->need($by, 'fleet.manage');
        $data['plate'] = mb_strtoupper(preg_replace('/\s+/', '', $data['plate']));

        return DB::transaction(function () use ($by, $data, $vehicle) {
            $before = $vehicle?->only(array_keys($data));
            $vehicle ??= new Vehicle(['code' => Vehicle::nextCode()]);
            if ($vehicle->exists && isset($data['odometer_km']) && (int) $data['odometer_km'] < $vehicle->odometer_km && ! $by->isSuperuser() && ! $by->hasPermission('fleet.approve')) {
                throw new AccessControlException('El kilometraje no puede bajar (solo la gerencia lo corrige).');
            }
            $vehicle->fill($data)->save();
            $this->audit->record($before ? 'fleet.vehicle_updated' : 'fleet.vehicle_created', $by, $vehicle, $before, $vehicle->only(array_keys($data)));

            return $vehicle;
        });
    }

    public function assign(User $by, Vehicle $vehicle, ?Employee $employee, ?string $note = null): void
    {
        $this->need($by, 'fleet.manage');
        if ($employee && ! $employee->isActive()) {
            throw new AccessControlException('Ese empleado no está activo.');
        }
        if ($employee && $vehicle->assigned_employee_id === $employee->id) {
            return;
        }
        DB::transaction(function () use ($by, $vehicle, $employee, $note) {
            VehicleAssignment::where('vehicle_id', $vehicle->id)->whereNull('to_at')->update(['to_at' => now(), 'odometer_end' => $vehicle->odometer_km]);
            if ($employee) {
                VehicleAssignment::create(['vehicle_id' => $vehicle->id, 'employee_id' => $employee->id, 'user_id' => $by->id, 'from_at' => now(),
                    'odometer_start' => $vehicle->odometer_km, 'note' => $note]);
            }
            $before = ['assigned_employee_id' => $vehicle->assigned_employee_id];
            $vehicle->forceFill(['assigned_employee_id' => $employee?->id, 'assigned_at' => $employee ? now() : null])->save();
            $this->audit->record('fleet.vehicle_assigned', $by, $vehicle, $before, ['assigned_employee_id' => $employee?->id], $note);
        });
        if ($employee?->user) {
            $this->safePush($employee->user->id, 'Vehículo asignado', $vehicle->label());
        }
    }

    /** Vehículo que puede usar la persona: el que tiene asignado (o cualquiera si es de la oficina de flotilla). */
    public function vehicleFor(User $user, ?Vehicle $vehicle = null): Vehicle
    {
        if ($vehicle && $user->hasPermission('fleet.manage')) {
            return $vehicle;
        }
        $mine = $user->employee_id ? Vehicle::where('assigned_employee_id', $user->employee_id)->where('status', '!=', 'inactive')->first() : null;
        if (! $mine || ($vehicle && $vehicle->id !== $mine->id)) {
            throw new AccessControlException('No tiene un vehículo asignado.');
        }

        return $mine;
    }

    public function registerFuel(User $by, Vehicle $vehicle, array $data, ?UploadedFile $receipt = null): FuelLoad
    {
        $vehicle = $this->vehicleFor($by, $vehicle);
        $km = (int) $data['odometer_km'];
        $this->checkOdometer($by, $vehicle, $km);
        if (! $receipt && ! $by->hasPermission('fleet.manage')) {
            throw new AccessControlException('Tome la foto del recibo.');
        }

        return DB::transaction(function () use ($by, $vehicle, $data, $receipt, $km) {
            $load = FuelLoad::create([
                'vehicle_id' => $vehicle->id, 'employee_id' => $vehicle->assigned_employee_id ?? $by->employee_id, 'user_id' => $by->id,
                'loaded_at' => isset($data['loaded_at']) ? Carbon::parse($data['loaded_at']) : now(), 'odometer_km' => $km,
                'gallons' => $data['gallons'], 'amount' => $data['amount'], 'station' => $data['station'] ?? null,
                'payment' => $data['payment'] ?? 'efectivo', 'status' => 'pending',
                'receipt_path' => $receipt?->store('fleet/'.$vehicle->id.'/combustible', 'local') ?: null,
            ] + self::receiptData($data));
            $vehicle->forceFill(['odometer_km' => max($vehicle->odometer_km, $km)])->save();
            $this->audit->record('fleet.fuel_registered', $by, $load, null, $load->only(['vehicle_id', 'odometer_km', 'gallons', 'amount']));

            return $load;
        });
    }

    /** 2.12 · Campos del comprobante: lo vacío queda sin valor. */
    public static function receiptData(array $data): array
    {
        $out = [];
        foreach (FuelLoad::RECEIPT_FIELDS as $k) {
            $v = $data[$k] ?? null;
            $out[$k] = is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        }

        return $out;
    }

    /** La oficina corrige los datos del comprobante antes de aprobar. */
    public function updateReceipt(User $by, FuelLoad $load, array $data): void
    {
        self::needFuelApproval($by);
        if ($load->status !== 'pending') {
            throw new AccessControlException('Solo se corrigen cargas por aprobar.');
        }
        $before = $load->only(FuelLoad::RECEIPT_FIELDS);
        $load->update(self::receiptData($data + ['ai_confidence' => $load->ai_confidence]));
        $this->audit->record('fleet.fuel_receipt_updated', $by, $load, $before, $load->only(FuelLoad::RECEIPT_FIELDS));
    }

    public function registerMaintenance(User $by, Vehicle $vehicle, array $data, ?UploadedFile $invoice = null): MaintenanceRecord
    {
        $this->need($by, 'fleet.manage');
        if (! empty($data['maintenance_plan_id']) && ! $vehicle->plans()->whereKey($data['maintenance_plan_id'])->exists()) {
            throw new AccessControlException('Ese plan no es de este vehículo.');
        }

        return DB::transaction(function () use ($by, $vehicle, $data, $invoice) {
            $r = MaintenanceRecord::create([
                'vehicle_id' => $vehicle->id, 'maintenance_plan_id' => $data['maintenance_plan_id'] ?? null, 'user_id' => $by->id,
                'kind' => $data['kind'], 'description' => trim($data['description']), 'workshop' => $data['workshop'] ?? null,
                'performed_at' => $data['performed_at'], 'odometer_km' => $data['odometer_km'] ?? null, 'amount' => $data['amount'] ?? 0,
                'payment' => $data['payment'] ?? 'efectivo', 'status' => 'pending',
                'invoice_path' => $invoice?->store('fleet/'.$vehicle->id.'/mantenimiento', 'local') ?: null,
            ]);
            if (! empty($data['odometer_km'])) {
                $vehicle->forceFill(['odometer_km' => max($vehicle->odometer_km, (int) $data['odometer_km'])])->save();
            }
            if ($r->plan) {
                $r->plan->update(['last_km' => $r->odometer_km ?? $vehicle->odometer_km, 'last_date' => $r->performed_at, 'alerted_state' => null, 'alerted_at' => null]);
            }
            $this->audit->record('fleet.maintenance_registered', $by, $r, null, $r->only(['vehicle_id', 'kind', 'amount', 'performed_at']));

            return $r;
        });
    }

    /** 2.23 · El combustible lo aprueba también la secretaría y la supervisión (fleet.approve_fuel), además de la gerencia. */
    public static function canApproveFuel(User $by): bool
    {
        return $by->hasPermission('fleet.approve') || $by->hasPermission('fleet.approve_fuel');
    }

    private static function needFuelApproval(User $by): void
    {
        if (! self::canApproveFuel($by)) {
            throw new AccessControlException('No tiene permiso para aprobar combustible.');
        }
    }

    /**
     * Aprobar o rechazar un gasto. Quien lo registró no lo aprueba, salvo el superusuario con el privilegio
     * reservado (2.13, users.can_self_approve); esa aprobación queda marcada en la auditoría.
     */
    public function review(User $by, FuelLoad|MaintenanceRecord $expense, bool $approve, ?string $note = null): void
    {
        $expense instanceof FuelLoad ? self::needFuelApproval($by) : $this->need($by, 'fleet.approve');
        $own = (int) $expense->user_id === (int) $by->id;
        if ($own && ! $by->canSelfApprove()) {
            throw new AccessControlException('No puede aprobar un gasto que usted registró.');
        }
        DB::transaction(function () use ($by, $expense, $approve, $note, $own) {
            $locked = $expense::lockForUpdate()->findOrFail($expense->id);
            if ($locked->status !== 'pending') {
                throw new AccessControlException('Ese gasto ya fue '.mb_strtolower($locked->statusLabel()).'.');
            }
            if (! $approve && mb_strlen(trim((string) $note)) < 5) {
                throw new AccessControlException('Escriba el motivo del rechazo.');
            }
            $locked->update(['status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $by->id, 'reviewed_at' => now(),
                'review_note' => $note ? mb_substr(trim($note), 0, 500) : null]);
            $this->audit->record($approve ? 'fleet.expense_approved' : 'fleet.expense_rejected', $by, $locked, ['status' => 'pending'],
                ['status' => $locked->status] + ($own ? ['self_approved' => true] : []), $note);
            $expense->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * 2.13 · Eliminar un gasto erróneo (carga de combustible o factura de mantenimiento). Solo superusuario y con motivo.
     * No se borra de la base: queda eliminado (deleted_at/by/reason), con la foto del documento guardada y una
     * copia completa del registro en la auditoría. Si el SICF ya lo contabilizó, primero debe anularse allá
     * ($sicfVoided = confirmación de que ya se anuló). El SICF deja de verlo por la API en cuanto se elimina.
     */
    public function deleteExpense(User $by, FuelLoad|MaintenanceRecord $expense, string $reason, bool $sicfVoided = false): void
    {
        if (! $by->isSuperuser()) {
            throw new AccessControlException('Solo un superusuario puede eliminar gastos.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw new AccessControlException('Escriba el motivo de la eliminación (al menos 10 caracteres).');
        }
        DB::transaction(function () use ($by, $expense, $reason, $sicfVoided) {
            $locked = $expense::lockForUpdate()->findOrFail($expense->id);
            if (self::inSicf($locked) && ! $sicfVoided) {
                throw new AccessControlException('Este gasto ya está contabilizado en el SICF ('.$locked->sicf_reference.'). Anúlelo primero en el SICF y confirme que lo hizo.');
            }
            $snapshot = $locked->attributesToArray();
            $locked->forceFill(['deleted_by' => $by->id, 'delete_reason' => mb_substr($reason, 0, 500)])->save();
            $locked->delete();
            if ($locked->odometer_km && $locked->vehicle && (int) $locked->odometer_km === (int) $locked->vehicle->odometer_km) {
                $this->recomputeOdometer($locked->vehicle);
            }
            $this->audit->record('fleet.expense_deleted', $by, $locked, $snapshot, ['deleted' => true, 'sicf_voided' => $sicfVoided], $reason);
            $expense->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** Ya lo tomó el SICF (las cargas importadas del portal viejo no cuentan: nunca pasaron por la API). */
    public static function inSicf(FuelLoad|MaintenanceRecord $expense): bool
    {
        return filled($expense->sicf_reference) && $expense->sicf_reference !== 'PORTAL-ANTERIOR';
    }

    /** El kilometraje del vehículo vuelve al mayor que quede en sus registros vigentes (nunca por debajo de la última inspección). */
    private function recomputeOdometer(Vehicle $vehicle): void
    {
        $km = max(
            (int) FuelLoad::where('vehicle_id', $vehicle->id)->max('odometer_km'),
            (int) MaintenanceRecord::where('vehicle_id', $vehicle->id)->max('odometer_km'),
            (int) VehicleInspection::where('vehicle_id', $vehicle->id)->max('odometer_km'),
        );
        if ($km > 0 && $km < $vehicle->odometer_km) {
            $before = ['odometer_km' => $vehicle->odometer_km];
            $vehicle->forceFill(['odometer_km' => $km])->save();
            $this->audit->record('fleet.odometer_recomputed', null, $vehicle, $before, ['odometer_km' => $km], 'Gasto eliminado');
        }
    }

    /** @param  array<string, string>  $items  ok | falla | na por punto */
    public function inspect(User $by, Vehicle $vehicle, array $items, int $odometer, ?string $notes, array $photos = []): VehicleInspection
    {
        $vehicle = $this->vehicleFor($by, $vehicle);
        $this->checkOdometer($by, $vehicle, $odometer);
        $clean = [];
        foreach (array_keys(VehicleInspection::ITEMS) as $key) {
            $v = $items[$key] ?? null;
            if (! in_array($v, ['ok', 'falla', 'na'], true)) {
                throw new AccessControlException('Marque todos los puntos de la inspección.');
            }
            $clean[$key] = $v;
        }
        $issues = in_array('falla', $clean, true);
        if ($issues && mb_strlen(trim((string) $notes)) < 5) {
            throw new AccessControlException('Describa la falla encontrada.');
        }
        $inspection = DB::transaction(function () use ($by, $vehicle, $clean, $odometer, $notes, $photos, $issues) {
            $paths = array_values(array_filter(array_map(fn (UploadedFile $f) => $f->store('fleet/'.$vehicle->id.'/inspecciones', 'local'), $photos)));
            $i = VehicleInspection::create([
                'vehicle_id' => $vehicle->id, 'employee_id' => $by->employee_id, 'user_id' => $by->id, 'inspected_at' => now(),
                'odometer_km' => $odometer, 'items' => $clean, 'has_issues' => $issues, 'notes' => $notes ? trim($notes) : null, 'photos' => $paths ?: null,
            ]);
            $vehicle->forceFill(['odometer_km' => max($vehicle->odometer_km, $odometer)])->save();

            return $i;
        });
        if ($issues) {
            $labels = implode(', ', array_map(fn ($k) => VehicleInspection::ITEMS[$k], $inspection->failures()));
            User::where('is_active', true)->get()->filter(fn (User $u) => $u->id !== $by->id && $u->hasPermission('fleet.manage'))
                ->each(fn (User $u) => $this->safePush($u->id, 'Falla en inspección · '.$vehicle->plate, $labels));
        }

        return $inspection;
    }

    public function saveDocument(User $by, array $data, ?UploadedFile $file = null): FleetDocument
    {
        $this->need($by, 'fleet.manage');
        if (empty($data['vehicle_id']) === empty($data['employee_id'])) {
            throw new AccessControlException('El documento es de un vehículo o de un empleado (licencia).');
        }
        $doc = FleetDocument::create($data + ['user_id' => $by->id, 'file_path' => $file?->store('fleet/documentos', 'local') ?: null]);
        $this->audit->record('fleet.document_saved', $by, $doc, null, $doc->only(['type', 'vehicle_id', 'employee_id', 'expires_at']));

        return $doc;
    }

    public function savePlan(User $by, Vehicle $vehicle, array $data, ?MaintenancePlan $plan = null): MaintenancePlan
    {
        $this->need($by, 'fleet.manage');
        if (empty($data['every_km']) && empty($data['every_days'])) {
            throw new AccessControlException('Indique cada cuántos kilómetros o cada cuántos días.');
        }
        $plan ??= new MaintenancePlan(['vehicle_id' => $vehicle->id]);
        $data['tasks'] = array_key_exists('tasks', $data) ? (trim((string) $data['tasks']) ?: null) : $plan->tasks;
        $data['active'] = array_key_exists('active', $data) ? (bool) $data['active'] : ($plan->exists ? $plan->active : true);
        // si cambió la próxima fecha o el kilometraje, las alertas vuelven a empezar
        $plan->fill($data);
        if ($plan->isDirty(['last_km', 'last_date', 'every_km', 'every_days'])) {
            $plan->fill(['alerted_state' => null, 'alerted_at' => null]);
        }
        $plan->save();
        $this->audit->record('fleet.plan_saved', $by, $plan, null, $plan->only(['name', 'tasks', 'every_km', 'every_days', 'last_km', 'last_date', 'active']));

        return $plan;
    }

    /** Avisos de la flotilla para la oficina. */
    public function alerts(): array
    {
        $vehicles = Vehicle::with(['driver', 'plans'])->where('status', '!=', 'inactive')->get();

        return [
            'documents' => FleetDocument::with(['vehicle', 'employee'])->whereNotNull('expires_at')->where('expires_at', '<=', today()->addDays(FleetDocument::SOON_DAYS))
                ->orderBy('expires_at')->get(),
            'maintenance' => $vehicles->flatMap(fn ($v) => $v->plans->where('active', true)->filter(fn ($p) => $p->state($v->odometer_km) !== 'ok')
                ->map(fn ($p) => ['vehicle' => $v, 'plan' => $p, 'state' => $p->state($v->odometer_km)]))->values(),
            'not_inspected' => $vehicles->filter(fn ($v) => $v->status === 'active' && $v->assigned_employee_id && ! $v->inspectedToday())->values(),
            'pending_expenses' => FuelLoad::where('status', 'pending')->count() + MaintenanceRecord::where('status', 'pending')->count(),
        ];
    }

    private function checkOdometer(User $by, Vehicle $vehicle, int $km): void
    {
        if ($by->hasPermission('fleet.manage')) {
            return;
        }
        if ($km < $vehicle->odometer_km) {
            throw new AccessControlException('El kilometraje no puede ser menor al último registrado ('.number_format($vehicle->odometer_km).' km).');
        }
        if ($vehicle->odometer_km > 0 && $km - $vehicle->odometer_km > self::MAX_JUMP_KM) {
            throw new AccessControlException('El kilometraje parece muy alto (más de '.number_format(self::MAX_JUMP_KM).' km desde el último). Revíselo.');
        }
    }

    private function need(User $user, string $permission): void
    {
        if (! $user->hasPermission($permission)) {
            throw new AccessControlException('No tiene permiso para esta acción de flotilla.');
        }
    }

    private function safePush(int $userId, string $title, string $body): void
    {
        try {
            $this->push->toUser($userId, $title, $body, ['type' => 'fleet'], 'avisos');
        } catch (\Throwable) {
            // sin aviso no se deshace nada
        }
    }
}
