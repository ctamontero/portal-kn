# Cambios · Portal KN 2.0.0-fase1 (21/11/2026)

## Nuevo
- Base Laravel 13 en /var/www/portal-kn, servida en /portal junto al SICF-RD.
- Tablas: extensión de `users`, `permissions`, `roles`, `permission_role`, `role_user`,
  `user_permission_overrides`, `audit_logs` (solo inserción, con triggers), `access_logs`, `integration_requests`.
- Servicio `AccessControlService` con reglas anti-escalada y de protección del superusuario.
- Pantallas: inicio, usuarios, roles y permisos, auditoría, accesos, cambio de contraseña.
- Órdenes: `portalkn:make-user`, `portalkn:assign-role`, `portalkn:import-legacy-users`, `portalkn:integration-secret`.
- API firmada `GET /portal/api/v1/ping` (ventana de 5 min y nonce de un solo uso).
- 39 pruebas automáticas (acceso, contraseñas legadas, permisos, delegación, auditoría, API firmada, importación).
- Instalador con diagnóstico, reversión automática de Nginx y verificación del SICF; respaldo diario.

## Del portal anterior
- Se importan usuarios, estado, contraseñas y roles de puesto.
- No se copian los roles individuales «ACCESO …»: el instalador los lista para darlos como excepciones
  cuando existan los módulos correspondientes.
- Usuarios bloqueados o deshabilitados entran como inactivos.

## Corrección 21/11/2026 (paquete 2)
- Prueba de la API firmada: enviaba un cuerpo "[]" en un GET y su firma no coincidía (el portal estaba bien; la prueba no).
- `--install` ahora reanuda una instalación que se detuvo antes de publicarse, sin borrar la base ni el .env.

## 2.0.1 (21/11/2026)
- Identidad de Soluciones Liven: logo completo en el acceso, marca en el menú, favicon e ícono para el teléfono.
- El menú lateral muestra la marca en una sola línea; acento rojo del logo en la opción activa.
- El instalador ya no duplica en pantalla la tabla de usuarios importados.

# 2.1.0 · Fase 2 (21/11/2026)
- Tabla `employees` (ficha operativa) y `users.employee_id`. Sin salario, banco ni TSS: son del SICF-RD.
- Servicio `EmployeeService`: alta, edición con auditoría de solo los campos cambiados, estados laborales
  (desactiva el usuario al inactivar/desvincular), enlace de usuario y enlace con el SICF.
- Pantallas: Empleados (lista, alta, ficha) y Mi ficha. Indicadores de personal en el inicio.
- Permisos `employees.view`, `employees.manage`, `employees.view_personal`; el instalador agrega a los roles
  existentes solo los permisos nuevos (auditado como `roles.permissions_added_by_update`).
- `portalkn:import-legacy-employees`: fichas del portal anterior, enlazadas con sus usuarios. Idempotente.
- API firmada: `GET /employees`, `GET /employees/by-document/{cedula}`, `PUT /employees/{id}/sicf-link`.
  La firma ahora incluye la consulta de la URL. Errores siempre en JSON.
- `portalkn:api-selftest`: prueba de punta a punta de la API a través de Nginx (la corre el instalador).
- Los nombres importados respetan las partículas: «Pérez de los Santos».
- 57 pruebas automáticas.

## 2.1.1 (21/11/2026)
- Instalador: antes de las pruebas borra las cachés de rutas, configuración y vistas de la versión anterior
  (en 2.1.0 las pruebas usaban las rutas viejas y fallaban 17).

# 2.2.0 · Fase 3 (21/11/2026)
- Tablas `work_order_types`, `work_orders`, `work_order_events` (solo inserción), `work_order_evidence`,
  `domisp_sync_runs`, `integration_settings` (clave cifrada con APP_KEY) y `employees.domisp_staff_id`.
- `DomispClient` (mismo protocolo que el portal anterior: `?resource=`, cabecera `X-API-Key`, solo HTTPS).
- `DomispSync`: importación cada 5 min (cron de Laravel, sin solaparse), actualización de datos del cliente,
  completado automático de tickets cerrados en DomISP y reintento de cierres pendientes.
- `WorkOrderService`: asignar, avanzar, posponer, reactivar, cancelar, completar, notas, evidencias, cierre remoto.
- Pantallas: tablero de órdenes, mis órdenes, detalle con historia y evidencias, configuración de DomISP.
- Permisos `orders.view`, `orders.manage`, `orders.own`; el middleware de permisos acepta «a|b».
- Respaldo diario también de las evidencias.
- 76 pruebas automáticas (DomISP simulado; no se conecta al DomISP real durante las pruebas).

## 2.2.1 (22/11/2026)
- El Gerente recibe `orders.own`: sin él no podía asignar ni retirar el rol Técnico (regla anti-escalada),
  lo que hizo fallar 2 pruebas en 2.2.0. Migración correctiva para servidores que ya instalaron 2.2.0.

## 2.3.0 (22/11/2026) · Secuencia de campo del técnico
- Un paso a la vez y sin saltos: En camino → En trabajo → Evidencias → Qué se hizo → Completar
  (columnas `evidence_confirmed_at`, `resolution_saved_at`, `step_at`, `status_before_postpone`).
- Posponer conserva el paso; el técnico puede reanudar su propia orden.
- Aviso emergente (y vibración) si pasan 5 minutos sin marcar el siguiente paso (`PORTALKN_STEP_REMINDER_MINUTES`).
- Evidencias solo fotos desde la cámara, varias por envío (máx. 12), reducidas en el teléfono a 1600 px.
- El técnico no ve deuda, saldo ni precios (se filtran de la respuesta de DomISP) y no puede escribir notas.
- «Cómo llegar» y «Ver en Google Maps» con coordenadas o, si no hay, la dirección.
- La oficina conserva su panel: asignar, completar en nombre del técnico, posponer, reanudar, cancelar, notas.
- 79 pruebas automáticas.

## 2.4.0 (22/11/2026) · Información por etapas y ubicación del técnico
- El técnico ve nombre, NIC y trabajo al asignarse; dirección, teléfono, mapas y datos técnicos desde «En camino».
- GPS en cada paso (historia de la orden y tabla `employee_locations`), visible solo con `locations.view`
  (Gerente, Encargado/a, Secretaría, Superusuario).
- Ubicación periódica cada 5 min, lun–sáb 8:00–20:00, con el portal abierto; aviso visible al técnico; 90 días de historial.
- Acceso https por Tailscale: el portal marca la petición como segura (`*.ts.net`) para enlaces y GPS; proxy local de confianza.
- 85 pruebas automáticas.

## 2.4.1 (22/11/2026)
- Pestaña «En ejecución» en Órdenes de trabajo: asignadas a un técnico y en marcha (asignada, en camino, en trabajo),
  vencidas o no; sin pendientes, pospuestas, completadas ni canceladas. Las pestañas muestran su cantidad.
- Se quita el aviso al técnico sobre el registro de ubicación (decisión de la empresa, 22/11/2026).
- 86 pruebas automáticas.

# 2.5.0 · Fase 4A (22/11/2026) — servidor de la app Android
- Tabla `device_tokens` (solo huella SHA-256 del token), middleware `device` y API `/api/mobile/v1` para la app de técnicos.
- Mismas reglas de campo que la web; GPS en cada paso; lote de ubicaciones con hora del teléfono (≤ 48 h, horario, sin duplicados).
- Avisos por Firebase Cloud Messaging (HTTP v1, cuenta de servicio) al asignar una orden; opcional.
- Administración → Teléfonos: ver y revocar; desactivar o restablecer contraseña desconecta los teléfonos.
- Corrección: la bitácora de Accesos mostraba la IP vacía.
- 92 pruebas automáticas.

# 2.6.0 · Fase 4B (22/11/2026) — Mi cuenta
- Tablas `leave_requests`, `incident_reports`, `incident_files` (SHA-256, no se borran) e `incident_events` (solo inserción).
- Permisos y vacaciones: solicitud, saldo por antigüedad (14/18 días), un nivel de aprobación (`leave.approve`), nadie decide la propia,
  auditoría y aviso al empleado. API firmada `GET /api/v1/leave-requests` para la nómina del SICF.
- Incidentes con fotos, videos (100 MB) y documentos; visibilidad por tipo (`incidents.view`, `incidents.view_sensitive`);
  accidentes avisan de inmediato a gerencia; estados y comentarios con aviso al que reportó.
- Volantes de pago en vivo desde el SICF (contrato v2, parte B, pendiente en el SICF).
- App: `/api/mobile/v1/profile`, `/password`, `/payslips`, `/leave`, `/incidents`. Avisos en el canal «avisos».
- Instalador: pool y Nginx de /portal con subidas de 100 MB al actualizar (con vuelta atrás); respaldo de incidentes.
- 102 pruebas automáticas.

