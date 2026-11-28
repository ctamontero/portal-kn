# Pendientes del Portal KN 2.0 · salida a producción: **hoy, jueves 26/11/2026**

La fecha de producción se adelantó del 1/12 al **26/11/2026** (decisión de la gerencia).
Desde hoy el Portal KN es el sistema oficial; el portal anterior (HostGator) queda solo de consulta.

## A. Bloqueantes de hoy (antes de abrirlo al personal)
- [ ] Instalar **Portal 2.20.0** (`sudo bash deploy/install.sh --update`; 163 pruebas en verde).
- [ ] SICF: integrar **#40** (cierres de caja), **#41** (vacaciones por año trabajado) y **#42** (superusuarios en nómina + historial en lote),
      con `--seed RoleSeeder`.
- [ ] Administración → **Lista para producción**: todo en verde o justificado. En especial `APP_ENV=production` y `APP_DEBUG=false`.
- [ ] Copia **reciente** del portal anterior (`--import-legacy`) por si hubo cambios en empleados, vehículos o red desde la última carga.
- [ ] Anunciar al personal: usuario = el mismo de antes; primera entrada pide cambiar la contraseña.

## B. Primera semana
- [ ] **APK 1.6.0** en todos los teléfonos (GitHub Actions, corrida #16). Luego `PORTALKN_MIN_APP_VERSION=1.6.0` en el .env del portal.
- [ ] **Nómina histórica**: Migración → «Quincenas aprobadas o pagadas» → SICF → Importar → «Enviar, aprobar y contabilizar todas».
- [ ] **Cierres de caja**: desde hoy se hacen en el Portal KN (Caja → Cierre diario); el SICF los trae cada hora.
- [ ] **Volantes**: Personal → Empleados → «Enlazar con el SICF»; probar Mi cuenta → Volantes con un técnico.
- [ ] Revisar con cada técnico: acceso por Tailscale desde la calle, GPS de las órdenes y avisos push.

## C. Datos por completar (no bloquean)
- [ ] **Puertos de las NAP** traídas del portal anterior: Mapa FTTH → elemento → puertos.
- [ ] **Datos técnicos FTTH** (marca, modelo, fibras, nivel) para el expediente del INDOTEL.
- [ ] **PDF de la biblioteca** (Reglamento Interno, Contrato de Confidencialidad, Listado de herramientas).
- [ ] **Cédulas** faltantes en fichas; **teléfonos de clientes** en DomISP.
- [ ] **Sitio público**: precios, teléfonos y textos; luego publicarlo.

## D. Configuraciones externas (opcionales)
- [ ] WhatsApp Cloud API (token permanente y plantilla «tecnico_en_camino»). Sin esto, «Abrir WhatsApp» funciona igual.
- [ ] Dominio y HTTPS públicos para el sitio (hoy solo en la red interna).
- [ ] `php8.5-zip` en el servidor si se importarán KMZ.

## E. Después de producción
- [ ] Apagar el portal anterior de HostGator tras un período de consulta y revocar sus accesos.
- [ ] Etapa 2: **bono mensual** (evaluación en el portal → novedad en el SICF).
- [ ] Etapa 3: **participación legal** en el SICF (antes del 10/04/2027; validaciones legales pendientes).
- [ ] App: mostrar la carta de respuesta de vacaciones y los volantes del portal anterior.
