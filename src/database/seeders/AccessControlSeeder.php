<?php

namespace Database\Seeders;

use App\Domain\Audit\AuditLogger;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Permisos y roles de puesto (determinista e idempotente).
 * Los roles replican los puestos del portal legado; cada fase agrega sus
 * permisos aquí y los asigna a los roles que corresponda.
 */
class AccessControlSeeder extends Seeder
{
    public const PERMISSIONS = [
        // slug => [módulo, nombre]
        'dashboard.view' => ['general', 'Entrar al portal y ver el panel'],
        'users.view' => ['acceso', 'Ver usuarios'],
        'users.manage' => ['acceso', 'Crear, editar, activar y desactivar usuarios'],
        'users.access' => ['acceso', 'Asignar roles y excepciones de permisos'],
        'users.reset_password' => ['acceso', 'Restablecer contraseñas'],
        'roles.view' => ['acceso', 'Ver roles y sus permisos'],
        'roles.manage' => ['acceso', 'Cambiar los permisos de los roles'],
        'audit.view' => ['auditoria', 'Ver auditoría y bitácora de accesos'],
        'integrations.manage' => ['integraciones', 'Configurar integraciones (SICF, DomISP)'],
        // Fase 2
        'employees.view' => ['personal', 'Ver empleados (ficha operativa)'],
        'employees.manage' => ['personal', 'Registrar y editar empleados, cambiar su estado'],
        'employees.view_personal' => ['personal', 'Ver y editar datos personales (cédula, teléfono, correo, dirección)'],
        // 2.29 · no va en ningún rol por omisión: los superusuarios lo tienen; a la gerencia se le asigna en Administración → Roles
        'payroll.payslips' => ['personal', 'Ver e imprimir los comprobantes de pago (volantes) de todos los empleados'],
        // Fase 3
        'orders.view' => ['ordenes', 'Ver todas las órdenes de trabajo'],
        'orders.manage' => ['ordenes', 'Asignar, posponer, cancelar y completar órdenes; sincronizar con DomISP'],
        'orders.close' => ['ordenes', 'Cerrar las órdenes completadas por los técnicos (después de la encuesta); se cierran en DomISP'],
        'orders.own' => ['ordenes', 'Ver y trabajar las órdenes asignadas a uno mismo (técnicos)'],
        // 2.4
        'locations.view' => ['ordenes', 'Ver la ubicación GPS de los técnicos (periódica y de cada paso)'],
        // 2.6 · Autoservicio (Mi cuenta es de todos; esto es lo de la oficina)
        'leave.approve' => ['personal', 'Aprobar o rechazar permisos y vacaciones del personal'],
        'leave.edit' => ['personal', 'Cambiar las fechas de permisos y vacaciones del personal'],
        'incidents.view' => ['incidentes', 'Ver y atender reportes de averías y generales'],
        'incidents.view_sensitive' => ['incidentes', 'Ver y atender accidentes y situaciones personales'],
        // 2.7 · Asistencia y desempeño
        'attendance.view' => ['asistencia', 'Ver la asistencia, tardanzas y marcajes del personal'],
        'attendance.manage' => ['asistencia', 'Configurar la asistencia, importar el reloj y registrar o anular marcajes'],
        // 2.15
        'attendance.register' => ['asistencia', 'Registrar la asistencia del personal (queda pendiente de aprobación)'],
        'attendance.self_nogps' => ['asistencia', 'Marcar su propia asistencia aunque el GPS no funcione (queda anotado)'],
        'attendance.approve' => ['asistencia', 'Aprobar o rechazar la asistencia registrada por la oficina'],
        'performance.view' => ['asistencia', 'Ver los KPI de desempeño de todo el personal'],
        // 2.9 · Flotilla
        'fleet.view' => ['flotilla', 'Ver vehículos, combustible, mantenimientos, documentos e inspecciones'],
        'fleet.manage' => ['flotilla', 'Administrar vehículos, asignaciones, planes, mantenimientos y documentos'],
        'fleet.approve' => ['flotilla', 'Aprobar o rechazar gastos de combustible y mantenimiento'],
        'fleet.approve_fuel' => ['flotilla', 'Aprobar o rechazar cargas de combustible (no mantenimiento)'],
        // 2.10 · Mapa FTTH
        'ftth.view' => ['ftth', 'Ver el mapa FTTH, las NAP con sus puertos y consultar factibilidad'],
        'ftth.manage' => ['ftth', 'Agregar, editar y quitar elementos de la red; conectar y liberar puertos de NAP'],
        'ftth.register' => ['ftth', 'Registrar en la red (app y web): elementos nuevos con GPS o en el mapa, fibras y fotos; sin editar ni borrar'],
        'ftth.import' => ['ftth', 'Importar KML/KMZ de Google Earth, administrar capas y ajustar el mapa'],
        'ftth.dashboard' => ['ftth', 'Dashboard FTTH: documentación de la red, esquema, inventario y reportes (web y app)'],
        // 2.45 · Selección de personal
        'recruitment.manage' => ['seleccion', 'Selección de personal: candidatos, enlaces de evaluación y resultados'],
        'employees.work_profile' => ['personal', 'Ver la selección (evaluación, entrevista) y el perfil de estilo de trabajo de los empleados, verificarlo y darle seguimiento'],
        'recruitment.bank' => ['seleccion', 'Selección de personal: editar el banco de preguntas y publicar versiones'],
        'training.manage' => ['personal', 'Inducción: cargar cursos, asignarlos y ver el avance de todos'],
        'training.evaluate' => ['personal', 'Inducción: llenar y cerrar la evaluación práctica en campo y ver el avance'],
        'face.manage' => ['personal', 'Acceso facial: registrar el rostro de un empleado (con su consentimiento firmado), desbloquearlo o quitarlo'],
        'positions.view' => ['personal', 'Ver los perfiles de puesto (el modelo de cada posición) y los empleados de cada puesto'],
        'positions.manage' => ['personal', 'Cargar y actualizar los perfiles de puesto, asignar el puesto a los empleados y a las pruebas de selección'],
        // 2.42 · KN Chat
        'chat.use' => ['chat', 'Usar KN Chat: conversaciones directas, de grupo y de sus órdenes'],
        'chat.manage' => ['chat', 'KN Chat: crear grupos y agregar o sacar participantes de las conversaciones'],
        'chat.view_all' => ['chat', 'KN Chat: ver todas las conversaciones (control central)'],
        'ftth.report' => ['ftth', 'Reporte FTTH del técnico: desde la factibilidad, documentar NAP existentes o nuevas para que el administrador actualice el mapa'],
        'ftth.reports' => ['ftth', 'Revisar los reportes FTTH de los técnicos: corregir, aprobar (incorporar al mapa) o rechazar'],
        'ftth.survey' => ['ftth', 'Mapeo de elementos FTTH en la app: grabar recorridos, marcar elementos y guardarlos en el servidor'],
        // 2.11 · Fases 8 a 10
        'library.manage' => ['biblioteca', 'Publicar documentos, nuevas versiones y ver quién los aceptó'],
        'site.manage' => ['sitio', 'Editar y publicar el sitio público'],
        'site.requests' => ['sitio', 'Atender las solicitudes que llegan desde el sitio público'],
        'migration.run' => ['migracion', 'Traer datos del portal anterior'],
        // 2.14
        'closing.manage' => ['caja', 'Hacer el cierre diario de caja (guardar y cerrar el turno)'],
        'closing.reports' => ['caja', 'Ver los reportes de cierres diarios'],
        'shift.open' => ['caja', 'Abrir el turno: halar los ponches del ponchador y pasar lista de asistencia'],
        'closing.approve' => ['caja', 'Revisar y aprobar el cierre diario (queda como «revisado por» y pasa al SICF)'],
    ];