## 2.6.1 (22/11/2026)
- Mi ficha (web y app 1.1.1): sección «Métricas y Bonificaciones» con el aviso de desarrollo futuro (`portalkn.metrics`).
- `portalkn:sicf-test`: prueba la conexión firmada con la API de volantes del SICF y explica la causa si falla.

## 2.6.2 (22/11/2026)
- Corrección: los límites de peticiones de Mi cuenta (contraseña, solicitudes, reportes, comentarios) compartían el contador
  general de la app; tras unas 10 peticiones en un minuto, «Cambiar contraseña» respondía 429. Ahora cada uno tiene su contador.

# 2.7.0 · Fase 5 (22/11/2026) — Asistencia y desempeño
- Tablas `attendance_settings`, `work_schedules`, `holidays`, `attendance_marks` (no se borran; se anulan con motivo),
  `attendance_imports`; fichas con `work_schedule_id` y `attendance_code`.
- Marcaje solo en la oficina: app (GPS real, sin ubicación simulada, precisión y radio), portal (red de la oficina o GPS),
  reloj biométrico (attlog ZKTeco o CSV) y manual con motivo. Hora del servidor.
- Cálculo diario (presente, tarde, ausente, sin salida, permiso, feriado, libre), resumen mensual con % de asistencia y
  puntualidad, CSV. Solo registro y reportes.
- KPI de desempeño (SLA, respuesta, resolución, asistencia, puntualidad); el técnico ve sus porcentajes en Mi ficha.
- Permisos `attendance.view`, `attendance.manage`, `performance.view`. API móvil `/attendance`. App 1.2.0.
- 109 pruebas automáticas.

## 2.7.1 (22/11/2026)
- Prueba de KPI: sembraba órdenes sin los tipos de orden. Solo cambia la prueba.

## 2.7.2 (22/11/2026)
- Prueba de KPI: el JSON entrega 50 (no 50.0); la prueba compara el valor numérico. Solo cambia la prueba.

# 2.8.0 (22/11/2026) — Ajustes
- Vacaciones: solo fecha inicial; días automáticos por antigüedad con horario y feriados; `leave.edit` (Gerente) cambia fechas.
- Órdenes cerradas: bloqueadas para el técnico y ocultas desde la medianoche (web y app); evidencias bloqueadas.
- App/API: superusuario ve y gestiona todas las órdenes (`/orders?scope=`, `/technicians`, `/orders/{id}/manage`); `me.superuser`.
- Teléfono del cliente con enlaces de llamada y WhatsApp (web y API).
- Usuario: se ignoran los espacios al iniciar sesión (web y app).
- 112 pruebas automáticas.

## 2.8.1 (22/11/2026)
- Mis permisos y vacaciones: corrige un error de la plantilla (un @if pegado a una palabra no se procesaba).

# 2.9.0 · Fase 6 (22/11/2026) — Flotilla
- Tablas `vehicles`, `vehicle_assignments`, `fuel_loads`, `maintenance_plans`, `maintenance_records`, `fleet_documents`, `vehicle_inspections`.
- Vehículos con chofer e historial; combustible con recibo y km/galón; mantenimiento programado por km/días; reparaciones;
  documentos con vencimiento; inspección diaria con fallas y fotos; avisos.
- Gastos por aprobar (`fleet.approve`), nadie aprueba lo suyo; API firmada para el SICF (`/fleet-expenses`).
- Mi cuenta → Mi vehículo (web) y API móvil `/vehicle` para la APK final. Respaldo de archivos de flotilla y asistencia.
- 117 pruebas automáticas.

# 2.10.0 · Fase 7 (22/11/2026) — Mapa FTTH
- Tablas `ftth_settings`, `ftth_layers`, `ftth_elements`, `ftth_ports`, `ftth_imports`.
- Mapa (Leaflet servido por el propio portal; calles y satélite) con capas, tipos, NAP coloreadas por puertos libres,
  herramientas para agregar puntos, dibujar rutas y zonas.
- Elementos: OLT, NAP, mufas, splitters, postes, rutas de fibra y zonas de cobertura; puertos de cada NAP con el cliente
  (NIC) y su historial; mover un cliente de NAP libera su puerto anterior.
- Factibilidad por punto, coordenadas o NIC (en servicio, zona de cobertura, red cercana, sin red).
- Importación de Google Earth (KML/KMZ) con vista previa por carpeta; reimportar no duplica y actualiza NAP movidas.
- Órdenes: tarjeta «Red FTTH» con NAP cercanas; el técnico registra NAP y puerto con la orden en trabajo (sin usar los de reserva).
- Permisos `ftth.view`, `ftth.manage`, `ftth.import`. API móvil `/orders/{id}/ftth` y `/ftth/feasibility`; `me.ftth`.
- 123 pruebas automáticas.

# 2.11.0 · Fases 8, 9 y 10 + correcciones (23/11/2026)
- Mapa FTTH: fondo de calles y satélite de Esri (OpenStreetMap bloqueaba los mosaicos); OSM queda como opción.
- Teléfono del cliente: al marcar «En camino» se completa desde el ticket o DomISP (servicio o ficha del cliente).
- Volantes: enlace con el SICF por cédula (con o sin guiones), automático diario, al abrir los volantes y con botón «Enlazar con el SICF».
- Fase 8 · Biblioteca: documentos con versiones, dirigidos a todos o a roles, constancia «Leí y acepto» (portal y app) y reporte.
- Fase 8 · WhatsApp: «Abrir WhatsApp» con plantillas desde órdenes y solicitudes; Cloud API de Meta opcional; aviso automático «Técnico en camino»; bitácora.
- Fase 9 · Migración: mapa FTTH (241 elementos + 5 zonas), vehículos con asignación y combustible, y lista de documentos del portal anterior; pantalla Administración → Migración; el instalador lo trae una sola vez.
- Fase 10 · Sitio público (/portal/sitio): planes, consulta de cobertura sin mostrar la red, formulario de solicitudes y WhatsApp; bandeja «Solicitudes del sitio».
- Mapa FTTH: asignar puertos de una vez a las NAP que no los tienen.
- Permisos nuevos: library.manage, site.manage, site.requests, migration.run.
- 139 pruebas automáticas.

# 2.11.1 (23/11/2026)
- WhatsApp: la configuración de la API se lee en cada envío (corrige la prueba «office opens whatsapp or sends by api»).

# 2.11.2 (24/11/2026) · Menú lateral como el SICF-RD
- Secciones plegables (Operación, Personal, Administración, Mi cuenta) con línea fina, títulos en negrita y flecha.
- Todas contraídas salvo la de la página actual; el logo/nombre abre o cierra todas; se recuerda solo lo que el usuario abre o cierra.
- El menú conserva su desplazamiento al cambiar de página; una sección cerrada muestra la suma de sus pendientes.
- En el teléfono el menú sigue vertical y plegable. Flotilla e Incidentes pasan a la sección Operación.
- 142 pruebas automáticas.

# 2.12.0 (24/11/2026) · Comprobantes de combustible leídos con IA
- API móvil `POST /vehicle/fuel/read` (10 por minuto): pasa la foto al SICF (`/api/portal/v1/fuel-receipts/read`, cuerpo JSON firmado) y devuelve su respuesta; no guarda la foto. Errores 422/503 con su mensaje; firma rechazada → 503 «complete los datos a mano».
- Carga de combustible con datos del comprobante (todos opcionales): precio por galón, ITBIS, combustible, RNC, NCF/e-NCF, fecha, código de seguridad, forma de pago y confianza de la IA.
- Web: botón «Leer comprobante con IA» en Mi vehículo y en la ficha del vehículo; la oficina corrige los datos antes de aprobar y ve el aviso «sin NCF/RNC: no da crédito fiscal».
- Los gastos de combustible que lee el SICF traen ncf, supplier_rnc, receipt_date, itbis, price_per_gallon y fuel_type.
- 146 pruebas automáticas.

# 2.13.0 · Control de gastos y acceso a la app (25/11/2026)
- Corrección (2.13.1): la aprobación fallaba por una variable no pasada a la transacción.
- **Eliminar gastos erróneos** (cargas de combustible y facturas de mantenimiento): solo superusuario, con motivo obligatorio
  (mín. 10 caracteres). No se borra de la base: queda eliminado con quién, cuándo y por qué, y la auditoría
  (`fleet.expense_deleted`) guarda una copia completa del registro. Pestaña «Eliminados» en Flotilla → Gastos
  (solo superusuario), con el recibo/factura aún visible.
- Si el gasto ya está contabilizado en el SICF, se exige confirmar «Ya lo anulé en el SICF». El SICF deja de ver
  el gasto eliminado por la API.
