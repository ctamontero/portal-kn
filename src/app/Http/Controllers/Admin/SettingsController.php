<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\User;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * 2.30 · Administración → Configuraciones: un solo lugar para usuarios, roles y permisos, DomISP, WhatsApp, ponchador,
 * apertura de turno, sitio público y migración. Cada parte se ve solo con su permiso.
 */
class SettingsController extends Controller
{
    /** Las secciones de Configuraciones: [ruta, título, descripción, permiso, rutas que la marcan como activa]. */
    public static function sections(): array
    {
        return [
            ['admin.users.index', 'Usuarios', 'Cuentas, contraseñas, ficha enlazada y teléfonos de cada usuario.', 'users.view', ['admin.users.*']],
            ['admin.devices.index', 'Teléfonos', 'Teléfonos de la app y su estado.', 'users.view', ['admin.devices.*']],
            ['admin.roles.index', 'Roles y permisos', 'Qué puede hacer cada rol (gerente, encargado, secretaría, técnico…).', 'roles.view', ['admin.roles.*']],
            ['integrations.domisp', 'Integración DomISP', 'Llave de la API, sincronización de órdenes y cierres.', 'integrations.manage', ['integrations.domisp*']],
            ['integrations.whatsapp', 'WhatsApp', 'Envío de mensajes y del cierre diario.', 'integrations.manage', ['integrations.whatsapp*']],
            ['recruitment.relay', 'Evaluación pública', 'Página en internet donde los candidatos responden su evaluación (sin abrir puertos).', 'integrations.manage', ['recruitment.relay*']],
            ['integrations.mail', 'Correo electrónico', 'Servidor de correo (SMTP) para enviar los comprobantes de pago, el cierre diario y los avisos.', 'integrations.manage', ['integrations.mail*']],
            ['attendance.settings', 'Ponchador y asistencia', 'Ubicación y radio de la oficina, horarios, feriados, códigos y conexión del ponchador.', 'attendance.manage', ['attendance.settings']],
            ['admin.settings.orders', 'Órdenes y SLA', 'Alerta de órdenes sin salir, recordatorios, horario laboral, firma del cliente por tipo de orden, encuesta de satisfacción y actualización de cajas NAP al cerrar.', 'integrations.manage', ['admin.settings.orders*']],
            ['admin.settings.company', 'Empresa y contratos', 'Datos de la empresa, planes y tarifas que llenan el contrato de las instalaciones y la hoja de servicio de los soportes.', 'integrations.manage', ['admin.settings.company*']],
            ['admin.settings.shift', 'Apertura de turno', 'Quién poncha, a quién ve la secretaría en el pase de lista y reglas de la apertura.', 'attendance.manage', ['admin.settings.shift*']],
            ['site.admin.settings', 'Sitio público', 'Página pública de la empresa.', 'site.manage', ['site.admin.*']],
            ['migration.index', 'Migración', 'Datos del portal anterior.', 'migration.run', ['migration.*']],
            ['admin.readiness', 'Lista para producción', 'Revisión de lo que falta para operar.', 'migration.run', ['admin.readiness']],
        ];
    }

    /** Secciones que este usuario puede abrir. */
    public static function visibleFor(?User $user): array
    {
        return $user ? array_values(array_filter(self::sections(), fn ($s) => $user->hasPermission($s[3]))) : [];
    }

    public function index(Request $request): View
    {
        $sections = self::visibleFor($request->user());
        abort_if($sections === [], 403);

        return view('admin.settings.index', ['sections' => $sections]);
    }

    /* ------------------------------------------------------------------ órdenes y SLA (2.31) */

    public function orders(): View
    {
        return view('admin.settings.orders', [
            'settings' => \App\Models\OrderSetting::current(),
            'types' => \App\Models\WorkOrderType::orderBy('name')->get(),
            'schedule' => \App\Models\WorkSchedule::default(),
        ]);
    }