    public const ROLES = [
        // slug => [nombre, descripción, permisos ('*' = todos)]
        'superusuario' => ['Superusuario', 'Control total. Reservado a la dirección.', ['*']],
        'gerente' => ['Gerente', 'Gerencia general y administración.', ['dashboard.view', 'users.view', 'users.manage', 'users.access', 'users.reset_password', 'roles.view', 'audit.view',
            'employees.view', 'employees.manage', 'employees.view_personal', 'orders.view', 'orders.manage', 'orders.own', 'locations.view',
            'leave.approve', 'leave.edit', 'incidents.view', 'incidents.view_sensitive', 'attendance.view', 'attendance.manage', 'attendance.approve', 'performance.view', 'fleet.view', 'fleet.manage', 'fleet.approve', 'ftth.view', 'ftth.manage', 'ftth.import', 'library.manage', 'site.manage', 'site.requests', 'closing.manage', 'closing.reports', 'closing.approve', 'shift.open', 'fleet.approve_fuel', 'ftth.register', 'ftth.dashboard', 'ftth.survey', 'ftth.report', 'chat.use', 'chat.view_all', 'recruitment.manage', 'recruitment.bank', 'employees.work_profile', 'positions.view', 'positions.manage', 'training.manage', 'training.evaluate', 'face.manage']],
        'encargado' => ['Encargado/a de oficina', 'Supervisión de oficina.', ['dashboard.view', 'orders.close', 'users.view', 'employees.view', 'orders.view', 'orders.manage', 'locations.view',
            'leave.approve', 'incidents.view', 'attendance.view', 'attendance.manage', 'attendance.approve', 'performance.view', 'fleet.view', 'fleet.manage', 'ftth.view', 'ftth.manage', 'library.manage', 'site.requests', 'closing.manage', 'closing.reports', 'closing.approve', 'shift.open', 'fleet.approve_fuel', 'ftth.register', 'ftth.survey', 'chat.use', 'chat.manage', 'employees.work_profile', 'positions.view', 'training.evaluate']],
        'secretaria' => ['Secretaría', 'Atención de oficina.', ['dashboard.view', 'orders.close', 'orders.view', 'orders.manage', 'locations.view', 'incidents.view', 'attendance.view', 'attendance.register', 'fleet.view', 'ftth.view', 'site.requests', 'closing.manage', 'shift.open', 'attendance.self_nogps', 'fleet.approve_fuel', 'chat.use']],
        'asistente' => ['Asistente administrativo/a', 'Apoyo administrativo.', ['dashboard.view', 'orders.view', 'incidents.view', 'ftth.view', 'site.requests', 'chat.use']],
        'tecnico' => ['Técnico', 'Personal técnico de campo.', ['dashboard.view', 'orders.own', 'ftth.register', 'ftth.view', 'ftth.survey', 'ftth.report', 'chat.use']],
        // 2.45 · Recursos humanos: selección de personal
        'recursos_humanos' => ['Recursos humanos', 'Selección de personal: candidatos, evaluaciones y banco de preguntas.', ['dashboard.view', 'recruitment.manage', 'recruitment.bank', 'employees.work_profile', 'employees.view', 'chat.use', 'positions.view', 'positions.manage', 'training.manage', 'training.evaluate', 'face.manage']],
        // 2.47 · Soporte Técnico (NOC): diagnóstico a distancia, incidentes y validación; no asigna técnicos ni cierra administrativamente
        'soporte' => ['Soporte Técnico (NOC)', 'Diagnóstico remoto, incidentes de red y validación de cierres desde la red.', ['dashboard.view', 'orders.view', 'incidents.view', 'ftth.view', 'ftth.dashboard', 'chat.use']],
        // 2.38 · usuario «admin» por defecto: revisa los reportes FTTH de los técnicos y mantiene el mapa
        'administrador' => ['Administrador', 'Administración de la red FTTH: revisa los reportes de los técnicos y actualiza el mapa y el Dashboard FTTH.',
            ['dashboard.view', 'ftth.view', 'ftth.manage', 'ftth.register', 'ftth.dashboard', 'ftth.reports', 'ftth.report', 'chat.use']],
    ];