- Si el gasto eliminado fijó el kilometraje del vehículo, este vuelve al mayor de los registros vigentes (auditado).
- **Autoaprobación reservada**: un solo superusuario puede aprobar gastos que él mismo registró (`users.can_self_approve`).
  Solo se da desde la consola: `portalkn:self-approve <usuario>` (exclusivo; `--off` lo quita). El instalador se lo da
  a `imontero` si nadie lo tiene. La aprobación propia queda marcada `self_approved` en la auditoría.
- **App**: entra cualquier usuario activo con ficha de empleado enlazada (autoservicio: vacaciones, volantes,
  biblioteca, vehículo). Órdenes y rastreo de ubicación siguen siendo solo del técnico de campo (`orders.own`);
  el perfil trae `field`. Mensaje claro si falta enlazar la ficha.
- Pruebas: ExpenseControlTest (4). Total 150.

# 2.14.0 · Cierre diario, cuentas de usuario e historial para el SICF (25/11/2026)
- Corrección (2.14.1): la prueba del archivo de quincenas esperaba otro orden de filas (el archivo sale ordenado por cédula).
- Corrección (2.14.2): la misma prueba usaba la cédula como clave y PHP la convertía en número.
- **Cierre diario de caja** (Operación → Cierre diario): efectivo, transferencias, gastos de oficina y de caja chica, novedades y
  órdenes del día. Guardar borrador o «Terminar y cerrar turno»; los totales se calculan en el servidor. Solo un superusuario
  reabre (con motivo); cada cierre sube la versión. Bitácora por día y auditoría. Permisos `closing.manage` (secretaría,
  encargado/a, gerencia) y `closing.reports` (encargado/a, gerencia).
