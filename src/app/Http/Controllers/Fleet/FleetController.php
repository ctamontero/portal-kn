<?php

namespace App\Http\Controllers\Fleet;

use App\Domain\Fleet\FleetService;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\FleetDocument;
use App\Models\FuelLoad;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRecord;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Operación → Flotilla: vehículos, asignación, planes, mantenimientos, documentos y avisos. */
class FleetController extends Controller
{
    public function index(FleetService $service): View
    {
        return view('fleet.index', [
            'vehicles' => Vehicle::with('driver')->orderBy('code')->get(),
            'alerts' => $service->alerts(),
        ]);
    }

    public function create(): View
    {
        return view('fleet.form', ['vehicle' => new Vehicle(['kind' => 'moto', 'fuel_type' => 'gasolina', 'status' => 'active'])]);
    }

    public function store(Request $request, FleetService $service): RedirectResponse
    {
        try {
            $v = $service->saveVehicle($request->user(), $request->validate(self::vehicleRules()));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['plate' => $e->getMessage()]);
        }

        return redirect()->route('fleet.show', $v)->with('status', 'Vehículo '.$v->code.' creado.');
    }

    public function edit(Vehicle $vehicle): View
    {
        return view('fleet.form', ['vehicle' => $vehicle]);
    }

    public function update(Request $request, FleetService $service, Vehicle $vehicle): RedirectResponse
    {
        try {
            $service->saveVehicle($request->user(), $request->validate(self::vehicleRules($vehicle)), $vehicle);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['odometer_km' => $e->getMessage()]);
        }

        return redirect()->route('fleet.show', $vehicle)->with('status', 'Vehículo actualizado.');
    }

    public function show(Vehicle $vehicle): View
    {
        $vehicle->load(['driver', 'assignments.employee', 'plans', 'documents']);

        return view('fleet.show', [
            'vehicle' => $vehicle,
            'fuel' => $vehicle->fuelLoads()->with(['employee', 'reviewer'])->limit(30)->get(),
            // 2.20 · cargas rechazadas que un superusuario eliminó, con su motivo
            'deletedFuel' => auth()->user()->isSuperuser() ? $vehicle->fuelLoads()->onlyTrashed()->with(['employee', 'deleter'])->limit(20)->get() : collect(),
            'maintenance' => $vehicle->maintenance()->with(['plan', 'reviewer'])->limit(30)->get(),
            'inspections' => $vehicle->inspections()->with('employee')->limit(15)->get(),
            'employees' => Employee::where('status', 'active')->orderBy('first_name')->get(),
            'licenses' => $vehicle->driver ? FleetDocument::where('employee_id', $vehicle->assigned_employee_id)->where('type', 'licencia')->orderByDesc('expires_at')->get() : collect(),
        ]);
    }

    public function assign(Request $request, FleetService $service, Vehicle $vehicle): RedirectResponse
    {
        $data = $request->validate(['employee_id' => ['nullable', 'integer', 'exists:employees,id'], 'note' => ['nullable', 'string', 'max:500']]);
        try {
            $service->assign($request->user(), $vehicle, ! empty($data['employee_id']) ? Employee::find($data['employee_id']) : null, $data['note'] ?? null);
        } catch (AccessControlException $e) {
            return back()->withErrors(['employee_id' => $e->getMessage()]);
        }

        return back()->with('status', 'Asignación guardada.');
    }

    public function plan(Request $request, FleetService $service, Vehicle $vehicle, ?MaintenancePlan $plan = null): RedirectResponse
    {
        abort_if($plan && $plan->vehicle_id !== $vehicle->id, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'tasks' => ['nullable', 'string', 'max:3000'],
            'active' => ['nullable', 'boolean'],
            'every_km' => ['nullable', 'integer', 'min:100', 'max:200000'],
            'every_days' => ['nullable', 'integer', 'min:7', 'max:3650'],
            'last_km' => ['nullable', 'integer', 'min:0'],
            'last_date' => ['nullable', 'date'],
        ]);
        try {
            $service->savePlan($request->user(), $vehicle, $data, $plan);
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['every_km' => $e->getMessage()]);
        }

        return back()->with('status', 'Plan de mantenimiento guardado.');
    }

    public function maintenance(Request $request, FleetService $service, Vehicle $vehicle): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(MaintenanceRecord::KINDS))],
            'maintenance_plan_id' => ['nullable', 'integer'],
            'description' => ['required', 'string', 'min:3', 'max:1000'],
            'workshop' => ['nullable', 'string', 'max:120'],
            'performed_at' => ['required', 'date', 'before_or_equal:today'],
            'odometer_km' => ['nullable', 'integer', 'min:0', 'max:2000000'],
            'amount' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'payment' => ['required', Rule::in(array_keys(MaintenanceRecord::PAYMENTS))],
            'invoice' => ['nullable', 'file', 'max:20480', 'mimes:jpg,jpeg,png,webp,heic,pdf'],
        ]);
        try {
            $service->registerMaintenance($request->user(), $vehicle, $data, $request->file('invoice'));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['description' => $e->getMessage()]);
        }

        return back()->with('status', 'Mantenimiento registrado; queda por aprobar.');
    }

    public function fuel(Request $request, FleetService $service, Vehicle $vehicle): RedirectResponse
    {
        self::prepareReceipt($request);
        $data = $request->validate(self::fuelRules() + ['loaded_at' => ['nullable', 'date', 'before_or_equal:now']]);
        try {
            $service->registerFuel($request->user(), $vehicle, $data, $request->file('receipt'));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['odometer_km' => $e->getMessage()]);
        }

        return back()->with('status', 'Carga de combustible registrada; queda por aprobar.');
    }

    public function document(Request $request, FleetService $service): RedirectResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'type' => ['required', Rule::in(array_keys(FleetDocument::TYPES))],
            'number' => ['nullable', 'string', 'max:60'],
            'issued_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'file' => ['nullable', 'file', 'max:20480', 'mimes:jpg,jpeg,png,webp,heic,pdf'],
        ]);
        unset($data['file']);
        try {
            $service->saveDocument($request->user(), $data, $request->file('file'));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['type' => $e->getMessage()]);
        }

        return back()->with('status', 'Documento guardado.');
    }

    /** Recibo, factura, documento o foto de inspección (oficina de flotilla, o el chofer en lo suyo). */
    public function file(Request $request, string $kind, int $id, int $n = 0): StreamedResponse
    {
        $user = $request->user();
        // 2.13 · el superusuario sigue viendo el documento de un gasto eliminado (lista «Eliminados»)
        $trashed = $user->isSuperuser();
        [$path, $ownerEmployee] = match ($kind) {
            'combustible' => (fn ($m) => [$m->receipt_path, $m->employee_id])(FuelLoad::withTrashed($trashed)->findOrFail($id)),
            'mantenimiento' => (fn ($m) => [$m->invoice_path, null])(MaintenanceRecord::withTrashed($trashed)->findOrFail($id)),
            'documento' => (fn ($m) => [$m->file_path, $m->employee_id])(FleetDocument::findOrFail($id)),
            'inspeccion' => (fn ($m) => [($m->photos ?? [])[$n] ?? null, $m->employee_id])(VehicleInspection::findOrFail($id)),
            default => abort(404),
        };
        abort_unless($user->hasPermission('fleet.view') || ($ownerEmployee && $ownerEmployee === $user->employee_id), 403);
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    public static function vehicleRules(?Vehicle $vehicle = null): array
    {
        return [
            'kind' => ['required', Rule::in(array_keys(Vehicle::KINDS))],
            'plate' => ['required', 'string', 'max:20', Rule::unique('vehicles', 'plate')->ignore($vehicle?->id)],
            'brand' => ['required', 'string', 'max:60'],
            'model' => ['nullable', 'string', 'max:60'],
            'year' => ['nullable', 'integer', 'min:1980', 'max:'.(now()->year + 1)],
            'color' => ['nullable', 'string', 'max:40'],
            'vin' => ['nullable', 'string', 'max:40'],
            'fuel_type' => ['required', Rule::in(array_keys(Vehicle::FUELS))],
            'odometer_km' => ['required', 'integer', 'min:0', 'max:2000000'],
            'status' => ['required', Rule::in(array_keys(Vehicle::STATUSES))],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public static function fuelRules(): array
    {
        return [
            'odometer_km' => ['required', 'integer', 'min:0', 'max:2000000'],
            'gallons' => ['required', 'numeric', 'min:0.1', 'max:200'],
            'amount' => ['required', 'numeric', 'min:1', 'max:999999'],
            'station' => ['nullable', 'string', 'max:120'],
            'payment' => ['nullable', Rule::in(['efectivo', 'caja_chica'])],
            'receipt' => ['nullable', 'image', 'max:15360'],
        ] + self::receiptRules();
    }

    /** 2.12 · Datos del comprobante: todos opcionales (lo vacío se guarda sin valor, nunca rechaza la carga). */
    public static function receiptRules(): array
    {
        return [
            'price_per_gallon' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'itbis' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'fuel_type' => ['nullable', 'string', 'max:60'],
            'supplier_rnc' => ['nullable', 'string', 'regex:/^(\d{9}|\d{11})$/'],
            'ncf' => ['nullable', 'string', 'regex:/^(B\d{10}|E\d{12})$/'],
            'receipt_date' => ['nullable', 'date', 'before_or_equal:today'],
            'security_code' => ['nullable', 'string', 'max:10'],
            'receipt_payment_method' => ['nullable', 'string', 'max:40'],
            'ai_confidence' => ['nullable', Rule::in(['alta', 'media', 'baja'])],
        ];
    }

    /** Limpia antes de validar: RNC solo dígitos, NCF en mayúsculas sin espacios, comas decimales. */
    public static function prepareReceipt(\Illuminate\Http\Request $request): void
    {
        $clean = [];
        foreach (['supplier_rnc' => fn ($v) => preg_replace('/\D+/', '', $v), 'ncf' => fn ($v) => strtoupper(preg_replace('/[\s-]+/', '', $v)),
            'price_per_gallon' => fn ($v) => str_replace(',', '', $v), 'itbis' => fn ($v) => str_replace(',', '', $v)] as $k => $fn) {
            if (is_string($request->input($k)) && trim($request->input($k)) !== '') {
                $clean[$k] = $fn(trim($request->input($k)));
            }
        }
        $request->merge($clean);
    }
}
