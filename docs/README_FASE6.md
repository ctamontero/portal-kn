# Portal KN 2.9.0 · Fase 6 — Flotilla

Solo servidor (la pantalla de flotilla en la app va en la APK final; mientras tanto el chofer usa el portal
desde el teléfono: Mi cuenta → **Mi vehículo**).

## Decisiones (22/11/2026)
- Módulos: vehículos y asignación, combustible, mantenimiento y averías, documentos e inspección diaria.
- Combustible pagado en **efectivo o caja chica**, con foto del recibo.
- Los gastos aprobados **pasan al SICF** para contabilizarlos (API firmada; el lado del SICF es una rama aparte).
- El Encargado/a sigue aprobando permisos y vacaciones.

## Qué incluye
**Operación → Flotilla** (`fleet.view`: Gerente, Encargado/a, Secretaría)
- Vehículos (código V-001…, placa, tipo, marca, modelo, año, combustible, kilometraje, estado) con su chofer e
  **historial de asignación**. Crear, editar y asignar: `fleet.manage` (Gerente, Encargado/a).
- **Avisos**: documentos vencidos o por vencer (30 días), mantenimientos vencidos o próximos (300 km / 15 días),
  vehículos con chofer sin inspección hoy, y gastos por aprobar.
- **Mantenimiento programado** por kilómetros y/o días (ej.: aceite cada 3,000 km); al registrar el servicio el plan se reinicia.
- **Mantenimientos y reparaciones** con taller, monto, forma de pago y factura.
- **Documentos**: seguro, marbete, matrícula y licencia del chofer, con vencimiento y archivo.
- **Combustible**: cada carga con galones, monto, kilometraje, estación y recibo; rendimiento km/galón.
- **Inspecciones** con la lista de chequeo, fallas y fotos (no se modifican ni borran).

**Gastos** (Flotilla → Gastos): combustible y mantenimiento quedan **por aprobar**; aprueba o rechaza (con motivo)
la gerencia (`fleet.approve`: Gerente). Quien registró un gasto no lo aprueba.

**Mi cuenta → Mi vehículo** (el chofer): inspección antes de salir (todos los puntos; si hay falla, describirla:
la oficina recibe aviso) y registrar combustible con foto del recibo. El kilometraje no puede bajar ni saltar más
de 3,000 km de una vez.

**SICF**: `GET /portal/api/v1/fleet-expenses` (aprobados aún no contabilizados) y
`PUT /portal/api/v1/fleet-expenses/{combustible|mantenimiento}/{id}/sicf` con su referencia. Ver INTEGRACION_SICF.md (parte D).

**App** (para la APK final): `GET /vehicle`, `POST /vehicle/fuel`, `POST /vehicle/inspection`.

Respaldo diario: también fotos de asistencia y archivos de flotilla.

## Instalar
```
scp C:\portal\portal-kn-2.9.0.zip deploy@100.111.165.36:~/
```
```
cd ~ && rm -rf portal-kn-2.9.0 && unzip -q portal-kn-2.9.0.zip && cd portal-kn-2.9.0
sudo bash deploy/install.sh --update
```
Debe terminar con «Tests: 117 passed» y «SICF intacto».

## Para validar la fase 6
- [ ] Crear los vehículos, asignar choferes, cargar seguro/marbete/licencias y un plan de aceite por vehículo.
- [ ] Un chofer, desde el teléfono (portal → Mi vehículo), hace la inspección y registra una carga con recibo.
- [ ] La gerencia aprueba o rechaza gastos en Flotilla → Gastos.
- [ ] Avisos de documentos, mantenimientos e inspecciones en Flotilla.
