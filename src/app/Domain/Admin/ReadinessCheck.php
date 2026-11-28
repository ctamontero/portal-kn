<?php

namespace App\Domain\Admin;

use App\Models\DomispSyncRun;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\Holiday;
use App\Models\IntegrationSetting;
use App\Models\LegacyImportRun;
use App\Models\LibraryDocument;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * 2.15 · Lista para salir a producción: revisa la configuración y los datos que faltan, sin cambiar nada.
 * Cada punto: ok | warn (conviene arreglar) | bad (bloquea algo importante), con qué hacer.
 */
class ReadinessCheck
{
    /** @return list<array{area: string, label: string, level: string, detail: string}> */
    public function run(): array
    {
        $c = [];
        $add = function (string $area, string $label, string $level, string $detail) use (&$c) {
            $c[] = compact('area', 'label', 'level', 'detail');
        };

        // Servidor
        $add('Servidor', 'Modo producción', app()->environment('production') ? 'ok' : 'warn',
            'APP_ENV='.app()->environment().(app()->environment('production') ? '' : ' → poner APP_ENV=production en el .env.'));
        $add('Servidor', 'Errores ocultos al usuario', config('app.debug') ? 'bad' : 'ok',
            config('app.debug') ? 'APP_DEBUG=true muestra detalles internos → poner APP_DEBUG=false.' : 'APP_DEBUG=false.');
        $add('Servidor', 'Dirección del portal', str_starts_with((string) config('app.url'), 'https://') ? 'ok' : 'warn',
            'APP_URL='.config('app.url').(str_starts_with((string) config('app.url'), 'https://') ? '' : ' (para la app y los enlaces conviene la dirección https de Tailscale).'));
        $run = DomispSyncRun::latest('id')->first();
        $add('Servidor', 'Tareas programadas (cron)', $run && $run->created_at?->gt(now()->subHours(2)) ? 'ok' : 'warn',
            $run ? 'Última sincronización con DomISP: '.$run->created_at?->format('d/m/Y H:i').'.' : 'No hay sincronizaciones: revise el cron de «schedule:run».');

        // Integraciones
        $add('Integraciones', 'SICF-RD', config('portalkn.sicf.base_url') && strlen((string) config('portalkn.sicf.outbound_secret')) >= 32 ? 'ok' : 'bad',
            config('portalkn.sicf.base_url') ? 'Configurado ('.config('portalkn.sicf.base_url').'). Pruebe con: php artisan portalkn:sicf-test' : 'Falta SICF_API_URL / SICF_API_SECRET: sin esto no hay volantes ni lectura de recibos.');
        $add('Integraciones', 'Clientes que llaman al portal (SICF)', count((array) config('portalkn.integration_clients')) ? 'ok' : 'warn',
            count((array) config('portalkn.integration_clients')) ? 'Hay clave para el SICF (gastos, cierres, permisos).' : 'Sin clave de entrada: el SICF no puede traer gastos ni cierres.');
        $domisp = IntegrationSetting::for('domisp');
        $add('Integraciones', 'DomISP', $domisp->is_enabled ? ($run && ! $run->errors ? 'ok' : 'warn') : 'bad',
            $domisp->is_enabled ? ($run && $run->errors ? 'La última sincronización tuvo errores: '.mb_substr((string) $run->message, 0, 150) : 'Activo.') : 'Desactivado: no entran órdenes nuevas.');
        $add('Integraciones', 'Avisos push (Firebase)', config('portalkn.push.credentials') && is_readable((string) config('portalkn.push.credentials')) ? 'ok' : 'warn',
            config('portalkn.push.credentials') ? (is_readable((string) config('portalkn.push.credentials')) ? 'Archivo de credenciales presente.' : 'FIREBASE_CREDENTIALS apunta a un archivo que no se puede leer.') : 'Sin Firebase: la app no recibe avisos (todo lo demás funciona).');
        $wa = IntegrationSetting::for('whatsapp');
        $add('Integraciones', 'WhatsApp por API (opcional)', $wa->is_enabled ? 'ok' : 'ok', $wa->is_enabled ? 'Activo.' : 'Modo enlace (wa.me). Activar es opcional.');
        $min = (string) config('portalkn.mobile.min_app_version');
        $add('Integraciones', 'Versión mínima de la app', version_compare($min, '1.4.0', '>=') ? 'ok' : 'warn',
            "PORTALKN_MIN_APP_VERSION={$min}. Cuando todos los teléfonos tengan la última APK, súbala para obligar a actualizar.");

        // Datos
        $active = Employee::where('status', 'active');
        $noDoc = (clone $active)->whereNull('document_number')->count();
        $add('Datos', 'Cédulas de empleados', $noDoc ? 'warn' : 'ok', $noDoc ? "{$noDoc} empleado(s) activo(s) sin cédula: no se enlazan con el SICF ni ven volantes." : 'Todas cargadas.');
        $noHire = (clone $active)->whereNull('hire_date')->count();
        $add('Datos', 'Fechas de ingreso', $noHire ? 'warn' : 'ok', $noHire ? "{$noHire} sin fecha de ingreso: no pueden pedir vacaciones." : 'Todas cargadas.');
        $noSicf = (clone $active)->whereNotNull('document_number')->whereNull('sicf_employee_id')->count();
        $add('Datos', 'Enlace con la nómina del SICF', $noSicf ? 'warn' : 'ok', $noSicf ? "{$noSicf} con cédula pero sin enlazar: Personal → Empleados → «Enlazar con el SICF»." : 'Todos enlazados.');
        $noUser = (clone $active)->whereDoesntHave('user')->count();
        $add('Datos', 'Usuarios del portal', $noUser ? 'warn' : 'ok', $noUser ? "{$noUser} empleado(s) activo(s) sin usuario: no pueden usar la app." : 'Todos tienen usuario.');
        $techNoEmp = User::whereNull('deleted_at')->where('is_active', true)->whereNull('employee_id')->get()->filter(fn ($u) => ! $u->isSuperuser() && $u->hasPermission('orders.own'))->count();
        $add('Datos', 'Técnicos sin ficha', $techNoEmp ? 'warn' : 'ok', $techNoEmp ? "{$techNoEmp} usuario(s) de campo sin ficha enlazada: no pueden entrar a la app." : 'Correcto.');
        $holidays = Holiday::whereYear('date', now()->addYear()->year)->count();
        $add('Datos', 'Feriados del próximo año', $holidays >= 10 ? 'ok' : 'warn', "{$holidays} cargados para ".now()->addYear()->year.' (Asistencia → Configuración).');
        if (Schema::hasTable('ftth_elements')) {
            $naps = FtthElement::where('type', 'nap')->where(fn ($q) => $q->whereNull('total_ports')->orWhere('total_ports', 0))->count();
            $add('Datos', 'Puertos de las NAP', $naps ? 'warn' : 'ok', $naps ? "{$naps} NAP sin puertos: Mapa FTTH → Importar y ajustes → «Asignar»." : 'Todas tienen puertos.');
        }
        $missing = LibraryDocument::where('status', 'missing_file')->count();
        $add('Datos', 'Biblioteca', $missing ? 'warn' : 'ok', $missing ? "{$missing} documento(s) sin el PDF (estaban en HostGator): súbalos." : 'Completa.');
        $legacy = LegacyImportRun::where('dry_run', false)->latest('id')->first();
        $add('Datos', 'Copia del portal anterior', $legacy && $legacy->created_at?->gt(now()->subDays(7)) ? 'ok' : 'warn',
            $legacy ? 'Última importación: '.$legacy->created_at?->format('d/m/Y').'. Antes del 1/12, traiga una copia reciente si hubo cambios.' : 'Nunca se importó.');
        $site = SiteSetting::current();
        $add('Datos', 'Sitio público (opcional)', 'ok', $site->enabled ? 'Publicado en /portal/sitio (red interna).' : 'Sin publicar.');

        return $c;
    }
}