    public function updateOrders(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'unstarted_hours' => ['required', 'integer', 'min:1', 'max:72'],
            'reminder_minutes' => ['required', 'integer', 'min:1', 'max:120'],
            'business_hours_only' => ['nullable', 'boolean'],
            'survey_enabled' => ['nullable', 'boolean'], 'survey_close_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'nap_check_mode' => ['nullable', 'in:off,optional,required'], 'nap_check_fields' => ['nullable', 'array'],
            'nap_check_fields.*' => ['in:'.implode(',', array_keys(\App\Models\FtthNapCheck::FIELDS))],
            'types' => ['nullable', 'array'], 'types.*.requires_signature' => ['nullable', 'boolean'],
        ]);
        DB::transaction(function () use ($request, $audit, $data) {
            $s = \App\Models\OrderSetting::current();
            $new = ['unstarted_hours' => (int) $data['unstarted_hours'], 'reminder_minutes' => (int) $data['reminder_minutes'],
                'business_hours_only' => (bool) ($data['business_hours_only'] ?? false),
                'survey_enabled' => (bool) ($data['survey_enabled'] ?? false), 'survey_close_hours' => (int) ($data['survey_close_hours'] ?? $s->survey_close_hours),
                'nap_check_mode' => $data['nap_check_mode'] ?? $s->nap_check_mode,
                'nap_check_fields' => array_values(array_unique(array_merge(['ports'], $data['nap_check_fields'] ?? $s->napFields())))];
            $before = $s->only(array_keys($new));
            $s->forceFill($new)->save();
            $audit->record('orders.settings', $request->user(), $s, $before, $new);
            foreach (\App\Models\WorkOrderType::all() as $t) {
                $sig = (bool) ($data['types'][$t->id]['requires_signature'] ?? false);
                if ($t->requires_signature !== $sig) {
                    $t->forceFill(['requires_signature' => $sig])->save();
                    $audit->record('orders.type_signature', $request->user(), $t, ['requires_signature' => ! $sig], ['requires_signature' => $sig]);
                }
            }
        });

        return redirect()->route('admin.settings.orders')->with('status', 'Configuración de órdenes guardada.');
    }

    /* ------------------------------------------------------------------ empresa y contratos (2.52) */

    public function company(): View
    {
        $c = \App\Models\CompanySetting::current();
        $plans = implode("\n", array_map(fn ($p) => $p['name'].' | '.$p['down'].' | '.$p['up'].' | '.rtrim(rtrim(number_format($p['price'], 2, '.', ''), '0'), '.'), $c->planList()));

        return view('admin.settings.company', ['c' => $c, 'plans' => $plans]);
    }

    public function updateCompany(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'legal_name' => ['required', 'string', 'max:160'], 'brand' => ['nullable', 'string', 'max:120'], 'rnc' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:250'], 'city' => ['nullable', 'string', 'max:120'],
            'representative' => ['nullable', 'string', 'max:120'], 'representative_title' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:40'], 'whatsapp' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:160'],
            'support_hours' => ['nullable', 'string', 'max:160'], 'indotel' => ['nullable', 'string', 'max:160'],
            'install_meters' => ['required', 'integer', 'min:0', 'max:2000'], 'install_cost' => ['required', 'numeric', 'min:0', 'max:999999'],
            'reconnection_fee' => ['required', 'numeric', 'min:0', 'max:999999'], 'temp_suspension_fee' => ['required', 'numeric', 'min:0', 'max:999999'],
            'deposit' => ['required', 'numeric', 'min:0', 'max:999999'], 'suspend_after_days' => ['required', 'integer', 'min:1', 'max:60'],
            'terminate_after_months' => ['required', 'integer', 'min:1', 'max:24'], 'default_billing_day' => ['required', 'in:1,15'],
            'plans' => ['nullable', 'string', 'max:5000'], 'require_documents' => ['nullable', 'boolean'],
        ]);
        $plans = [];
        foreach (preg_split('/\R/u', (string) ($data['plans'] ?? '')) as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $price = str_replace([',', 'RD$', '$', ' '], '', $parts[3] ?? '');
            if (count($parts) < 4 || $parts[0] === '' || ! ctype_digit($parts[1]) || ! ctype_digit($parts[2]) || ! is_numeric($price)) {
                return back()->withInput()->withErrors(['plans' => 'Plan en la línea '.($n + 1).': escriba «Nombre | bajada | subida | precio», por ejemplo «Fibra Hogar 100 | 100 | 50 | 1800».']);
            }
            $plans[] = ['name' => mb_substr($parts[0], 0, 80), 'down' => (int) $parts[1], 'up' => (int) $parts[2], 'price' => round((float) $price, 2)];
        }
        $c = \App\Models\CompanySetting::current();
        $before = $c->toArray();
        $c->forceFill(array_merge(\Illuminate\Support\Arr::except($data, ['plans', 'require_documents']), [
            'default_billing_day' => (int) $data['default_billing_day'], 'plans' => $plans,
            'require_documents' => (bool) ($data['require_documents'] ?? false), 'updated_by' => $request->user()->id,
        ]))->save();
        $audit->record('settings.company', $request->user(), $c, \Illuminate\Support\Arr::only($before, ['legal_name', 'rnc', 'plans']), ['legal_name' => $c->legal_name, 'rnc' => $c->rnc, 'plans' => $plans]);

        return redirect()->route('admin.settings.company')->with('status', 'Datos de la empresa guardados.');
    }

    /* ------------------------------------------------------------------ apertura de turno */

    public function shift(): View
    {
        return view('admin.settings.shift', [
            'settings' => AttendanceSetting::current(),
            'employees' => Employee::where('status', 'active')->with('user:id,employee_id,name,username')->orderBy('first_name')->orderBy('last_name')->get(),
        ]);
    }

    public function updateShift(Request $request, AuditLogger $audit): RedirectResponse
    {
        Money::normalizeRequest($request, ['shift_petty_default', 'shift_general_default']);
        $data = $request->validate([
            'shift_require_all' => ['nullable', 'boolean'], 'shift_require_cash' => ['nullable', 'boolean'],
            'shift_petty_default' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'shift_general_default' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'employees' => ['nullable', 'array'],
            'employees.*.punches' => ['nullable', 'boolean'], 'employees.*.shift_visible' => ['nullable', 'boolean'],
        ]);
        DB::transaction(function () use ($request, $audit, $data) {
            $s = AttendanceSetting::current();
            $new = ['shift_require_all' => (bool) ($data['shift_require_all'] ?? false), 'shift_require_cash' => (bool) ($data['shift_require_cash'] ?? false),
                'shift_petty_default' => $data['shift_petty_default'] ?? null, 'shift_general_default' => $data['shift_general_default'] ?? null];
            $before = $s->only(array_keys($new));
            $s->forceFill($new + ['updated_by' => $request->user()->id])->save();
            $audit->record('shift.settings', $request->user(), $s, $before, $new);
            foreach (Employee::where('status', 'active')->get() as $e) {
                $row = $data['employees'][$e->id] ?? [];
                $flags = ['punches' => (bool) ($row['punches'] ?? false), 'shift_visible' => (bool) ($row['shift_visible'] ?? false)];
                if ($e->punches !== $flags['punches'] || $e->shift_visible !== $flags['shift_visible']) {
                    $old = ['punches' => $e->punches, 'shift_visible' => $e->shift_visible];
                    $e->forceFill($flags)->save();
                    $audit->record('shift.employee_settings', $request->user(), $e, $old, $flags);
                }
            }
        });

        return redirect()->route('admin.settings.shift')->with('status', 'Configuración de la apertura de turno guardada.');
    }
}
