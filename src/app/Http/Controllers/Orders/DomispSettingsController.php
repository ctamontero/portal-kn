<?php

namespace App\Http\Controllers\Orders;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Integration\Domisp\DomispClient;
use App\Integration\Domisp\DomispException;
use App\Models\DomispSyncRun;
use App\Models\Employee;
use App\Models\WorkOrderType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Integraciones → DomISP: conexión, tipos de orden, enlace del personal. Solo integrations.manage. */
class DomispSettingsController extends Controller
{
    public function __construct(private readonly DomispClient $domisp, private readonly AuditLogger $audit)
    {
    }

    public function edit(Request $request): View
    {
        $staff = null;
        $staffError = null;
        if ($request->boolean('personal') && $this->domisp->isReady()) {
            try {
                $staff = $this->domisp->staff();
            } catch (DomispException $e) {
                $staffError = $e->getMessage();
            }
        }

        return view('orders.domisp-settings', [
            'settings' => $this->domisp->settings(),
            'types' => WorkOrderType::orderBy('name')->get(),
            'employees' => Employee::where('status', 'active')->orderBy('first_name')->get(),
            'staff' => $staff,
            'staffError' => $staffError,
            'runs' => DomispSyncRun::latest('id')->limit(10)->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'base_url' => ['nullable', 'url:https', 'max:255'],
            'api_key' => ['nullable', 'string', 'min:8', 'max:255'],
            'timeout' => ['required', 'integer', 'between:5,60'],
            'import_limit' => ['required', 'integer', 'between:1,500'],
            'close_remote' => ['boolean'],
            'types' => ['array'],
            'types.*.sla_hours' => ['required', 'integer', 'between:1,720'],
            'types.*.is_active' => ['boolean'],
            'types.*.domisp_type' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
        ], ['base_url.url' => 'La URL debe empezar con https://.']);

        $remoteTypes = collect($data['types'] ?? [])->pluck('domisp_type')->filter();
        if ($remoteTypes->count() !== $remoteTypes->unique()->count()) {
            return back()->withInput()->withErrors(['types' => 'Dos tipos de orden no pueden usar el mismo tipo de DomISP.']);
        }

        $settings = $this->domisp->settings();
        $before = ['enabled' => $settings->is_enabled, 'config' => $settings->config, 'api_key' => $settings->maskedSecret()];
        if (($data['enabled'] ?? false) && ! ($data['base_url'] ?? null)) {
            return back()->withInput()->withErrors(['base_url' => 'Para activar la conexión hace falta la URL.']);
        }
        if (($data['enabled'] ?? false) && ! ($data['api_key'] ?? null) && ! $settings->secret) {
            return back()->withInput()->withErrors(['api_key' => 'Para activar la conexión hace falta la API Key.']);
        }

        $settings->fill([
            'is_enabled' => (bool) ($data['enabled'] ?? false),
            'config' => [
                'base_url' => $data['base_url'] ?? null,
                'timeout' => (int) $data['timeout'],
                'import_limit' => (int) $data['import_limit'],
                'close_remote' => (bool) ($data['close_remote'] ?? false),
            ],
            'updated_by' => $request->user()->id,
        ]);
        if (! empty($data['api_key'])) {
            $settings->secret = $data['api_key'];
        }
        $settings->save();

        foreach ($data['types'] ?? [] as $id => $t) {
            WorkOrderType::whereKey($id)->update([
                'sla_minutes' => (int) $t['sla_hours'] * 60,
                'is_active' => (bool) ($t['is_active'] ?? false),
                'domisp_type' => ($t['domisp_type'] ?? null) ?: null,
            ]);
        }
        $this->domisp->refresh();
        $this->audit->record('integrations.domisp_updated', $request->user(), $settings, $before,
            ['enabled' => $settings->is_enabled, 'config' => $settings->config, 'api_key' => $settings->maskedSecret(), 'types' => $data['types'] ?? []]);

        return redirect()->route('integrations.domisp')->with('status', 'Configuración de DomISP guardada.');
    }

    public function test(): RedirectResponse
    {
        try {
            $staff = $this->domisp->staff();
            $types = WorkOrderType::where('is_active', true)->whereNotNull('domisp_type')->get();
            $parts = [];
            foreach ($types as $type) {
                try {
                    $parts[] = $type->name.': '.count($this->domisp->orders($type->domisp_type, 5)).' ticket(s) de muestra';
                } catch (DomispException $e) {
                    $parts[] = $type->name.': '.$e->getMessage();
                }
            }

            return back()->with('status', 'Conexión correcta. Personal en DomISP: '.count($staff).'. '.implode(' · ', $parts));
        } catch (DomispException $e) {
            return back()->with('warning', 'No se pudo conectar: '.$e->getMessage());
        }
    }

    public function mapStaff(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'map' => ['array'],
            'map.*.staff_id' => ['nullable', 'integer', 'min:1'],
            'map.*.staff_name' => ['nullable', 'string', 'max:190'],
        ]);
        $ids = collect($data['map'] ?? [])->pluck('staff_id')->filter();
        if ($ids->count() !== $ids->unique()->count()) {
            return back()->withErrors(['map' => 'Un usuario de DomISP no puede quedar enlazado a dos empleados.']);
        }
        $usedElsewhere = Employee::whereIn('domisp_staff_id', $ids)->whereNotIn('id', array_keys($data['map'] ?? []))->exists();
        if ($usedElsewhere) {
            return back()->withErrors(['map' => 'Uno de esos usuarios de DomISP ya está enlazado a un empleado inactivo.']);
        }
        $changes = [];
        foreach ($data['map'] ?? [] as $employeeId => $row) {
            $employee = Employee::find($employeeId);
            if (! $employee) {
                continue;
            }
            $staffId = ($row['staff_id'] ?? null) ? (int) $row['staff_id'] : null;
            if ($employee->domisp_staff_id !== $staffId) {
                $changes[] = ['employee' => $employee->fullName(), 'from' => $employee->domisp_staff_id, 'to' => $staffId];
                $employee->forceFill(['domisp_staff_id' => null])->save();
            }
        }
        foreach ($data['map'] ?? [] as $employeeId => $row) {
            $staffId = ($row['staff_id'] ?? null) ? (int) $row['staff_id'] : null;
            Employee::whereKey($employeeId)->update(['domisp_staff_id' => $staffId, 'domisp_staff_name' => $staffId ? ($row['staff_name'] ?? null) : null]);
        }
        if ($changes) {
            $this->audit->record('integrations.domisp_staff_mapped', $request->user(), 'DomISP', null, ['changes' => $changes]);
        }

        return redirect()->route('integrations.domisp', ['personal' => 1])->with('status', 'Enlace del personal guardado.');
    }

    public static function typeOptions(): array
    {
        return ['repair' => 'repair (reparaciones / soporte)', 'installation' => 'installation (instalaciones)'];
    }
}