    public function run(): void
    {
        $new = [];
        foreach (self::PERMISSIONS as $slug => [$module, $name]) {
            $permission = Permission::updateOrCreate(['slug' => $slug], ['module' => $module, 'name' => $name]);
            if ($permission->wasRecentlyCreated) {
                $new[] = $slug;
            }
        }
        $all = Permission::pluck('id', 'slug');

        foreach (self::ROLES as $slug => [$name, $description, $permissions]) {
            $role = Role::firstOrCreate(['slug' => $slug], ['name' => $name, 'description' => $description, 'is_system' => true]);
            $wanted = $permissions === ['*'] ? $all->keys()->all() : $permissions;
            if ($slug !== User::SUPERUSER_ROLE && ! $role->wasRecentlyCreated) {
                // Rol ya existente: sus permisos los administra la empresa desde la pantalla de roles.
                // Solo se le añaden los permisos NUEVOS de esta versión que le corresponden por defecto,
                // sin devolverle nada que la empresa le haya quitado.
                $wanted = array_values(array_intersect($wanted, $new));
            }
            $ids = $all->only($wanted)->values()->all();
            if ($ids) {
                $added = $role->permissions()->syncWithoutDetaching(array_fill_keys($ids, ['granted_at' => now()]))['attached'];
                if ($added && ! $role->wasRecentlyCreated) {
                    app(AuditLogger::class)->record('roles.permissions_added_by_update', null, $role, null,
                        ['permissions' => Permission::whereKey($added)->pluck('slug')->all()],
                        'Permisos nuevos de la versión '.config('portalkn.version'));
                }
            }
        }
    }
}
