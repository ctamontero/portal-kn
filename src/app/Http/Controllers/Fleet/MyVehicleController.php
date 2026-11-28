<?php

namespace App\Http\Controllers\Fleet;

use App\Domain\Fleet\FleetService;
use App\Domain\Identity\AccessControlException;
use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Mi cuenta → Mi vehículo: el chofer registra su combustible y la inspección diaria. */
class MyVehicleController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $vehicle = $user->employee_id ? Vehicle::with(['plans', 'documents'])->where('assigned_employee_id', $user->employee_id)->where('status', '!=', 'inactive')->first() : null;

        return view('fleet.mine', [
            'vehicle' => $vehicle,
            'fuel' => $vehicle ? $vehicle->fuelLoads()->where('employee_id', $user->employee_id)->limit(10)->get() : collect(),
            'inspectedToday' => $vehicle?->inspectedToday() ?? false,
        ]);
    }

    public function fuel(Request $request, FleetService $service): RedirectResponse
    {
        FleetController::prepareReceipt($request);
        $data = $request->validate(FleetController::fuelRules());
        try {
            $service->registerFuel($request->user(), $service->vehicleFor($request->user()), $data, $request->file('receipt'));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['odometer_km' => $e->getMessage()]);
        }

        return back()->with('status', 'Carga registrada. La oficina la revisará.');
    }

    public function inspect(Request $request, FleetService $service): RedirectResponse
    {
        $data = $request->validate(self::inspectionRules());
        try {
            $i = $service->inspect($request->user(), $service->vehicleFor($request->user()), $data['items'] ?? [], (int) $data['odometer_km'],
                $data['notes'] ?? null, $request->file('photos', []));
        } catch (AccessControlException $e) {
            return back()->withInput()->withErrors(['items' => $e->getMessage()]);
        }

        return back()->with('status', $i->has_issues ? 'Inspección guardada con fallas: la oficina fue avisada.' : 'Inspección guardada. ¡Buen viaje!');
    }

    public static function inspectionRules(): array
    {
        return [
            'odometer_km' => ['required', 'integer', 'min:0', 'max:2000000'],
            'items' => ['required', 'array'],
            'items.*' => ['in:ok,falla,na'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'photos' => ['nullable', 'array', 'max:6'],
            'photos.*' => ['image', 'max:15360'],
        ];
    }

    public static function itemKeys(): array
    {
        return array_keys(VehicleInspection::ITEMS);
    }
}
