# Portal KN 2.14 — Cierre diario, cuentas e historial

## Instalar
1. Portal: `unzip -o portal-kn-2.14.0.zip && cd portal-kn-2.14.0 && sudo bash deploy/install.sh --update` → «Tests: 156 passed».
2. SICF: integrar el PR **#40** (cierres traídos del Portal KN) y actualizar el SICF como siempre.
3. En el SICF, Tesorería → Cierres de caja → **Traer del Portal KN**. Para que sea automático cada hora, en el `.env` del SICF:
   `SICFRD_PORTAL_CLOSINGS_USER=<correo de un usuario con conciliación>` (usa la misma conexión que los gastos de flotilla).

## Volantes de pago: cómo se publican
El portal y la app muestran en vivo solo las quincenas **CONTABILIZADAS** en el SICF.
- Quincena nueva: SICF → Nómina → crear y calcular → **Enviar** → otra persona **Aprueba** → **Contabilizar**. Ahí aparece el volante.
- Historial desde el 01/10/2026: Portal → Administración → Migración → *Archivos para el SICF* → **Quincenas pagadas** → Descargar.
  En el SICF: Nómina → *Importar quincenas del portal anterior* → subir el archivo → Revisar → Importar. Cada quincena queda en
  borrador: Enviar → Aprobar → Contabilizar (en orden, una tras otra). Al contabilizar, los volantes se publican.
- Requisito: cada empleado debe existir en el SICF con su cédula y tener su ficha enlazada en el portal (Personal → Empleados →
  «Enlazar con el SICF»).

## Cierres de caja viejos
Migración → *Archivos para el SICF* → **Cierres de caja** → Descargar → SICF: Tesorería → Cierres de caja → Cargar cierres.
Desde el 26/11/2026 se hacen en el portal y el SICF los trae solo.

## Bonificaciones y participación legal (especificación del 25/11/2026) — por etapas
Decidido: **bono mensual en el portal** (asistencia y desempeño ya están aquí) que pasa como **novedad** a la nómina del SICF;
**participación legal en el SICF** (tiene salarios, cierre contable y utilidades); cada empleado ve su comprobante en el portal.
- Etapa 2 (después del 1/12/2026): bono mensual — evaluación de 6 indicadores (15/15/10/25/25/10), asistencia 2,000/1,500/1,000/0,
  tope RD$5,000, flujo Borrador → Evaluado → Revisado por gerencia → Aprobado por superusuario → Novedad en el SICF → Pagado,
  clave única `bonus_monthly:{empleado}:{AAAA-MM}`; equivalencias para puestos de oficina.
- Etapa 3 (antes de marzo 2027): participación legal en el SICF, ejercicio 2026, pago único previsto 10/04/2027.
- Decisiones pendientes de contabilidad/asesoría laboral (no se inventan): ver PENDIENTES.md.