- **Reportes de cierres** por mes o rango, imprimibles.
- **API para el SICF**: `GET /api/v1/daily-closings` (turnos cerrados) y `PUT /api/v1/daily-closings/{fecha}/sicf`. El SICF los
  guarda para control y conciliación, sin asiento (PR sicf-rd #40). Un turno reabierto y vuelto a cerrar se vuelve a ofrecer.
- **Cierres del portal anterior** (Migración → «Cierres diarios de caja»): se traen para consulta y reportes; no se ofrecen al
  SICF (allá van por archivo). El instalador los trae una vez.
- **Archivos para el SICF** (Migración): quincenas pagadas del portal anterior y cierres de caja, con las columnas exactas de las
  pantallas de importación del SICF.
- **Cuentas de usuario (superusuario)**: cambiar nombre de usuario, nombres, correo, ficha enlazada y «debe cambiar contraseña»;
  poner una contraseña concreta; **eliminar** (sin historial se borra; con historial queda eliminado: sin acceso, sin roles,
  nombre de usuario libre y su historial intacto). Lista «Ver eliminados».
- Pruebas: DailyClosingTest (2), UserAccountAdminTest (2), LegacyHistoryExportTest (2). Total 156.

# 2.15.0 · Recorrido del técnico, vacaciones por año trabajado y asistencia con aprobación (25/11/2026)
- Corrección (2.15.1): el marcaje por aprobar no se podía aprobar (la protección de marcajes solo dejaba anular); y la prueba de vacaciones no tomaba la fecha de ingreso indicada.
- **Recorrido del técnico** (Personal → empleado → «Ver recorrido»): mapa con la ruta del día o de hasta 7 días, paradas con
  hora de llegada, salida y duración (filtro «parada de al menos N min»), órdenes de cada parada, línea de tiempo y
  reproducción por tiempo (×60 a ×3600). **Exportar visita guiada (KML)**: un solo archivo para Google Earth con la ruta por
  hora, las paradas y la visita guiada que vuela parada por parada. **Descargar video**: video corto (≈16 s, MP4 o WebM según el
  navegador) de la trayectoria sobre el mapa, grabado en el navegador. Solo la oficina (`locations.view`); queda en la auditoría.
- **Vacaciones por año trabajado**: se ganan al cumplir cada año (14 días; 18 desde 5 años) y se disfrutan durante el año
  siguiente. El saldo y la solicitud muestran el año trabajado al que corresponden (`earned_from`/`earned_to`, también en la
  API para el SICF). Solicitudes existentes actualizadas. PR sicf-rd #41 hace lo mismo en la ficha del SICF.
- **Feriados oficiales** cargados: 25/12/2026 y el calendario 2027 del Ministerio de Trabajo (Reyes el 4/1 y Duarte el 25/1).
- **Asistencia registrada por la secretaría** (Asistencia → Registrar): entrada y salida de varios empleados para un día, o un
  marcaje en la ficha. Queda **por aprobar** y no cuenta hasta que la aprueben la gerencia, el/la encargado/a o un superusuario
  (Asistencia → Por aprobar; aprobar todo o uno por uno; el rechazo pide nota). Nadie aprueba lo que registró ni su propia
  asistencia. Permisos `attendance.register` (secretaría) y `attendance.approve` (gerencia, encargado/a).
- **Lista para producción** (Administración, superusuario) y `php artisan portalkn:preflight`: revisa configuración,
  integraciones y datos faltantes sin cambiar nada.
- App 1.6.0: los usuarios de oficina entran a Mi cuenta y Asistencia, sin órdenes ni rastreo.
- Pruebas: RouteHistoryTest, VacationAndAttendanceApprovalTest (2), ProductionReadinessTest. Total 160.

# 2.16.0 · Factibilidad por dirección o código Plus, datos técnicos FTTH, expediente INDOTEL y cartas de vacaciones (26/11/2026)
- Ajuste (2.16.1): cartas con párrafos separados (reintegro, observación y cierre) y la despedida aparte del texto y de la firma; la solicitud indica solo la fecha de inicio; si se aprueba la misma fecha de inicio la carta es de aprobación aunque el último día cambie por feriados.
- **Factibilidad**: el cuadro de búsqueda del Mapa FTTH acepta coordenadas decimales o en grados-minutos-segundos, enlaces de
  Google Maps, códigos Plus completos o cortos (con localidad o cerca del mapa), direcciones (buscador de Esri y, si no,
  OpenStreetMap, desde el navegador), NIC o código/nombre de un elemento (NAP-012). Un clic en el mapa también consulta.
- **Elementos del mapa**: nuevo tipo «Caja de distribución»; datos técnicos en cada elemento (nivel de la red: alimentación,
  distribución o acceso; «se alimenta de»; marca, modelo y ficha técnica; tipo de cable, hilos y reserva; empalmes;
  montaje; fecha de instalación). Rutas y zonas se dibujan y corrigen en el mapa del formulario (agregar, arrastrar,
  quitar puntos) y muestran la fibra del tramo: largo medido + reserva, y km de fibra (× hilos).
- **Expediente técnico INDOTEL** (Mapa FTTH → Expediente INDOTEL): datos del expediente y un ZIP con la memoria en PDF
  ordenada según la «Información técnica» de las guías de la Dirección de Autorizaciones (zona de servicio ONE, descripción
  general, tipo de servicio, cabecera y nodos con coordenadas, equipos con marca/modelo/ficha, planta externa por niveles,
  diagrama unifilar, plano general, responsable técnico), el despliegue en KML, inventario y tramos en CSV y un LEAME con
  lo que falta adjuntar.
- **Cartas de vacaciones en PDF**: solicitud del empleado dirigida a la Gerencia, y respuesta firmada por la Gerencia de
  Recursos Humanos — aprobación, aprobación de vacaciones diferidas (si se aprobó en otras fechas) o denegación. En Mi
  cuenta → Permisos y en Personal → Solicitudes. Se guardan las fechas pedidas originalmente.
- Generador PDF propio (sin dependencias nuevas). Datos de la empresa por .env: PORTALKN_COMPANY_RNC, _CITY, _ADDRESS, _PHONE.
- Pruebas: FtthDossierAndLettersTest (2). Total 162.

# Cambios · Portal KN 2.17.0-volantes (26/11/2026)

## Nuevo
- Mi cuenta → Mis permisos: la respuesta más reciente de la gerencia a sus vacaciones (120 días) se muestra arriba, con el texto de la carta y el botón «Abrir carta en PDF». Durante 7 días sale además un aviso en todas las pantallas con enlace a la carta.
- Mi cuenta → Volantes: sección «Volantes del portal anterior» con las quincenas aprobadas o pagadas en el portal viejo (copia de solo lectura), cada una en PDF. Solo los propios, por cédula.
- Migración → Archivos para el SICF: ahora exporta quincenas **aprobadas o pagadas** (antes solo «pagadas», por eso salía vacío); una sola corrida por período; avisa las corridas en otros estados; tabla con cuántas corridas hay por estado.

## 2.17.1
- Corrige consultas a la copia del portal anterior (la conexión usa prefijo de tablas): ordenamiento hecho en PHP y columnas envueltas.

## 2.17.2-produccion (26/11/2026)
- Fecha de producción adelantada a hoy, 26/11/2026 (textos y PENDIENTES.md). Incluye la corrección de la 2.17.1.

# Cambios · Portal KN 2.18.0-cierre (26/11/2026)
- Cierre diario: «Imprimir reporte» (hoja con logo, totales, combustible, novedades y firmas), «Enviar por correo» (a uno o varios correos;
  destino por defecto `PORTALKN_CLOSING_EMAIL_TO`) y «Enviar por WhatsApp» (resumen en texto; número por defecto `PORTALKN_CLOSING_WHATSAPP_TO`).
- Quien cerró el turno puede reabrirlo el mismo día hasta las 7:00 p. m. (con motivo); después, solo un superusuario.
- Combustible de la flotilla del día (todos los vehículos: KAMSYS-F11, KAMSYS-F12 y los que se agreguen), menos rechazados y eliminados, se suma
  solo a los gastos del cierre, con su detalle. Queda fijo al cerrar.
- Novedades y observaciones: arriba los incidentes reportados por los técnicos (sin situaciones personales; de un accidente solo se indica que existe),
  una línea, un espacio y luego los comentarios de secretaría. El SICF recibe el texto completo y el monto de combustible.
- Requiere `MAIL_*` configurado en el .env del portal para que el correo salga a internet.

## 2.18.1-cierre-pdf (26/11/2026)
- Reporte de cierre en PDF de una hoja (A4): encabezado con logo, ingresos y gastos lado a lado, balance, órdenes, combustible
  de la flotilla, novedades (incidentes, línea, comentarios) y firmas. Si no cabe, sigue en otra hoja.
- Correo: el reporte en el mensaje y el PDF adjunto.
- WhatsApp: resumen con secciones separadas y montos en bloques monoespaciados alineados (28 caracteres).
  «Compartir PDF por WhatsApp» (en el teléfono comparte el PDF con el resumen; en la computadora lo descarga y abre WhatsApp).
  Si la API de WhatsApp está configurada: «Enviar resumen y PDF por la API» al número de la gerencia.

# Cambios · Portal KN 2.19.0-cierre-aprobado (27/11/2026)
- Cierre diario: «Aprobar cierre» para gerente, encargado o superusuario (permiso nuevo `closing.approve`). Quien hizo el cuadre no lo aprueba,
  salvo un superusuario (queda en la auditoría). Aviso «Cierres por aprobar» para quien puede aprobar.
- Reporte (hoja, PDF y WhatsApp): sobre la raya, el nombre completo de quien hizo el cuadre («Preparado por») y de quien lo revisó y aprobó
  («Revisado y aprobado por»), tomados de la ficha del empleado.
- «Gastos de oficina» pasa a llamarse «Gastos de caja general». Debajo de caja general y caja chica, un cuadro para la justificación;
  al cerrar, cada gasto con monto debe tener su justificación.
- Al SICF solo salen los cierres aprobados, con todo su detalle (montos, justificaciones, combustible por carga con su clave, incidentes,
  órdenes, quién cuadró y quién aprobó). Un cierre aprobado solo lo reabre un superusuario; al cerrarlo de nuevo hay que aprobarlo otra vez.
- Requiere el SICF con el PR #44 para registrar los gastos de caja.

## 2.19.1
- Corrige: las justificaciones se trataban como montos (el cierre con gastos no se guardaba) y un error de la hoja imprimible.

# Cambios · Portal KN 2.20.0 (28/11/2026)
- Cierre diario: quien revisa puede **devolverlo** a quien hizo el cuadre con lo que debe justificar. Devuelto, no se cambian montos:
  solo se escribe la justificación y se **reenvía**. A quien cuadró le sale una ventana con bandera roja al entrar y cada 5 minutos
  hasta reenviarlo (y un aviso en la app). Todo queda en el historial y la auditoría.
- Cierre diario: **órdenes pendientes acumuladas** con su detalle (cliente, tipo, estado, técnico, días) debajo de las novedades,
  en la pantalla, la hoja, el PDF y el resumen de WhatsApp. Quedan fijas al cerrar.
- Flotilla → vehículo → Combustible: un superusuario elimina cargas **rechazadas** con su motivo; se ven en «Cargas eliminadas».
- Mantenimiento programado: campo **«Trabajos a realizar»**, edición y pausa de planes. Alerta diaria (7:35 a. m.) a gerentes y
  superusuarios por la app, WhatsApp y correo cuando un plan está próximo o vencido (vencido: se repite cada semana).
- «Solicitudes del sitio» se oculta del menú (PORTALKN_SITE_REQUESTS_MENU=true para mostrarlo).

## 2.20.1 (28/11/2026)
- El cierre trae los **tickets pendientes de DomISP** (vencidos, sin asignar y en curso) en una tabla simple: número de ticket, cliente
  (con NIC), trabajo pendiente y situación (vencida / sin asignar). Vencidos primero. En pantalla, hoja, PDF y WhatsApp.
- Los cierres anteriores a 2.20 (sin detalle guardado) muestran los tickets pendientes de ahora.

## 2.20.2
- Ajuste de una prueba del PDF (el texto del trabajo puede partirse en varias líneas). Sin cambios de funcionamiento.

# Cambios · Portal KN 2.21.0 (28/11/2026)
- El código vive en GitHub (ctamontero/portal-kn, privado). Cada envío corre todas las pruebas en GitHub Actions.
- Comando del servidor `portalkn`: `sudo portalkn llave` (una vez), `sudo portalkn verificar` (baja la última versión y prueba en una
  copia aparte, sin tocar el portal en uso) y `sudo portalkn aplicar` (publica exactamente lo verificado). `sudo portalkn estado`.
- Sin cambios de funcionamiento en el portal.

## 2.21.1 (28/11/2026)
- Prueba del cierre devuelto: el cierre de ejemplo anterior a 2.20 se crea con autor (`created_by`, `updated_by`). Sin cambios en el portal.

## 2.22.0 (28/11/2026) · Abrir turno y aviso de ponche tarde
- Caja → **Abrir turno** (secretaría, encargado/a, gerencia; permiso `shift.open`):
  1. Abrir el turno del día (queda quién y a qué hora).
  2. **Halar los ponches del ponchador** directo por la red (ZKTeco, puerto 4370, UDP o TCP; solo lectura, últimos 45 días)
     o subiendo el archivo exportado (attlog / CSV). La IP se configura en Asistencia → Configuración y reloj.
  3. **Pase de lista**: cada empleado presente con su hora de entrada, o ausente. Quien ya ponchó toma su ponche como entrada;
     a quien no, se le crea la entrada (por aprobar si quien registra no aprueba asistencia).
- **Aviso de ponche tarde** (bandera roja): si un técnico poncha después de su hora de entrada (más la tolerancia) o después
  del pase de lista, le sale la ventana «USTED HA PONCHADO TARDE, SI ESTE COMPORTAMIENTO CONTINUA PODRIA SER AMONESTADO»
  en el portal (en cualquier pantalla, hasta que pulse «Entendido»), notificación push en el teléfono y el mensaje al ponchar
  en la app. Queda la hora y la ubicación del ponche (GPS de la app o ponchador de la oficina), visible en «Abrir turno».
- API de la app: `GET /api/mobile/v1/late-punches`, `POST /api/mobile/v1/late-punches/{id}/ack`; `late_warnings` en asistencia.

## 2.23.0 (29/11/2026)
- **Secretaría marca su asistencia aunque el GPS no funcione** (permiso nuevo `attendance.self_nogps`, solo secretaría):
  sin GPS o con señal débil se acepta y queda anotado «Sin GPS». Una ubicación simulada o un GPS bueno lejos de la oficina siguen sin aceptarse.
- **Instalaciones cerradas en DomISP se cierran en el portal:** más estados reconocidos (Instalada, Completado, Finalizado…);
  las anuladas en DomISP se cancelan; y si una orden abierta deja de aparecer en la lista de DomISP en dos sincronizaciones
  seguidas (con la lista completa), se cierra en el portal con la nota «ya no aparece como pendiente en DomISP».
- **Contraseña temporal desde la app** (app 1.7.0): entra y solo puede cambiar la contraseña; luego sigue normal.
- **Volantes del portal anterior en la app**, con su PDF (`legacy` en `GET /payslips` y `GET /payslips/legacy/{id}/pdf`).
- **Aprobar combustible:** permiso nuevo `fleet.approve_fuel` para secretaría y encargado/a (supervisión); la gerencia y el
  superusuario ya lo tenían. El mantenimiento lo sigue aprobando la gerencia. Nadie aprueba lo que registró.

## 2.25.0 (02/12/2026) · Registro y documentación de la red FTTH
- **Registrar en la red** (web y app Kamsys Agents 1.10.0): se elige el icono (central, OLT, ODF, mufa, caja de distribución,
  NAP, splitter, poste, reserva, registro, cliente…) y se marca con el GPS del teléfono o tocando el mapa; foto en el mismo paso.
  **Fibra:** tipo de cable y hilos, ruta tocando el mapa o con puntos GPS, que se **engancha sola a los postes** (12 m);
  opción de crear un poste en cada punto. El inicio y el final se unen solos a la caja/ODF/central (25 m).
- **Hilos** de cada cable con su código de colores (TIA-598, tubos de 12): estado (libre, en uso, reservado, dañado) y destino.
- **Empalmes** en centrales, ODF, mufas, cajas y NAP: bandeja, hilo que entra → hilo que sale, tipo y pérdida (dB).
- **Fotos** de cada elemento. **Despliegues** (proyectos) para agrupar lo que se monta en una zona.
- **Documentación de la red**: por despliegue o toda la red, resumen (metros de cable, km de fibra, hilos, puertos, empalmes,
  postes, fotos), mapa, **diagrama** (de la central al cliente, descargable en SVG), **lista de materiales** e imprimible a PDF.
- Permiso nuevo **ftth.register** (técnicos, encargado/a, gerencia): registrar sin poder editar ni borrar.

## 2.25.1 (02/12/2026)
- **Cierre diario:** los montos se aceptan como se escriben («40, 700», «40,700», «RD$ 2,000.00», «1.234,50»); antes «40, 700» impedía guardar y
  enviar por WhatsApp. El total en pantalla también los lee bien.
- **Mensajes de error en español** en todo el portal (antes salía «validation.numeric»).

## 2.26.0 (02/12/2026) · Editor de la red con caja de herramientas y modo grabar
- **Registrar en la red, nuevo modo de trabajo:** el mapa ocupa toda la pantalla y una **caja de herramientas** flotante tiene los
  iconos de los elementos FTTH y cinco acciones: **Colocar** (icono + clic en el mapa; cada clic coloca otro), **Seleccionar**
  (datos y acciones del elemento), **Editar** (popup con datos y propiedades, y foto), **Cambiar** (arrastrar a su lugar; en la fibra,
  mover sus puntos) y **Eliminar** (con confirmación). Al colocar: «Editar» y «Deshacer» en el aviso.
- **Autonumeración programable** por tipo (prefijo, próximo número, incremento y dígitos: P-001, P-002…); salta los códigos que ya existen.
- **Fibra:** al elegirla, menú con tipo, hilos y **«Colocar en el poste más cercano»** con distancia de enganche de 2 a 5 m;
  luego clics punto a punto, «Terminar» y guardar. Al mover un poste, las fibras que pasan por él se mueven con él.
- Los técnicos (ftth.register) **editan, mueven y eliminan solo lo que ellos registraron**; la gerencia (ftth.manage), todo.
- **Modo grabar (app Kamsys Agents):** «⏺ Grabar» enciende el GPS y traza el recorrido; se elige el elemento (p. ej. poste) y cada
  «Colocar aquí» lo marca en la posición GPS con la autonumeración. Pausa, quitar el último y seguirme. Al detener: **guardar en el
  portal** (todo o nada, y opcionalmente una fibra por los elementos o por el recorrido) y **exportar a KMZ, KML o CSV**.
  La grabación sobrevive si se cierra la página.
- **«Usar mi ubicación» en la PC:** los navegadores solo dan la ubicación en https. Si el portal se abre por http, el editor lo avisa y
  ofrece la dirección segura de Tailscale (`PORTALKN_SECURE_URL`, por omisión https://sicf-stg.tail2a78d5.ts.net/portal).
- **«Mostrar contraseña»** en el inicio de sesión y en el cambio de contraseña.

## 2.27.0 (03/12/2026) · Dashboard FTTH, HTTPS por Tailscale y modo grabar visible
- **HTTPS dentro de Tailscale:** al instalar, el portal se publica en `https://<servidor>.<tailnet>.ts.net/portal` con
  `tailscale serve` (solo la ruta `/portal`: el SICF no se toca ni queda expuesto). Quien entra por la IP de Tailscale con http pasa
  solo a https; la red local sigue igual (`PORTALKN_FORCE_HTTPS=todos` cuando todas las PC tengan Tailscale). La API y la app no se
  desvían. Comando: `sudo portalkn https` (y `sudo portalkn https --quitar`). Requisito: MagicDNS y «HTTPS Certificates» activados
  en la consola de Tailscale.
- **Dashboard FTTH** (une «Documentación de la red» y «Registrar en la red»): menú lateral (Resumen, Oficina, Rack principal,
  Servidores, ODF/FDP, Cajas de empalme, Cajas de distribución, NAPs, Clientes finales, Mapa de red, Documentos, Reportes), filtros por
  zona, nodo, estado y tipo, buscador, tarjetas con los totales, **esquema de la red** (Oficina → Rack → ODF → caja de empalme → caja de
  distribución → NAP → clientes) con Agregar, Editar, Exportar y **Ver ruta**, **detalle del activo**, **inventario** con capacidad, uso y
  estado (Activo, En uso ≥ 80 %, Disponible, Pendiente), y mapa de **cobertura** por zonas con clientes.
- La jerarquía sale de lo registrado: «pertenece a» (se puede fijar al editar), las fibras entre elementos (si una fibra vieja no
  guardó sus extremos, se buscan a menos de 25 m) y la cercanía para rack y equipos. Tipos nuevos: **Rack** y **Servidor / equipo core**.
- Exportar desde el dashboard a **KMZ, KML, CSV y PDF** (reporte con totales, inventario y croquis).
- **Mapa de red** (el editor) queda dentro del dashboard. En la app:
  - **«Grabar» cambia a «Grabando»** (con el tiempo); tocarlo detiene. Debajo aparece la **barra con los iconos de los elementos**,
    «Colocar aquí», la numeración, pausa y quitar el último.
  - Botón **Exportar** al lado de Grabar: el recorrido o la red que se ve en el mapa, en **KMZ, KML, CSV o PDF**.
  - Si la página no puede usar el GPS (http en un navegador), se explica en pantalla en vez de no hacer nada.

## 2.28.0 (04/12/2026) · Mapeo de elementos FTTH y carpeta «Elementos y Recorridos FTTH»
- **Dashboard FTTH solo para superusuarios y gerencia** (permiso nuevo `ftth.dashboard`), en la web y en la app (donde reemplaza
  «Registrar en la red» y «Documentación de la red»). La documentación de despliegues también queda solo para la gerencia.
- **Los técnicos ven el Mapa FTTH** (se les agrega `ftth.view`) y tienen el permiso nuevo `ftth.survey`.
- **Mapeo de elementos FTTH** (solo en la app, desde Mapa FTTH): «Grabar recorrido», «Pausar recorrido» y «Finalizar recorrido»;
  barra con mangas, cajas NAP, postes, cajas de distribución, splitters, reservas, registros, ODF y clientes; «Colocar aquí» con
  autonumeración. Al finalizar se pone nombre y notas y se **guarda en el servidor** con sus archivos **KMZ, KML, CSV y PDF**.
- **Carpeta «Elementos y Recorridos FTTH»** (en Mapa FTTH, en el menú y en Documentos del dashboard): lista de recorridos con técnico,
  fecha, duración, distancia y elementos; descarga de los cuatro archivos (también desde la app), vista en el mapa, **Agregar a la red**
  (gerencia, una sola vez) y eliminar (el dueño o la gerencia).
- Las páginas del portal abiertas desde la app se ven sin el menú lateral del portal, y el teléfono no se desvía a https.

## 2.28.1 (04/12/2026) · Ícono K-AGNT y ventanas en la app
- Ícono nuevo (K-AGNT) en la pestaña del navegador, al guardar el portal en la pantalla de inicio del teléfono y en todas las páginas.
- **App:** al finalizar un recorrido (Mapeo de elementos FTTH) la ventana para nombrarlo y **guardarlo** quedaba reducida a una franja y
  no se veía el botón. El navegador interno de la app calcula mal la altura «vh»: el mapeo, el editor, el dashboard y el Mapa FTTH ya no
  dependen de ella.

## 2.28.2 (05/12/2026) · «Enlazar ahora» con el SICF al instante y con el motivo
- En la ficha del empleado, **«Enlazar ahora»** consulta el SICF en el momento solo para esa ficha. Si no puede enlazar, dice por qué:
  - el SICF no tiene un empleado con esa cédula: hay que crearlo primero en el SICF, en Nómina › Empleados;
  - la cédula está repetida en el SICF;
  - ese empleado del SICF ya está enlazado con otra ficha.
- Antes el botón corría el enlace general y solo mostraba los totales («Fichas enlazadas: 0»).

## 2.29.0 (05/12/2026) · Comprobantes de pago de todos los empleados
- **Personal → Empleados → Comprobantes de pago** (también en el menú y en la ficha de cada empleado): los volantes de todos los
  empleados, de la nómina (SICF, en vivo) y del portal anterior; cada uno se ve y se **imprime** con el formato de la empresa
  (datos del empleado, ingresos, descuentos, neto y firmas).
- **Imprimir todos los de un período** de una vez (uno por página, con el total neto).
- Permiso nuevo `payroll.payslips` («Ver e imprimir los comprobantes de pago de todos los empleados»): lo tienen los superusuarios;
  **no está en ningún rol por omisión**: se asigna al rol Gerente o a un gerente en particular (Administración → Roles / Usuarios).
- Cada consulta o impresión de volantes ajenos queda en la auditoría.

## 2.30.0 (09/12/2026) · Apertura de turno en un solo paso y Configuraciones
- **Abrir turno:** todo queda deshabilitado hasta presionar **Abrir turno**. Luego: importar el ponchador (o subir el archivo),
  **Ponchar** (quien abre poncha su propia entrada con la hora del servidor), pase de lista (presente → el cursor va a la hora de entrada;
  ausente → la hora se deshabilita), **efectivo en caja chica** y **efectivo en caja general** (montos de apertura).
  **Confirmar apertura de turno** guarda todo de una vez y lo deja fijo; **Cancelar y salir** sale sin guardar.
- **Reabrir turno:** solo un superusuario, solo turnos del mes en curso (queda en la auditoría); cancelar un turno reabierto lo deja como estaba.
- **Administración → Configuraciones:** Usuarios, Teléfonos, Roles y permisos, Integración DomISP, WhatsApp, Ponchador y asistencia,
  **Apertura de turno** (quién poncha, a quién ve la secretaría, reglas y montos sugeridos), Sitio público, Migración y Lista para
  producción, con pestañas en cada página.
- Quien no poncha no recibe avisos de ponche tarde.
- La app marca dentro de **300 m** de la oficina (antes 100 m; se cambia en Ponchador y asistencia).
- Versión corregida: la 2.29.0 se mostraba como 2.28.2.

## 2.32.0 (10/12/2026) · Firma del cliente, SLA desde «En camino» y códigos del SICF
- **Firma del cliente** en el paso «Evidencias» (app y portal): el cliente firma con el dedo y se anota su nombre. Sin la firma no se pasa
  al paso siguiente. Si el cliente no está: **Cliente no presente** con el motivo; la orden queda «Sin firma · por aprobar» hasta que la
  oficina toque **Aprobar sin firma**. La firma se pide según el tipo de orden (Configuraciones → Órdenes y SLA).
- **Constancia de servicio (PDF)** en cada orden: datos del cliente y del servicio, qué se hizo, fotos y firma.
- **SLA desde «En camino»:** el plazo de cada orden empieza cuando el técnico marca «En camino» (antes, desde que se abría en DomISP),
  se pausa mientras está pospuesta y vuelve a empezar si se reasigna. Las órdenes abiertas se recalcularon con esta regla.
- **Alertas:** 🚩 debajo de «vencida»; **⏰ Sin salir** cuando una orden lleva más de 6 horas laborables asignada sin marcar «En camino»
  (pestaña y contador nuevos en Órdenes). Cada 5 minutos, en horario laboral: aviso en el teléfono del técnico y recuadro de alertas
  en el portal para la secretaría. Horas, minutos y horario se cambian en **Configuraciones → Órdenes y SLA**.
- **Códigos de empleado del SICF:** cada ficha enlazada toma el código que tiene en el SICF (al enlazar y en el enlace diario de las 6:10);
  al registrar un empleado se enlaza en el momento por la cédula y toma su código. Enlazada, el código ya no se cambia desde el portal.
- Incluye la 2.31.0 (Mapa FTTH desde el lanzador Kamsys MDM).

## 2.33.0 (10/12/2026) · Brigadas del día y ponche del compañero
- **Brigadas del día** (Operación → Brigadas del día, y botón en Abrir turno): quién sale con quién hoy (jefe y uno o dos compañeros);
  «Copiar las brigadas del día anterior». Al asignar una orden se elige la brigada o un técnico solo: el jefe queda como técnico
  principal (el que cierra en DomISP) y los compañeros también la ven en su app, la trabajan, reciben los avisos y les cuenta en las
  métricas. Los tickets que DomISP asigna a un técnico que va en brigada entran con su compañero.
- **Ponche del compañero** (app): quien no anda con su teléfono poncha en el de un compañero con su **PIN personal de 4 números** y
  una **foto**, con las mismas reglas de ubicación (300 m de la oficina). Queda anotado con qué teléfono se ponchó, con la foto.
  5 PIN incorrectos bloquean 15 minutos. Cada quien crea su PIN en la app (Asistencia → Mi PIN de ponche) con su contraseña;
  la oficina puede borrar un PIN olvidado desde la ficha del empleado.

## 2.34.0 (10/12/2026) · Encuesta de satisfacción y tablero en vivo
- **Encuesta de satisfacción al cerrar la orden:** cuando el técnico completa una orden, a la secretaría le sale la encuesta (pestaña
  «Por encuestar» y arriba en la orden). Llama al cliente y anota las respuestas: ¿llegó en el tiempo acordado? (sí/no), trato
  (1 pésimo a 5 excelente), limpieza y orden (1 a 5), ¿le explicó lo que hizo? (sí/no), ¿el servicio quedó funcionando? (sí/no) y un
  comentario. La puntuación (sí = 5, no = 1; promedio de 1 a 5) va en el **comentario del cierre del ticket en DomISP** y en la historia
  de la orden. El ticket se cierra en DomISP al guardar la encuesta. «No contestó» (2 intentos) o «No quiso responder» cierran sin
  encuesta; si en 24 h no se hizo, se cierra sola. Se configura en Configuraciones → Órdenes y SLA.
- **Métricas:** columna «Satisfacción (1–5)» en Desempeño y «Satisfacción del cliente» en las métricas del técnico; las órdenes de
  brigada cuentan para el jefe y sus compañeros.
- **Tablero en vivo** (Operación → Tablero en vivo): mapa con la posición real de los técnicos y cada orden en ejecución unida a su
  técnico (línea punteada), colores por estado (asignada, en camino, trabajando, 🚩 vencida), contadores y lista con tiempos y SLA;
  se actualiza cada 30 segundos y tiene pantalla completa para un televisor. Con una orden en camino o en trabajo, la app manda la
  ubicación cada minuto (antes cada 5).

## 2.34.1 (10/12/2026)
- **Brigadas de un solo técnico:** el compañero ya no es obligatorio. Asignar una orden a una brigada de uno equivale a asignarla a ese técnico.

## 2.35.0 (10/12/2026) · Actualizar la caja NAP al cerrar la orden; ubicación de los superusuarios
- **Actualizar caja NAP** en el paso «Completar orden» (app y portal): el técnico marca cada puerto de la caja del cliente (o de la más
  cercana; puede elegir otra) como libre, ocupado o dañado. Ocupados o dañados que estaban libres en el portal se anotan solos
  («ocupado sin registrar» / «puerto dañado»); si ve libre un puerto que el portal tiene con un cliente, no se suelta: queda en
  **Mapa FTTH → Revisiones de cajas NAP** para que la oficina lo libere y marque la revisión como resuelta. La caja guarda la fecha
  de su última revisión.
- **Configuraciones → Órdenes y SLA → Actualizar caja NAP:** opcional (por omisión), obligatoria antes de completar (si hay una caja
  registrada) o desactivada; y qué puede actualizar el técnico: puertos (siempre), estado de la caja y observaciones.
- **Ubicación de los superusuarios:** solo la ve otro superusuario (tablero en vivo, recorrido, ficha del empleado y ubicaciones en la
  historia de las órdenes).

## 2.36.0 (11/12/2026) · Cierre de órdenes por la oficina, filtro por fecha y flota en uso
- **Cerrar la orden:** cuando el técnico la completa, para él queda completada; en la oficina pasa a **Por cerrar** (pestaña nueva, con
  «📋 Por encuestar» mientras falta la encuesta). Después de la encuesta (o de «No contestó» dos veces, «No quiso responder» o del plazo),
  la cierran **la secretaría, el encargado o un superusuario** con **🔒 Cerrar orden** (o «Guardar encuesta y cerrar la orden»); en ese
  momento se cierra el ticket en DomISP con el resultado de la encuesta. Permiso nuevo «Cerrar las órdenes» (orders.close), que se puede
  dar a otros roles en Roles y permisos. Las órdenes completadas antes de esta versión quedan cerradas.
- **Filtro por fecha** en Órdenes de trabajo: desde y hasta, por fecha de apertura o de completada.
- **Flota en uso:** cuando un técnico inicia sesión en la app en un teléfono de la empresa, el portal recibe la etiqueta del teléfono en
  Kamsys MDM (número de la flota): aviso a la oficina (recuadro en el portal y aviso en el teléfono) y, en **Brigadas del día**, la flota
  debajo del nombre de cada técnico y la lista «Flotas en uso hoy». Si otro técnico entra en ese teléfono, la flota pasa a él.
  Requiere Kamsys MDM 1.17.0 y Kamsys Agents 1.18.0.

## 2.37.0 (11/12/2026) · WhatsApp a la flota en uso y mejoras del tablero en vivo
- **WhatsApp a los técnicos:** va al número de la flota que el técnico está usando ahora en Kamsys Agents (etiqueta del teléfono en
  Kamsys MDM, si trae el número); si hoy no ha entrado en un teléfono de la empresa, al teléfono de su ficha. Botones «💬» en la orden
  (técnico y compañeros), en el tablero en vivo y en «Flotas en uso hoy»; también los avisos de mantenimiento por WhatsApp.
- **Tablero en vivo:** ordenar la lista por estado, antigüedad, nombre de cliente, tipo de soporte, técnico o número de orden (se recuerda);
  mapa en **calles o satélite**; al elegir una orden se marca el cliente en el mapa (📍) y aparece **Compartir ubicación** por WhatsApp,
  correo, copiar o el menú de compartir del teléfono.

## 2.38.0 (11/12/2026) · Reporte FTTH del técnico y usuario admin
- **Reporte FTTH del técnico** (app, desde la factibilidad): elegir una NAP del listado y documentarla (puertos uno por uno o solo
  cuántos libres, daños, potencia medida en dBm o a ojo, ubicación GPS real con su precisión, nombre en la caja, foto) o **agregar una
  NAP nueva** (nombre, GPS, puertos en total y libres, splitter, potencia, de dónde parece venir la fibra; foto obligatoria). Si hay una
  NAP registrada a menos de 30 m, pregunta si es la misma. Sin conexión, el reporte se guarda y se envía solo después.
- La potencia se clasifica sola: alta (más de −8 dBm), buena (−8 a −25), en el límite (−25 a −27), baja (menos de −27).
- **Reportes FTTH de técnicos** (menú FTTH; una sola bandeja junto a las revisiones al cerrar órdenes): el administrador ve lo
  reportado contra lo registrado, corrige código, nombre y ubicación (arrastrando el punto en el mapa, con vista satélite), elige de qué
  fibra/mufa/splitter se conecta y qué aplicar, y **aprueba** (se actualiza o se crea la NAP en el mapa FTTH y el Dashboard FTTH, con la
  foto) o **rechaza** con un motivo. El técnico recibe el aviso en la app.
- La ficha de cada NAP muestra el estado de la caja, la potencia y la última revisión.
- Permisos nuevos: «Reporte FTTH del técnico» (rol Técnico) y «Revisar los reportes FTTH» (rol nuevo **Administrador**).
- **Usuario admin** por defecto con el rol Administrador: lo crea la actualización si no existe (pide la contraseña en el servidor).
  Solo un superusuario puede cambiar sus roles, permisos o su cuenta.

## 2.38.1 (11/12/2026)
- Al completar una orden (app y portal), el técnico vuelve a su lista de órdenes y la orden completada le queda **solo de consulta**
  (con Kamsys Agents 1.20.0).

## 2.47.0 (25/12/2026) · Perfiles de puesto y pruebas por puesto
- **Perfiles de puesto** (menú Personal): el modelo de cada posición con misión, a quién reporta, a quién supervisa o guía, con quién
  coordina, horario, funciones con su procedimiento (M-…), lo que decide y lo que escala, indicadores, herramientas, lo que nunca debe
  hacer, requisitos, competencias con nivel esperado (1 a 5), estilo de trabajo esperado (DISC), crecimiento y período de prueba.
  Ficha imprimible o en PDF. Se cargan desde un archivo JSON (el contenido es de la empresa y no va en el código).
- La ficha del empleado muestra su perfil de puesto y se asigna desde allí; al enlazar un candidato seleccionado, la ficha toma el puesto
  de la prueba si no tenía uno. Cada persona ve el suyo en **Mi ficha → ver mi perfil de puesto**.
- Cada prueba del banco se enlaza con su puesto (el archivo de la prueba lo indica con «position», o se elige en el banco).
- **Compatibilidad de estilo con el puesto** (alta, media o baja, de 0 a 100) en el informe de la evaluación, en la entrevista y en la
  ficha del empleado, y la lista de empleados de cada puesto con su perfil. Es una orientación para acompañar, no un criterio de decisión.
- Permisos nuevos: «Ver los perfiles de puesto» (Gerente, Encargado, Recursos humanos) y «Cargar y actualizar los perfiles de puesto»
  (Gerente, Recursos humanos). Rol nuevo **Soporte Técnico (NOC)**.

## 2.47.1 (25/12/2026)
- El perfil de estilo de trabajo devuelve siempre sus porcentajes en el orden D, I, S, C (MySQL reordena las claves de las columnas JSON;
  en el servidor fallaba una prueba automática y el portal quedaba en mantenimiento durante la actualización).

## 2.48.0 · Inducción (atlas de formación del personal nuevo)
- **Mi inducción** (Mi cuenta): cada empleado recorre la inducción general y la de su puesto: lecciones con videos, simulaciones
  interactivas, pasos ilustrados, avisos y tablas, y un quiz corto al final de cada lección (se repite cuantas veces quiera, con otro orden).
- **Automarcador**: el nivel (0 a 100: Inicial, Básico, Intermedio, Avanzado, Dominio) suma lo visto (20 %), el mejor resultado de
  cada quiz (50 %) y el examen final (30 %). El curso se aprueba con todo visto, cada quiz en la nota mínima y el final aprobado,
  sin fallar preguntas clave. Las respuestas se califican en el servidor; la clave nunca va a la página.
- **Gestión** (Personal → Inducción): cargar cursos por paquete (.zip con course.json y media/; el contenido no va en el código),
  vista previa, asignar «inducción general + la de su puesto» con un clic, y el avance y el nivel de todo el personal.
- **Evaluación práctica en campo**: plantilla imprimible en blanco y formulario para llenar en el portal (Cumple, Con apoyo,
  No cumple, No aplica; criterios críticos). Al cerrarla calcula el resultado (Apto, Apto con observaciones, No apto todavía) y
  queda en la ficha del empleado.
- Las simulaciones corren aisladas (sin acceso a la sesión ni a la red). Permisos nuevos: «Inducción: cargar y asignar» (Gerente,
  Recursos humanos) e «Inducción: evaluación en campo» (Gerente, Encargado, Recursos humanos).

## 2.48.1
- Inducción: cada sección (módulo) puede traer su **video de la sección**, un repaso completo de hasta 5 minutos, en el índice del curso.

## 2.49.0 · Acceso facial (portal y app Kamsys Agents)
- **Entrar con mi rostro**: en el inicio de sesión del portal (por https, con la cámara de la PC o del teléfono) y en la app
  Kamsys Agents 1.10. Es un acceso rápido: la contraseña se sigue pidiendo la primera vez, cada 30 días y después de 3 intentos
  fallidos (el acceso facial se bloquea hasta entrar con contraseña).
- **Prueba de vida**: cada entrada es un desafío de un solo uso (vence en 2 minutos) con 3 poses: de frente y girando la cabeza a cada
  lado, en orden al azar. Una foto impresa o una pantalla con la foto no puede girar.
- **Registro del rostro** en la ficha del empleado (Personal → Empleados → ficha → Acceso facial): consentimiento impreso y firmado
  (Ley 172-13), de 3 a 6 fotos de frente con la cámara o subidas. Se rechazan fotos de personas distintas y un rostro ya registrado
  para otro usuario. Se puede desbloquear, desactivar o borrar. Al desvincular al empleado se borran sus fotos y su huella facial.
- La huella facial (128 números) se guarda **cifrada** con la clave del portal; las fotos, en almacenamiento privado.
- Motor: OpenCV (detector YuNet, licencia MIT; reconocedor SFace, Apache 2.0) en un entorno Python propio en /opt/portal-kn-face.
  El instalador lo prepara solo (descarga y verifica los modelos); si falla, el portal funciona igual con contraseña.
  Reintento: `sudo portalkn rostro`. No toca el SICF, Nginx ni los paquetes del sistema.
- Permiso nuevo: «Acceso facial: registrar el rostro» (Gerente, Recursos humanos). Registro de accesos: «face_login» y «face_failed».

## 2.50.0 · Perfil de reclutamiento en los perfiles de puesto
- **Reclutamiento** dentro de cada perfil de puesto (Personal → Perfiles de puesto → puesto): descripción del puesto, perfil del
  candidato (requisito y deseable), lo que ofrecemos, condiciones, proceso de selección (paso, qué se hace, quién, qué se busca),
  reglas del curso práctico previo, etapas del ingreso a fijo y preguntas sugeridas para la entrevista.
- **Notas internas** solo para quien contrata (permisos «Cargar y actualizar los perfiles de puesto» o «Selección de personal»):
  el Encargado ve el perfil sin las notas; «Mi puesto» no muestra el reclutamiento.
- **Anuncio de la vacante**: página lista para imprimir, guardar en PDF o copiar, solo con lo publicable. Avisa los datos por
  completar escritos entre corchetes (p. ej. «RD$[monto]», «[número de la empresa]») en el perfil, el anuncio y la lista de puestos.
- Se carga por puesto desde un archivo JSON «kn-job-recruitment» (el contenido es de la empresa y no va en el código); se puede
  descargar, corregir y volver a cargar, o quitar. Al recargar el archivo de perfiles de puesto, el reclutamiento se conserva.
- La **entrevista** de un candidato cuya prueba está enlazada al puesto muestra las preguntas sugeridas y el proceso del perfil.
- Auditoría: «positions.recruitment_loaded» y «positions.recruitment_removed». Sin migraciones ni permisos nuevos.
- El cargador general de Perfiles de puesto también acepta un perfil de reclutamiento («kn-job-recruitment») y lo pone en el puesto
  que indica «position» (el del Técnico FTTH va en **TJR**, Técnico Junior).

## 2.51.0 · Salida automática y encuestas en Desempeño
- **Desempeño:** la satisfacción muestra el porcentaje (5 = 100 %) y la cantidad de encuestas; es un enlace a **las encuestas del mes**
  del técnico: orden, cliente, cada respuesta, puntuación, comentario y quién encuestó, con el promedio de cada pregunta.
- **Salida automática de los técnicos** (quienes trabajan órdenes de campo): de lunes a viernes a las **6:10 p. m.** y los sábados
  a la **1:10 p. m.**, a quien entró y no marcó su salida se le registra en el ponchador a esa hora (origen «Salida automática»).
  Se le avisa en el teléfono y se cierra su sesión: en la app al instante (Kamsys MDM bloquea el teléfono al no haber sesión) y en el
  portal al próximo clic, con el mensaje «Su salida ha sido registrada en el ponchador. Si está en medio de una asignación aún,
  vuelva a ingresar y notifique a su supervisor inmediato.». Si vuelve a entrar y marca entrada después de esa hora, ya no se le
  cierra de nuevo ese día. Horas en el .env: `PORTALKN_AUTO_OUT_WEEKDAYS`, `PORTALKN_AUTO_OUT_SATURDAY`; `PORTALKN_AUTO_OUT=false` la apaga.
- Migración: `users.logout_notice`, `users.logout_notice_at` y `device_tokens.revoke_reason`.

## 2.52.0 · Contrato de servicio, resumen para el cliente y hoja de servicio técnico
- **Instalaciones → contrato de servicio** (modelo revisado el 31/12/2026): 14 cláusulas, Anexo A (instalación y equipos en
  comodato) y Anexo B (plan y tarifas), con los datos del cliente y del plan que trae la orden de DomISP, los de la empresa, la
  fecha de instalación y la firma del cliente. Número CT-AAAA-NNNNN.
- **Resumen del contrato** de una hoja para enviar al cliente por WhatsApp (API) o correo, junto con el contrato completo si se marca.
- **Soportes y demás órdenes → hoja de servicio técnico**: falla, diagnóstico, trabajo realizado, mediciones, equipos cambiados,
  resultado y firma. Número HS-AAAA-NNNNN. Cada orden queda con su documento al firmar, al marcar «cliente no presente» o al completar.
- **Día de pago 1 o 15**: el 1 cubre del día 1 al fin de mes; el 15, del 15 al 14 del mes siguiente.
- **Configuraciones → Empresa y contratos**: razón social, RNC, domicilio, representante, contactos, horario de soporte, costos
  (instalación, reconexión, suspensión temporal, depósito), días de atraso, catálogo de planes (nombre | bajada | subida | precio) y la
  opción de exigir el documento antes de la firma. Un documento firmado conserva los datos de la empresa de ese día.
- **Documentos del cliente** (por NIC): todos sus contratos y hojas de servicio.
- PDF con el logo y los colores de la empresa. API de la app: `GET/PUT /orders/{id}/document` y `GET /orders/{id}/document.pdf`.
- Migración: `company_settings` y `work_order_documents`.

## 2.53.0 · Historial de KN Chat y edición del Dashboard de la red
- **KN Chat:** cuando la oficina cierra una orden o se cancela, su conversación pasa al **Historial** (solo lectura, sus mensajes
  no cuentan como no leídos). La lista muestra solo las conversaciones activas; el botón «🗄 Historial» muestra las archivadas, en el
  portal y en la app (Kamsys Agents 1.28). Si la orden se reactiva, la conversación vuelve a las activas. Al instalar, se archivan las
  conversaciones de las órdenes que ya estaban cerradas o canceladas.
- **Dashboard de Documentación de la Red: solo superusuarios**, en el portal (menú y páginas de documentación) y en la app.
- **Editar en el mapa del dashboard:** «✥ Mover» para arrastrar elementos (las fibras que llegan a ellos los siguen); «🔗 Conectar»
  para unir dos elementos con una fibra presionando sobre uno y soltando sobre otro; **clic derecho** sobre un elemento (en el mapa o
  en el esquema) o sobre una fibra para editar sus propiedades; botón **⛶ pantalla completa / normal** en el mapa y en la cabecera.
- Migración: `chat_conversations.archived_at`.

## 2.56.0 · Importar empleados del SICF y eliminar usuarios desde la raíz (01/01/2027)

- **Personal → Empleados → «Importar del SICF»**: consulta el SICF (solo lectura, la misma API firmada de los volantes) y lista a sus
  empleados con su estado frente al portal (nuevo, ya hay ficha con esa cédula, ya enlazado, cédula repetida, sin cédula). Los marcados
  quedan con su ficha enlazada y el código del SICF; si ya había ficha con la misma cédula se enlaza en vez de duplicarla. Opcionalmente
  crea su usuario (nombre sugerido nombre.apellido, rol a elegir, contraseña temporal que debe cambiar al entrar). Las contraseñas se
  muestran una sola vez y no van a la auditoría. Requiere `employees.manage` (y `users.manage` para crear usuarios); solo un superusuario
  puede dar el rol de superusuario. El SICF no cambia en nada.
- **Usuarios → «Eliminar desde la raíz…»** (solo superusuarios): borra para siempre la cuenta, la ficha de empleado (opcional) y todo lo que
  depende de ellas según las llaves de la base (asistencia, ubicaciones, permisos, documentos, rostro, dispositivos, mensajes…), y sus
  archivos del disco. Lo que es de la empresa y solo la menciona (órdenes, auditoría…) se conserva sin su nombre. Muestra antes qué tablas y
  cuántos registros se tocan. Doble confirmación: escribir el nombre de usuario **y** la contraseña del superusuario (más la casilla y un
  aviso final). Si tiene cierres de caja, aperturas de turno o brigadas a su nombre, no se permite (se usa «Eliminar usuario», que lo retira).
  Sirve también para usuarios ya retirados. Queda una nota `users.purged` en la auditoría.

## 2.55.0 · Superusuarios: KN Chat completo, gestión en la app y códigos de los teléfonos
- **KN Chat**: los superusuarios entran solos (como «Administra») a toda conversación que se abre: directas, grupos y órdenes.
  Las que ya existían los agregan al abrir su bandeja. Escriben en cualquier conversación, aun cerrada o en el historial.
  En las directas, cada persona sigue viendo el nombre de la otra; el superusuario ve «Ana ↔ Juan».
- **App (menú «Gestión»)**: `GET /me` trae `manage` con las opciones que cada usuario puede abrir según sus permisos
  (Tablero en vivo, Personal, Asistencia de hoy, Permisos y vacaciones, Flotilla y, solo superusuarios, Códigos de los teléfonos),
  y `admin` (superusuario o rol Administrador). Se abren dentro de la app con el enlace de un solo uso.
- **Códigos de los teléfonos** (Flotilla → Códigos de los teléfonos, solo superusuarios): ID y flota de cada teléfono con
  Kamsys MDM, quién lo usa y sus códigos de emergencia de la hora (salir del kiosco por 30 minutos y liberar el teléfono),
  calculados igual que el MDM. Kamsys Agents 1.30 reporta el ID y el secreto (cifrado en la base) que le pasa Kamsys MDM 1.26.
  Cada consulta queda en la auditoría.
- **Mosaicos del mapa por el portal** (`/portal/mapa/mosaico/…`, con caché de 30 días) para los teléfonos sin salida directa
  a Internet; los usa el mapa de Kamsys MDM Admin 1.3 cuando no cargan las calles de Esri.
- **Tablero en vivo**: cada técnico muestra la flota que usa y el enlace «Recorrido de hoy en vivo»; el recorrido de hoy
  se actualiza cada minuto (casilla «En vivo»).
